<?php

namespace WPSPCORE\App\Routes;

class RouteData {

	/** Loại route ứng với một request HTTP: khai báo bằng get(), post()... và trả về cả trang. */
	public const HTTP_TYPES = ['AdminPages', 'Ajaxs', 'Apis', 'FrontPages', 'RewriteFrontPages'];

	public $type          = null;		// Loại route.
	public $route         = null;		// Class của Route trong WPSP: \WPSP\App\Instances\Routes\Apis
	public $parentRoute   = null;		// Class cha của Route trong WPSPCORE: \WPSPCORE\Routes\Apis\Apis
	public $method        = null;		// HTTP method (GET, POST, ...)
	public $path          = null;		// Path của route
	public $fullPath      = null;		// Full path sau khi áp dụng prefix
	public $pathRegex     = null;		// Path của route
	public $fullPathRegex = null;		// Full path sau khi áp dụng prefix
	public $namespace     = null;		// Namespace của route (sử dụng với Route APIs)
	public $version       = null;		// Version của route (sử dụng với Route APIs)
	public $callback      = null;		// Controller action hoặc Closure
	public $args          = [];
	public $attributes    = [];
	public $parameters    = [];
	public $name          = null;		// Tên route đầy đủ sau khi gọi ->name()
	public $middlewares   = [];			// Danh sách middleware áp dụng cho route
	public $funcs         = null;		// Funcs.

	/**
	 * Lưu stack các tên group (name prefix) theo thứ tự.\
	 * Ví dụ:
	 *
	 * Route::name('admin.')->group(...) {\
	 * ㅤRoute::name('user.')->group(...)\
	 * }
	 *
	 * thì nameStack = ['admin.', 'user.']
	 */
	protected $nameStack = [];

	/**
	 * Các route còn lại cùng tạo bởi một lần gọi Route::match() / Route::any(), mỗi route một phương thức HTTP.\
	 * name(), middleware(), can()... gọi trên route này áp dụng cho tất cả.
	 *
	 * @var RouteData[]
	 */
	protected $siblings = [];

	/** RouteManager đã chạy route này chưa (xem __call()). */
	protected $executed = false;

	/**
	 * Khởi tạo route data
	 *
	 * @param string $method          HTTP method
	 * @param string $path            Đường dẫn gốc (chưa có prefix)
	 * @param mixed  $callback        Controller + method hoặc Closure
	 * @param array  $groupAttributes Các thuộc tính gộp từ tất cả group (prefix, name, middleware)
	 * @param array  $args            Tham số thứ 3 trong Route. Ví dụ: Route::get(name, callback, args)
	 */
	public function __construct($type, $route, $method, $path, $callback, $args, $groupAttributes, $funcs = null) {
		// Loại bỏ một số properties từ $funcs để gọn gàng hơn.
//		unset($funcs->request);

		// Prefix đã được chuẩn hoá (kèm separator) từ BaseRoute + RouteManager
		$prefix = (string)($groupAttributes['prefix'] ?? '');

		// Lấy prefix từ group, chuẩn hoá: đảm bảo luôn kết thúc bằng '/'
		// Bỏ đoạn code này vì prefix cho phép tùy chỉnh seperator.
//		if ($prefix !== '') {
//			$prefix = rtrim($prefix, '/') . '/';
////			$prefix = '/' . ltrim($prefix, '/');
//		}

		// Gán thông tin cơ bản
		$this->type          = $type;
		$this->route         = $route;
		$this->parentRoute   = get_parent_class($route);
		$this->method        = $method;
		$this->path          = $path;
		$this->fullPath      = $prefix . ltrim($this->path, '/'); // fullPath sẽ dùng để register nhiều thứ khác (AdminPages, Shortcode, PostTypeColumns, v.v... vì thế sẽ không có / ở đầu để tránh lỗi)
		$this->callback      = $callback;
		$this->namespace     = $groupAttributes['namespace'] ?? null;
		$this->version       = $groupAttributes['version'] ?? null;
		$this->args          = $args;
		$this->funcs         = $funcs;

		$this->pathRegex     = $this->funcs->_regexPath($this->path);
		$this->fullPathRegex = $this->funcs->_regexPath($this->fullPath);

		// Gộp middleware từ group (unique để tránh lặp)
		$this->middlewares = isset($groupAttributes['middlewares'])
			? $this->prepareMiddlewaresFromGroup($groupAttributes['middlewares'])
			: [];
	}

	/**
	 * Lấy thông tin parameter theo key
	 */
	public function parameter($key, $default = null) {
		return $this->parameters[$key] ?? $default;
	}

	/**
	 * Lấy danh sách các parameters
	 */
	public function parameters() {
		$parameters = $this->parameters;
		unset($parameters['route']);
		return $parameters;
	}

	/**
	 * Định nghĩa tên route.\
	 * Ví dụ:
	 * - Route::name('admin.')->group(...)
	 *
	 * Thì nameStack = ['admin.']
	 * ___
	 * Khi người dùng gọi:
	 * - Route::get(...)->name('index')
	 *
	 * Thì name = "admin.index"
	 */
	public function name($name): RouteData {
		foreach ($this->siblings as $sibling) {
			$sibling->name($name);
		}

		// Ghép toàn bộ prefix name từ stack.
		$prefix = implode('', $this->nameStack ?? []);

		// Gán name hoàn chỉnh.
		$this->name = $prefix . $name;

		// Add route map khi có name.
		$this->funcs->_getRouteMap()->add($this);

		return $this;
	}

	/**
	 * Thêm middleware trực tiếp vào route.\
	 * Ví dụ:\
	 * ->middleware(Auth::class)
	 *
	 * Middleware từ group đã có sẵn từ constructor,\
	 * phương thức này bổ sung thêm middleware mức route.
	 */
	public function middleware(...$middlewares): RouteData {
		foreach ($this->siblings as $sibling) {
			$sibling->middleware(...$middlewares);
		}

		// Hỗ trợ cả:
		// ->middleware(A::class, B::class)
		// ->middleware([A::class, B::class])
		// ->middleware(['relation' => 'AND', A::class, B::class])
		if (count($middlewares) === 1 && is_array($middlewares[0])) {
			$middlewares = $middlewares[0];
		}

		// Danh sách group middleware hiện tại (nếu có)
		$groups = $this->middlewares ?: [];

		// Tạo 1 group mới cho lần gọi này
		$group = [];

		foreach ($middlewares as $key => $middleware) {
			// Trường hợp đặc biệt: ['relation' => 'AND', ...]
			if ($key === 'relation') {
				$group['relation'] = $middleware;
				continue;
			}

			$normalized = $this->normalizeMiddleware($middleware);
			$group[] = $normalized; // push vào group hiện tại
		}

		// Thêm group vào danh sách groups
		$groups[] = $group;

		$this->middlewares = $groups;

		return $this;
	}

	/**
	 * Phân quyền route bằng Gate / Policy (giống Route::can() của Laravel 12).\
	 * Tương đương ->middleware('can:ability,model1,model2').
	 *
	 * Ví dụ:
	 * - Route::get('posts\/(?P<post>\d+)/edit', [PostPage::class, 'edit'])->can('update', 'post');
	 * - Route::get('posts/create', [PostPage::class, 'create'])->can('create', Post::class);
	 * - Route::get('reports', [ReportPage::class, 'index'])->can('view-reports');
	 *
	 * Tham số model ('post') là tên tham số route; nếu action khai báo kiểu Model
	 * (edit(Post $post)) thì được model binding trước khi gọi Policy.
	 *
	 * @param \BackedEnum|\UnitEnum|string $ability
	 * @param array|string                $models
	 */
	public function can($ability, $models = []): RouteData {
		return $this->middleware(self::canMiddleware($ability, $models));
	}

	/**
	 * can('update', 'post') → 'can:update,post'. Dùng chung cho Route::can(...)->get(...) và Route::get(...)->can(...).
	 */
	public static function canMiddleware($ability, $models = []): string {
		if ($ability instanceof \BackedEnum) {
			$ability = $ability->value;
		}
		elseif ($ability instanceof \UnitEnum) {
			$ability = $ability->name;
		}

		$models = is_array($models) ? $models : [$models];

		return 'can:' . $ability . (empty($models) ? '' : ',' . implode(',', $models));
	}

	/**
	 * Gán namespace cho route.\
	 * Ví dụ:
	 * - Route::namespace('wpsp')->group(...)
	 * - Route::namespace('wpsp')->get(...)
	 *
	 * → namespace = 'wpsp'
	 */
	public function namespace($value): RouteData {
		foreach ($this->siblings as $sibling) {
			$sibling->namespace($value);
		}

		$this->namespace = $value;
		return $this;
	}

	/**
	 * Gán version cho route.\
	 * Ví dụ:
	 * - Route::version('v1')->group(...)
	 * - Route::version('v1')->get(...)
	 *
	 * → version = 'v1'
	 */
	public function version($value): RouteData {
		foreach ($this->siblings as $sibling) {
			$sibling->version($value);
		}

		$this->version = $value;
		return $this;
	}

	/*
	 *
	 */

	/**
	 * Được gọi từ AjaxsRoute để gắn stack prefix name\
	 * (stack này được build từ các group cha)
	 *
	 * @param array $stack
	 */
	public function setGroupNameStack($stack) {
		$this->nameStack = $stack;
	}

	/**
	 * Xem $siblings.
	 *
	 * @param RouteData[] $siblings
	 */
	public function setSiblings(array $siblings): void {
		$this->siblings = $siblings;
	}

	public function markExecuted(): void {
		$this->executed = true;
	}

	/**
	 * Chuẩn hoá + loại trùng middleware từ group, giữ nguyên 'relation' key.
	 *
	 * - Nếu middleware là string (class) -> method = 'handle'
	 * - Nếu middleware là ['Class', 'method'] -> giữ, nếu thiếu method -> 'handle'
	 * - Loại trùng bằng serialize để so sánh mảng đa chiều
	 * - Trả về mảng với 'relation' (nếu có) và các numeric keys bắt đầu từ 1
	 *
	 * @param array $middlewaresRaw
	 *
	 * @return array
	 */
	private function prepareMiddlewaresFromGroup($middlewaresRaw) {
		$relation = null;
		$items    = [];

		// Nếu người dùng có truyền 'relation' với key chuỗi, tách ra
		if (array_key_exists('relation', $middlewaresRaw)) {
			$relation = $middlewaresRaw['relation'];
			// bỏ key relation để khỏi xử lý như 1 middleware
			unset($middlewaresRaw['relation']);
		}

		// Có thể người dùng truyền relation như phần tử đầu (không key) — xử lý thêm:
		// nếu phần tử 0 là string 'OR' hoặc 'AND' và có vẻ là relation, giữ lại.
		// (Chỉ thực hiện nếu key 'relation' không tồn tại)
		if ($relation === null && isset($middlewaresRaw[0]) && is_string($middlewaresRaw[0])) {
			$maybe = strtoupper($middlewaresRaw[0]);
			if ($maybe === 'OR' || $maybe === 'AND') {
				$relation = $middlewaresRaw[0];
				unset($middlewaresRaw[0]);
			}
		}

		// Chuẩn hoá từng middleware còn lại
		foreach ($middlewaresRaw as $mw) {
			// Nếu người ta truyền group middleware theo dạng nested (ví dụ: [[Class,method]])
			// hoặc đơn lẻ, xử lý đều được.
			$normalized = $this->normalizeMiddleware($mw);
			$items[]    = $normalized;
		}

		// Loại trùng (deep) — giữ thứ tự xuất hiện
		$uniqueItems = [];
		$seen        = [];
		foreach ($items as $it) {
			$key = static::middlewareHash($it);
			if (!isset($seen[$key])) {
				$seen[$key]    = true;
				$uniqueItems[] = $it;
			}
		}

		// Reindex numeric keys bắt đầu từ 1 (theo mong muốn)
		$result = [];
		if ($relation !== null) {
			$result['relation'] = $relation;
		}
		$idx = 0;
		foreach ($uniqueItems as $ui) {
			$result[$idx] = $ui;
			$idx++;
		}

		return $result;
	}

	/**
	 * Khoá so trùng cho 1 middleware / block middleware.\
	 * Không serialize() trực tiếp vì Closure không serialize được: Closure / object so theo instance.
	 */
	public static function middlewareHash($middleware): string {
		if (is_object($middleware)) {
			return 'object#' . spl_object_id($middleware);
		}

		if (is_array($middleware)) {
			return serialize(array_map([static::class, 'middlewareHash'], $middleware));
		}

		return serialize($middleware);
	}

	/**
	 * Normalize một middleware entry thành [ClassString, methodString]
	 * - Nếu truyền string -> ['ClassName', 'handle']
	 * - Nếu truyền ['Class', 'method'] -> đảm bảo method có, nếu không có -> 'handle'
	 */
	private function normalizeMiddleware($middleware) {
		// Case: class string → auto gán method handle
		if (is_string($middleware)) {
			return [$middleware, 'handle'];
		}

		// Case: array => có thể là ['Class','method'] hoặc [[...]] (chỉ lấy phần tử đầu nếu là array-of-array)
		if (is_array($middleware)) {
			// Nếu người ta truyền nested array như [[Class,method]] (1 phần tử mảng)
			if (count($middleware) === 1 && is_array($middleware[0])) {
				$middleware = $middleware[0];
			}

			// Nếu là associative like ['relation' => 'OR'] thì bỏ (không phải middleware)
			if (array_key_exists('relation', $middleware)) {
				// Không xử lý ở đây; caller đã tách relation trước rồi
				return $middleware;
			}

			// Nếu truyền chỉ class tại index 0
			if (isset($middleware[0]) && is_string($middleware[0])) {
				if (!isset($middleware[1]) || $middleware[1] === null) {
					$middleware[1] = 'handle';
				}
				return [$middleware[0], $middleware[1]];
			}

			// Nếu mảng khác (không chuẩn) — trả về như fallback (serialize sẽ giúp loại trùng)
			return $middleware;
		}

		// fallback: trả nguyên giá trị
		return $middleware;
	}

	/*
	 *
	 */

	/*
	 * Các hàm đọc giống \Illuminate\Routing\Route, để request()->routeIs(), request()->fingerprint(),
	 * Route::current() và package Laravel (Livewire, Debugbar...) dùng được với route của WPSP.
	 * Không dùng class của Illuminate để bản đầy đủ và bản LITE giống nhau.
	 */

	/** Tên route có khớp một trong các mẫu không. Vd: named('wpsp.*', 'auth.login'). */
	public function named(...$patterns): bool {
		if ($this->name === null) return false;

		array_walk_recursive($patterns, function($pattern) use (&$matched) {
			$regex   = str_replace('\*', '.*', preg_quote((string)$pattern, '#'));
			$matched = $matched || preg_match('#^' . $regex . '\z#su', $this->name) === 1;
		});

		return (bool)$matched;
	}

	/**
	 * Route ứng với một request HTTP, không phải hook (action(), filter()) hay thành phần WordPress (shortcode, block, meta box...).
	 */
	public function isHttp(): bool {
		return in_array($this->type, self::HTTP_TYPES, true) && !in_array($this->method, ['action', 'filter'], true);
	}

	public function uri(): string {
		return (string)$this->fullPath;
	}

	public function methods(): array {
		$method = strtoupper((string)$this->method);
		return $method === 'GET' ? ['GET', 'HEAD'] : [$method];
	}

	public function hasParameters(): bool {
		return (bool)$this->parameters();
	}

	public function hasParameter($name): bool {
		return array_key_exists($name, $this->parameters());
	}

	public function originalParameters(): array {
		return $this->parameters();
	}

	public function originalParameter($name, $default = null) {
		return $this->parameter($name, $default);
	}

	public function parametersWithoutNulls(): array {
		return array_filter($this->parameters(), fn($value) => $value !== null);
	}

	public function parameterNames(): array {
		return array_keys($this->parameters());
	}

	public function setParameter($name, $value): void {
		$this->parameters[$name] = $value;
	}

	public function forgetParameter($name): void {
		unset($this->parameters[$name]);
	}

	/** fullPath đã gồm prefix, nên không có prefix riêng để trả về. */
	public function getPrefix(): ?string {
		return null;
	}

	public function getAction($key = null) {
		$isClosure = $this->callback instanceof \Closure;

		$action = [
			'uses'       => $isClosure ? $this->callback : $this->getActionName(),
			'controller' => $isClosure ? null : $this->getActionName(),
			'as'         => $this->name,
			'middleware' => $this->gatherMiddleware(),
		];

		return $key === null ? $action : ($action[$key] ?? null);
	}

	public function getActionMethod(): string {
		return is_array($this->callback) ? (string)($this->callback[1] ?? '') : 'Closure';
	}

	public function getControllerClass(): ?string {
		$class = is_array($this->callback) ? ($this->callback[0] ?? null) : null;
		return is_object($class) ? get_class($class) : $class;
	}

	/**
	 * Method chưa hỗ trợ, gọi nối tiếp trong tệp route: where(), withoutMiddleware(), missing(), defaults()... hoặc gõ sai tên.
	 *
	 * Tệp route chạy ở mọi request, nên để PHP báo "undefined method" thì cả website lỗi 500 chỉ vì một route.\
	 * Bỏ hẳn route đó và ghi log, không giữ lại route: ->where('file', '[a-z]+') hay ->midleware(Admin::class) bị lờ đi
	 * sẽ mở ra một route không còn ràng buộc, không còn kiểm quyền.
	 */
	public function __call($method, $arguments) {
		// Route đã chạy: lời gọi này không nằm trong tệp route (vd: package gọi request()->route()->...) → báo lỗi như bình thường.
		if ($this->executed) {
			throw new \BadMethodCallException(sprintf('Method %s::%s does not exist.', static::class, $method));
		}

		foreach ([$this, ...$this->siblings] as $route) {
			$this->funcs->_getRouteManager()?->removeRoute($route);
			$this->funcs->_getRouteMap()?->remove($route);
		}

		return BaseRoute::reportIgnoredRoute(
			'Route::' . $this->method . '()->' . $method,
			sprintf('%s route [%s] ignored. This method does not exist. Supported: name, middleware, can, namespace, version.', $this->type, $this->fullPath)
			. (stripos($method, 'where') === 0 ? ' To limit a parameter, write the pattern in the path: (?P<id>\d+).' : '')
		);
	}

	/** Giống Laravel: $route->id là tham số "id" của route. */
	public function __get($key) {
		return $this->parameter($key);
	}

	/*
	 *
	 */

	public function getName() {
		return $this->name;
	}

	public function getActionName() {
		// Closure không đọc được như mảng → lỗi "Cannot use object of type Closure as array".
		return is_array($this->callback) ? $this->getControllerClass() . '@' . $this->getActionMethod() : 'Closure';
	}

	public function getDomain() {
		return parse_url($this->funcs->config('app.url'), PHP_URL_HOST);
	}

	/*
	 *
	 */

	public function gatherMiddleware() {
		$lines = [];

		// Mỗi phần tử là một nhóm: middleware của Route::middleware()->group(), của từng lần gọi ->middleware(), ->can().
		foreach ((array)$this->middlewares as $blocks) {
			if ($this->isMiddlewareLeaf($blocks)) {
				$blocks = [$blocks];
			}

			// Xác định $blocks là 1 block đơn hay danh sách nhiều block.
			// Block đơn: có key 'relation', HOẶC phần tử [0] là 1 leaf (Closure, [class, method]).
			$isSingleBlock = array_key_exists('relation', $blocks) || $this->isMiddlewareLeaf($blocks[0] ?? null);

			if ($isSingleBlock) {
				$this->flattenMiddlewareBlock($blocks, $lines);
			}
			else {
				$lines[] = 'AND';
				foreach ($blocks as $block) {
					$this->flattenMiddlewareBlock($this->isMiddlewareLeaf($block) ? [$block] : (array)$block, $lines);
				}
			}
		}

		return $lines;
	}

	/**
	 * Một middleware, không phải nhóm middleware: Closure, 'tên', [class, method].
	 */
	private function isMiddlewareLeaf($middleware): bool {
		return !is_array($middleware)
			|| (is_string($middleware[0] ?? null) && !array_key_exists('relation', $middleware));
	}

	/**
	 * Tên để hiển thị của một middleware, hoặc "(OR: a, b)" với nhóm lồng bên trong.
	 */
	private function middlewareLabel($middleware): string {
		if ($middleware instanceof \Closure) {
			return 'Closure';
		}

		if ($this->isMiddlewareLeaf($middleware)) {
			$name = is_array($middleware) ? $middleware[0] : $middleware;
			return is_string($name) ? $name : get_debug_type($name);
		}

		$relation = strtoupper($middleware['relation'] ?? 'AND');
		unset($middleware['relation']);

		return '(' . $relation . ': ' . implode(', ', array_map([$this, 'middlewareLabel'], $middleware)) . ')';
	}

	public function flattenMiddlewareBlock(array $block, array &$lines): void {
		$relation = strtoupper($block['relation'] ?? 'AND');
		unset($block['relation']);

		// Middleware để trống, vd: ->middleware($condition ? A::class : null).
		$block = array_filter($block);
		$items = array_values(array_map([$this, 'middlewareLabel'], $block));

		$count = count($items);
		foreach ($items as $i => $name) {
			if ($i === 0 && $i === $count - 1) {
				$lines[] = '['.$relation.': '.$name.']';
			}
			elseif ($i === 0) {
				$lines[] = '['.$relation.': '.$name;
			}
			elseif ($i === $count - 1) {
				$lines[] = $name.']';
			}
			else {
				$lines[] = $name;
			}
		}
	}

}

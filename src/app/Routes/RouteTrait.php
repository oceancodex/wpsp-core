<?php

namespace WPSPCORE\App\Routes;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Container\BoundMethod;
use Illuminate\Container\Container;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Exceptions\OriginMismatchException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as LaravelResponse;
use Illuminate\Routing\Router;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Illuminate\View\ViewException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use WPSPCORE\App\Auth\Access\CapabilityFallback;
use WPSPCORE\App\Database\OptionModel;
use WPSPCORE\App\Database\UserModel;
use WPSPCORE\App\Exceptions\Handler as ExceptionHandler;
use WPSPCORE\App\Http\Middleware\PreventRequestsDuringMaintenance;
use WPSPCORE\App\Http\Middleware\ThrottleRequests;
use WPSPCORE\App\Routes\Ajaxs\Ajaxs;
use WPSPCORE\App\Routes\Apis\Apis;
use WPSPCORE\App\Routes\FrontPages\FrontPages;
use WPSPCORE\App\Routes\RewriteFrontPages\RewriteFrontPages;
use WPSPCORE\App\Support\SharedState;
use WPSPCORE\App\Traits\MiddlewareHeadersTrait;

/**
 * RouteTrait — bản CORE.
 *
 * Yêu cầu laravel/framework (Illuminate Container, Http, Routing, Cache, Eloquent).
 *
 * - Response cho $next       → Symfony Response.
 * - Container / DI            → Illuminate Container (make / call).
 * - Ngữ cảnh toàn cục         → Container::setInstance(), Facade, Model resolver (gắn lại mỗi lần gọi).
 * - Throttle                  → Illuminate ThrottleRequests + RateLimiter từ container.
 * - Có Eloquent model binding.
 *
 * ---------------------------------------------------------------------
 * CẤU TRÚC FILE (giống nhau giữa WPSPCORE và WPSPCORELITE)
 * ---------------------------------------------------------------------
 *
 * Từ section MIDDLEWARE đến hết section UTILS: GIỐNG HỆT NHAU giữa 2 bản.
 * Section "RIÊNG CỦA BẢN ..." ở cuối file: các method cùng tên, cùng vai trò
 * nhưng khác cách cài đặt do nền tảng (Illuminate hay PHP thuần).
 * Khi compare 2 file, khác biệt chỉ nằm ở: docblock đầu file, các dòng `use`
 * và section cuối.
 *
 * Khi sửa phần chung: sửa ở 1 bản rồi copy nguyên văn sang bản kia.
 *
 * ---------------------------------------------------------------------
 * NGỮ NGHĨA CHUNG (giữ 2 bản giống nhau khi port code)
 * ---------------------------------------------------------------------
 *
 * 1. Middleware trả redirect (3xx) mà KHÔNG gọi $next → FAIL, và response đó
 *    được ghi nhớ để nơi gọi gửi đi (sendBlockedMiddlewareResponse()).
 * 2. Closure middleware nhận thêm $args (tham số thứ 3).
 * 3. Hook args của WordPress (add_action / add_filter) được map theo signature,
 *    có xét type, và ưu tiên cao nhất. Placeholder '' của do_action() không
 *    đối số được bỏ qua (trừ route Filters).
 * 4. Throttle đếm đúng 1 lần cho mỗi (request, signature).
 * 5. [Class, 'method'] ở top-level là middleware lá; truyền 1 middleware đơn lẻ được.
 * 6. Phân quyền kiểu Laravel: middleware 'can:update,post', RouteData::can(),
 *    controller middleware (authorizeResource(), ->middleware()->only(), HasMiddleware)
 *    chạy ngay trước action của route. Xem section AUTHORIZATION.
 *
 * ---------------------------------------------------------------------
 * BẤT BIẾN QUAN TRỌNG (KHÔNG ĐƯỢC PHÁ KHI TỐI ƯU)
 * ---------------------------------------------------------------------
 *
 * 1. Mỗi lần gọi callback, ngữ cảnh container PHẢI trỏ về đúng application
 *    của plugin đang chạy (xem bindContainerContext()). Ngữ cảnh được gắn
 *    TẠI THỜI ĐIỂM GỌI callback, không chỉ lúc tạo closure: giữa 2 thời điểm
 *    đó plugin khác có thể đã chạy.
 *
 * 2. Request dùng để bind PHẢI là request hiện tại của plugin ($this->request,
 *    đã gắn session). Chỉ capture() khi không có. Request mới không có session:
 *    back() không lấy được URL trước, còn errors / old input không đọc được.
 *
 * 3. Dữ liệu theo request (kết quả throttle, response bị chặn) được nhớ theo
 *    TỪNG request object (attributes / WeakMap), không theo spl_object_id.
 */
trait RouteTrait {

	use MiddlewareHeadersTrait;

	/**
	 * Đang chạy request REST nội bộ: bị từ chối thì ném lỗi thay vì gửi response rồi exit (xem Apis::runRestRequest()).
	 */
	protected bool $runningInternalRestRequest = false;

	/*
	 * =====================================================================
	 * MIDDLEWARE
	 * =====================================================================
	 */

	/**
	 * Kiểm tra middleware hiện tại có phải là middleware cuối cùng trong pipeline hay không.
	 *
	 * Hàm chỉ xét các phần tử có key dạng số trong danh sách middleware,
	 * bỏ qua các phần tử cấu hình khác có key dạng chuỗi.
	 *
	 * Middleware được coi là middleware cuối cùng khi phần tử cuối cùng
	 * trong danh sách có dạng:
	 *
	 * [
	 *     TênClassMiddleware::class,
	 *     'handle'
	 * ]
	 *
	 * và tên class trùng với giá trị của tham số $currentClass.
	 *
	 * @param string $currentClass   Tên class middleware cần kiểm tra.
	 * @param mixed  $allMiddlewares Danh sách middleware của pipeline.
	 *
	 * @return bool
	 */
	protected function isLastMiddleware($currentClass, $allMiddlewares) {
		if (!is_array($allMiddlewares)) {
			return false;
		}

		// Lọc chỉ lấy key dạng số (0,1,2...)
		$middlewares = array_filter($allMiddlewares, 'is_int', ARRAY_FILTER_USE_KEY);

		if (empty($middlewares)) {
			return false;
		}

		// Lấy phần tử cuối cùng
		$last = end($middlewares);

		// dạng: [ 'ClassName', 'handle' ]
		return is_array($last) && isset($last[0]) && $last[0] === $currentClass;
	}

	/**
	 * Kiểm tra xem route hiện tại có vượt qua toàn bộ middleware hay không.
	 *
	 * Middleware được tổ chức thành nhiều "block middleware".
	 * Mỗi block có thể chứa một hoặc nhiều middleware và có thể định nghĩa
	 * quan hệ đánh giá thông qua key `relation`:
	 *
	 * - AND: tất cả middleware trong block phải PASS.
	 * - OR : chỉ cần một middleware trong block PASS.
	 *
	 * Route chỉ được coi là PASS khi tất cả các block middleware đều PASS.
	 * Block có thể lồng nhau vô hạn cấp (phần tử con là mảng có key 'relation').
	 * Đánh giá có short-circuit: AND dừng ở FAIL đầu tiên, OR dừng ở PASS đầu tiên,
	 * nên các middleware phía sau sẽ KHÔNG chạy.
	 *
	 * Phần tử top-level có thể là:
	 * - Mảng block (có hoặc không có 'relation', mặc định AND).
	 * - Middleware lá: string / Closure / [ClassName::class, 'method'].
	 *
	 * Middleware hỗ trợ các định dạng:
	 *
	 * - Closure                       → function($request, $next, $args)
	 * - ClassName::class
	 * - [ClassName::class, 'method']
	 * - 'throttle:60,1' / 'throttle:30rpm' / ['throttle:api'] / ThrottleRequests::using('api')
	 * - 'can:update,post' / 'can:create,App\Models\Post' / Authorize::using('update', 'post')
	 *   (Gate / Policy, xem runCanMiddleware())
	 * - 'auth:sanctum' / RoleMiddleware::class . ':editor' / [ClassName::class, 'tên:giá trị']
	 *   (tên ngắn và tham số, xem classMiddlewareLeaf())
	 *
	 * Giá trị trả về của middleware:
	 *
	 * - true / false                        : PASS / FAIL
	 * - \WP_Error                           : FAIL
	 * - Response status >= 400              : FAIL
	 * - Response 3xx mà KHÔNG gọi $next     : FAIL (middleware đang chặn + redirect, vd: redirect login)
	 * - Response còn lại / null             : PASS
	 *
	 * Header và cookie đặt trên response của $next($request) được chuyển sang kết quả thật của route (xem MiddlewareHeadersTrait).
	 * Action chạy sau khi mọi middleware đã chạy xong, nên nội dung và mã trạng thái đặt trên response đó không có tác dụng.
	 *
	 * Khi FAIL vì một Response, response đó được ghi nhớ:
	 * nơi gọi dùng sendBlockedMiddlewareResponse() để gửi redirect / lỗi đi.
	 *
	 * Thông tin block hiện tại sẽ được truyền vào `$args['current_block_middleware']`
	 * (middleware dạng class nhận qua DI param tên `$args`, Closure nhận ở tham số thứ 3).
	 *
	 * Ví dụ:
	 *
	 * [
	 *     [
	 *         'relation' => 'AND',
	 *         AuthMiddleware::class,
	 *         VerifiedMiddleware::class,
	 *     ],
	 *     [
	 *         'relation' => 'OR',
	 *         AdminMiddleware::class,
	 *         ManagerMiddleware::class,
	 *     ],
	 * ]
	 *
	 * Trong ví dụ trên:
	 * - AuthMiddleware và VerifiedMiddleware đều phải PASS.
	 * - AdminMiddleware hoặc ManagerMiddleware chỉ cần một PASS.
	 *
	 * Luồng xử lý:
	 *
	 * isPassedMiddleware()
	 *  └─ evaluateMiddlewareBlock()      block AND / OR
	 *      └─ evaluateMiddlewareNode()   block con hoặc middleware lá
	 *          ├─ normalizeMiddlewareLeaf()
	 *          └─ runMiddlewareLeaf()
	 *              ├─ runThrottleMiddleware()
	 *              ├─ runCanMiddleware()
	 *              └─ isPassedResult()
	 *
	 * @param array $middlewares Danh sách middleware block cần kiểm tra.
	 * @param mixed $request     Request hiện tại. Nếu null sẽ tự động lấy từ container.
	 * @param array $args        Dữ liệu bổ sung được truyền vào middleware.
	 *
	 * @return bool Trả về true nếu toàn bộ middleware đều PASS, ngược lại false.
	 */
	protected function isPassedMiddleware($middlewares = [], $request = null, $args = []) {
		$request = $request ?? $this->resolveCurrentRequest();

		// Middleware gọi helper / facade (auth(), redirect(), session(), RateLimiter::...)
		// → phải chạy trong đúng container của plugin này, không phải plugin chạy trước.
		$this->bindContainerContext();

		// Mỗi lần đánh giá bắt đầu sạch: bỏ response bị chặn và message phân quyền
		// của lần đánh giá trước (không để lý do cũ lọt sang route / lần kiểm tra khác).
		$this->forgetBlockedMiddlewareResponse($request);
		$this->requestStash($request, $this->authorizationMessageKey(), null);
		$this->requestStash($request, $this->middlewareHeadersKey('passed'), null);

		// Cho phép truyền 1 middleware đơn lẻ (string / Closure) thay vì mảng.
		// Không dùng (array) vì (array)$closure = [] → middleware bị bỏ qua.
		if (!is_array($middlewares)) {
			$middlewares = empty($middlewares) ? [] : [$middlewares];
		}

		$args        = (array)$args;
		$middlewares = array_merge($this->maintenanceMiddleware($args['route'] ?? null), $middlewares);

		// Không có middleware → pass
		if (empty($middlewares)) {
			return true;
		}

		$middlewares = $this->withoutExcludedMiddleware($middlewares, $args['route'] ?? null);

		// Mỗi phần tử top-level là 1 block. Route PASS khi TẤT CẢ block PASS.
		foreach ($middlewares as $blockMiddleware) {
			$passed = (is_array($blockMiddleware) && !$this->isClassMethodLeaf($blockMiddleware))
				? $this->evaluateMiddlewareBlock($blockMiddleware, $args, $request)
				: $this->evaluateMiddlewareNode($blockMiddleware, $args, $request); // top-level lá: string / Closure / [Class, 'method']

			if (!$passed) {
				return false;
			}
		}

		$this->forgetBlockedMiddlewareResponse($request);

		// Chưa gửi: route này có thể không phải trang đang mở, vd: các menu quản trị khác.
		if (($args['route'] ?? null) instanceof RouteData) {
			$this->requestStash($request, $this->middlewareHeadersKey($args['route']), $this->requestStash($request, $this->middlewareHeadersKey('passed')));
		}

		return true;
	}

	/**
	 * Bỏ các middleware mà action của route loại ra bằng #[WithoutMiddleware(...)] (Laravel), kể cả middleware khai báo ở route
	 * và ở nhóm route.
	 *
	 * Phải bỏ hẳn khỏi cây chứ không coi là "đạt": trong nhóm OR, một phần tử đạt sẽ mở route cho mọi người.
	 */
	protected function withoutExcludedMiddleware(array $middlewares, $route): array {
		$callback = $route instanceof RouteData ? $route->callback : null;

		if (!is_array($callback) || !isset($callback[0], $callback[1]) || !is_string($callback[1])) {
			return $middlewares;
		}

		$excluded = $this->controllerAttributes($callback[0], $callback[1], 'Illuminate\\Routing\\Attributes\\Controllers\\WithoutMiddleware');

		if (empty($excluded)) {
			return $middlewares;
		}

		$excluded = array_map([$this, 'middlewareFullName'], $excluded);

		// Phân biệt nhóm và middleware lá giống isPassedMiddleware() (cấp ngoài cùng) và evaluateMiddlewareBlock() (các cấp trong).
		$filter = function(array $nodes, bool $isRoot = false) use (&$filter, $excluded) {
			foreach ($nodes as $key => $node) {
				if ($key === 'relation') {
					continue;
				}

				if (is_array($node) && ($isRoot ? !$this->isClassMethodLeaf($node) : array_key_exists('relation', $node))) {
					$nodes[$key] = $filter($node);
				}
				elseif ($this->isExcludedMiddleware($node, $excluded)) {
					unset($nodes[$key]);
				}
			}

			return $nodes;
		};

		return $filter($middlewares, true);
	}

	/**
	 * Giống Laravel: trùng tên (kèm tham số), hoặc là class con của class bị loại. Closure không loại được.
	 */
	protected function isExcludedMiddleware($middleware, array $excluded): bool {
		$name = is_array($middleware) ? ($middleware[0] ?? null) : $middleware;

		if (!is_string($name)) {
			return false;
		}

		$name = $this->middlewareFullName($name);

		foreach ($excluded as $exclude) {
			if ($name === $exclude || (class_exists($name) && class_exists($exclude) && is_subclass_of($name, $exclude))) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Đổi tên ngắn thành tên class để so sánh: 'auth:api' → 'Illuminate\Auth\Middleware\Authenticate:api'.
	 */
	protected function middlewareFullName(string $name): string {
		[$class, $params] = array_pad(explode(':', ltrim($name, '\\'), 2), 2, null);

		if (!class_exists($class)) {
			$target = $this->middlewareAlias($class);
			$class  = is_string($target) ? ltrim($target, '\\') : $class;
		}

		return $params === null ? $class : $class . ':' . $params;
	}

	/**
	 * Mảng có phải middleware lá dạng [ClassName::class, 'method'] hay không.
	 *
	 * Chỉ trả true khi KHÔNG thể là block: đúng 2 phần tử key 0/1, phần tử sau KHÔNG
	 * phải class, và:
	 * - phần tử đầu là class tồn tại, phần tử sau là method của class đó; hoặc
	 * - phần tử sau là 'handle' (dạng [middleware, 'handle'] do BaseRoute / RouteData chuẩn hoá ra).
	 *
	 * ['can:a', 'can:b'] là block gồm hai middleware, không phải middleware lá.
	 * Một block [A, 'x'] với 'x' không phải class thì vốn đã luôn FAIL,
	 * nên nhận diện này không làm thay đổi route nào đang chạy đúng.
	 */
	protected function isClassMethodLeaf(array $node): bool {
		if (
			count($node) !== 2
			|| !isset($node[0], $node[1])
			|| !is_string($node[0])
			|| !is_string($node[1])
			|| class_exists($node[1])
		) {
			return false;
		}

		// ['can:update,post', 'handle'], ['auth:sanctum', 'handle'], [RoleMiddleware::class . ':editor', 'handle']...
		if ($node[1] === 'handle') {
			return true;
		}

		return class_exists($node[0]) && method_exists($node[0], $node[1]);
	}

	/**
	 * Đánh giá 1 node: middleware lá hoặc block con (mảng có key 'relation').
	 *
	 * Mảng KHÔNG có 'relation' ở cấp này được hiểu là middleware lá dạng
	 * [Class, 'method'] / ['throttle:...'].
	 */
	protected function evaluateMiddlewareNode($node, array $args, $request): bool {
		if (is_array($node) && array_key_exists('relation', $node)) {
			return $this->evaluateMiddlewareBlock($node, $args, $request);
		}

		$mw = $this->normalizeMiddlewareLeaf($node, $args);

		// Để trống → không có gì phải kiểm tra.
		if ($mw === null) {
			return true;
		}

		return $this->runMiddlewareLeaf($mw, $request);
	}

	/**
	 * Đánh giá 1 block theo relation (mặc định AND).
	 * Các phần tử con có thể là middleware lá hoặc block con lồng nhau, đệ quy vô hạn cấp.
	 */
	protected function evaluateMiddlewareBlock(array $block, array $args, $request): bool {
		$relation = strtoupper((string)($block['relation'] ?? 'AND'));

		// Bỏ phần tử để trống: trong nhóm OR, một phần tử null được tính là đạt thì route mở cho mọi người.
		$block = array_filter($block, fn($child) => !$this->isEmptyMiddleware($child));

		// Block gốc (còn 'relation') cho middleware đọc.
		$args['current_block_middleware'] = $block;

		$children = $block;
		unset($children['relation']);

		if (empty($children)) {
			return true;
		}

		if ($relation === 'OR') {
			// Nhánh OR thua rồi nhánh sau thắng: response "chặn" và message phân quyền của
			// nhánh thua không phải lý do route bị chặn → khôi phục trạng thái trước block.
			$before        = $this->getBlockedMiddlewareResponse($request);
			$beforeMessage = $this->requestStash($request, $this->authorizationMessageKey());
			$headersKey    = $this->middlewareHeadersKey('passed');
			$beforeHeaders = $this->requestStash($request, $headersKey);

			foreach ($children as $child) {
				if ($this->evaluateMiddlewareNode($child, $args, $request)) {
					$this->requestStash($request, $this->blockedMiddlewareResponseKey(), $before);
					$this->requestStash($request, $this->authorizationMessageKey(), $beforeMessage);
					return true;
				}

				// Nhánh thua có thể gồm vài middleware đã cho qua → bỏ header của chúng.
				$this->requestStash($request, $headersKey, $beforeHeaders);
			}
			return false;
		}

		// AND
		foreach ($children as $child) {
			if (!$this->evaluateMiddlewareNode($child, $args, $request)) return false;
		}
		return true;
	}

	/**
	 * Middleware để trống, vd: ->middleware($condition ? A::class : null): null, false, [] hoặc nhóm chỉ gồm các phần tử như vậy.
	 */
	protected function isEmptyMiddleware($node): bool {
		if (!is_array($node) || !array_key_exists('relation', $node)) {
			return $node === null || $node === false || $node === [];
		}

		unset($node['relation']);

		foreach ($node as $child) {
			if (!$this->isEmptyMiddleware($child)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Chuẩn hoá 1 middleware "lá" (Closure / string / [class, method]) thành dạng runtime, null = để trống.
	 */
	protected function normalizeMiddlewareLeaf($mw, array $args): ?array {
		if ($mw instanceof \Closure) {
			return ['type' => 'closure', 'closure' => $mw, 'args' => $args];
		}

		if (is_array($mw) && isset($mw[0]) && is_string($mw[0])) {
			$method   = $mw[1] ?? 'handle';
			$can      = $this->canSignature($mw[0]);
			$throttle = $this->throttleSignature($mw[0]);

			// [['can:a', 'can:b']] thiếu 'relation' → báo lỗi, không lặng lẽ bỏ middleware thứ hai.
			if (($can || $throttle) && $method !== 'handle') {
				return ['type' => 'invalid', 'message' => sprintf('Middleware [%s] has no method [%s].', $mw[0], is_string($method) ? $method : get_debug_type($method))];
			}

			if ($can) {
				return ['type' => 'can', 'value' => $can, 'args' => $args];
			}
			if ($throttle) {
				return ['type' => 'throttle', 'value' => $throttle, 'args' => $args];
			}
			return $this->classMiddlewareLeaf($mw[0], $method, $args);
		}

		if (is_string($mw)) {
			if ($can = $this->canSignature($mw)) {
				return ['type' => 'can', 'value' => $can, 'args' => $args];
			}
			if ($throttle = $this->throttleSignature($mw)) {
				return ['type' => 'throttle', 'value' => $throttle, 'args' => $args];
			}
			return $this->classMiddlewareLeaf($mw, 'handle', $args);
		}

		if ($this->isEmptyMiddleware($mw)) {
			return null;
		}

		// new A(), [new A(), 'handle'], [[A::class, 'handle'], [B::class, 'handle']] thiếu 'relation'...
		return ['type' => 'invalid', 'message' => sprintf(
			'Route middleware of type [%s] is not supported. Use a class name, a Closure or a block with "relation".',
			get_debug_type(is_array($mw) ? reset($mw) : $mw)
		)];
	}

	/**
	 * 'throttle', 'throttle:60,1', 'throttle:30rpm' → giữ nguyên.\
	 * ThrottleRequests::using('30rpm') / ThrottleRequests::with(60, 1) (dạng "Class:tham số") → 'throttle:30rpm'.\
	 * Không phải throttle → null.
	 */
	protected function throttleSignature(string $mw): ?string {
		if ($mw === 'throttle' || str_starts_with($mw, 'throttle:')) {
			return $mw;
		}

		$parts = explode(':', $mw, 2);

		if (is_a(ltrim($parts[0], '\\'), ThrottleRequests::class, true)) {
			return isset($parts[1]) && $parts[1] !== '' ? 'throttle:' . $parts[1] : 'throttle';
		}

		return null;
	}

	/**
	 * 'can:update,post' → giữ nguyên.\
	 * Authorize::using('update', 'post') (dạng "Illuminate\Auth\Middleware\Authorize:update,post") → 'can:update,post'.\
	 * Không phải can → null.
	 */
	protected function canSignature(string $mw): ?string {
		if (str_starts_with($mw, 'can:')) {
			return $mw;
		}

		$parts = explode(':', $mw, 2);

		if (isset($parts[1]) && $parts[1] !== '' && ltrim($parts[0], '\\') === 'Illuminate\\Auth\\Middleware\\Authorize') {
			return 'can:' . $parts[1];
		}

		return null;
	}

	/**
	 * Chạy 1 middleware đã normalize, trả về true (PASS) / false (FAIL).
	 * FAIL vì một Response → ghi nhớ response đó (xem sendBlockedMiddlewareResponse()).
	 */
	protected function runMiddlewareLeaf(array $mw, $request): bool {
		if ($mw['type'] === 'throttle') {
			return $this->runThrottleMiddleware($mw['value'], $request);
		}

		if ($mw['type'] === 'can') {
			return $this->runCanMiddleware($mw['value'], $request, $mw['args']);
		}

		if ($mw['type'] === 'invalid') {
			return $this->blockInvalidMiddleware($mw['message'], $request);
		}

		// Theo dõi middleware có gọi $next hay không → phân biệt "cho qua" và "chặn + redirect".
		$nextResponse = null;
		$next         = function() use (&$nextResponse) {
			return $nextResponse ??= $this->makeNextResponse();
		};

		try {
			if ($mw['type'] === 'closure') {
				// Tham số thừa được PHP bỏ qua nếu closure không khai báo $args.
				$res = ($mw['closure'])($request, $next, $mw['args']);
			}
			else {
				$instance = $this->containerMake($mw['class']);

				$this->rememberTerminableMiddleware($instance, $request);

				$res = $this->callMiddleware([$instance, $mw['method']], $request, $next, $mw['args'], $mw['params']);
			}
		}
		catch (\Throwable $e) {
			// abort(), $this->authorize()... trong middleware = chặn route này. Lỗi thật được ném lại.
			$this->blockByException($e, $request);
			return false;
		}

		$passed = $this->isPassedResult($res, $nextResponse !== null);

		if (!$passed) {
			$this->rememberBlockedMiddlewareResponse($request, $res);
		}
		elseif ($nextResponse !== null && is_object($res)) {
			$this->rememberMiddlewareHeaders($request, $res, $nextResponse);
		}

		return $passed;
	}

	/**
	 * Quy đổi kết quả trả về của middleware thành PASS (true) / FAIL (false).
	 */
	protected function isPassedResult($res, bool $nextCalled = true): bool {
		if (is_bool($res)) {
			return $res;
		}

		if ($res instanceof \WP_Error) {
			return false;
		}

		$status = $this->getResponseStatusCode($res);

		if ($status === null) {
			return true;
		}

		if ($status >= 400) {
			return false;
		}

		// Redirect mà không đi qua $next = middleware đang chặn request.
		if ($status >= 300 && !$nextCalled) {
			return false;
		}

		return true;
	}

	/**
	 * Chạy throttle: ThrottleRequests + RateLimiter của plugin.\
	 * Mỗi signature (vd: 'throttle:60,1', 'throttle:30rpm') chỉ đếm đúng 1 lần / request:
	 * cùng 1 signature xuất hiện ở nhiều block / nhiều route trong 1 request chỉ tăng bộ đếm 1 lần.
	 *
	 * - 'throttle'               → 60 request / phút
	 * - 'throttle:60,1'          → 60 request / 1 phút
	 * - 'throttle:100,60,export' → 100 request / giờ, bộ đếm riêng "export"
	 * - 'throttle:10|60,1'       → khách 10, user đăng nhập 60 / phút
	 * - 'throttle:30rpm'         → named limiter: RateLimiter::for('30rpm', fn($request) => Limit::perMinute(30))
	 *
	 * Vượt giới hạn / lỗi → dừng request luôn (xem respondThrottleFailure()):
	 * 429 (JSON nếu client muốn JSON, ngược lại wp_die) + Retry-After / X-RateLimit-*.
	 */
	protected function runThrottleMiddleware(string $value, $request): bool {
		$memoKey = '_' . $this->hookPrefix() . '_throttle.' . $value;
		$cached  = $this->requestStash($request, $memoKey);

		if ($cached !== null) {
			return (bool)$cached; // dùng lại kết quả, không increment/ghi cache lần nữa
		}

		$parts      = explode(':', $value, 2);
		$parameters = (isset($parts[1]) && $parts[1] !== '') ? array_map('trim', explode(',', $parts[1])) : [];
		$passed     = false;

		try {
			$middleware = $this->makeThrottleMiddleware($parameters);

			$response = $middleware->handle($request, function() {
				return $this->makeNextResponse();
			}, ...$parameters);

			// X-RateLimit-* được gắn vào response giả của $next → gửi ra client.
			$this->sendHeaders($this->rateLimitHeaders($response));

			$passed = true;
		}
		catch (\Throwable $e) {
			$this->respondThrottleFailure($e);
		}

		$this->requestStash($request, $memoKey, $passed);

		return $passed;
	}

	/**
	 * Lấy các header Retry-After / X-RateLimit-* từ response (duck-typing).
	 * Chỉ lấy các header này để không gửi nhầm Cache-Control / Date của response giả.
	 */
	protected function rateLimitHeaders($response): array {
		if (!is_object($response)) {
			return [];
		}

		if (method_exists($response, 'get_headers')) {
			$headers = (array)$response->get_headers();
		}
		elseif (isset($response->headers) && is_object($response->headers) && method_exists($response->headers, 'all')) {
			$headers = (array)$response->headers->all();
		}
		else {
			return [];
		}

		return array_filter($headers, function($name) {
			$name = strtolower((string)$name);
			return str_starts_with($name, 'x-ratelimit-') || $name === 'retry-after';
		}, ARRAY_FILTER_USE_KEY);
	}

	/*
	 * =====================================================================
	 * AUTHORIZATION (GATE / POLICY)
	 * =====================================================================
	 *
	 * 3 cách dùng, cùng 1 cơ chế:
	 *
	 * 1. Middleware ở route:  Route::middleware('can:update,post')->get(...)
	 *                         Route::get(...)->middleware(Authorize::using('update', 'post'))
	 * 2. RouteData::can():    Route::get(...)->can('update', 'post')   (giống Laravel 12)
	 * 3. Controller middleware trong page class (chạy ngay trước action của route):
	 *    $this->authorizeResource(Post::class, 'post');                 (AuthorizesRequests)
	 *    $this->middleware('can:update,post')->only('edit', 'update');
	 *    hoặc implements HasMiddleware + static middleware() (Laravel 11+).
	 *
	 * Tham số model ('post') được resolve giống Authorize middleware của Laravel:
	 * - Có dấu "\"      → tên class, giữ nguyên (viewAny / create): 'can:create,App\Models\Post'.
	 * - Trong nháy      → chuỗi literal: "can:edit,'draft'".
	 * - Còn lại         → tham số route cùng tên (xem resolveMiddlewareParameter()):
	 *                     action khai báo kiểu Model → model binding; ngược lại giá trị thô.
	 */

	/**
	 * Chạy middleware 'can:ability,model1,model2...'.
	 *
	 * Từ chối → FAIL. Message của Policy (Response::deny('...')) được nhớ lại để nơi gọi
	 * hiển thị (xem lastAuthorizationMessage()), kèm action "{app}_authorization_denied".
	 */
	protected function runCanMiddleware(string $value, $request, array $args): bool {
		$parts   = array_map('trim', explode(',', substr($value, 4)));
		$ability = array_shift($parts);

		if ($ability === '') {
			return false;
		}

		$arguments = [];
		try {
			foreach ($parts as $model) {
				if ($model !== '') {
					$arguments[] = $this->resolveAuthorizationArgument($model, $request, $args);
				}
			}
		}
		catch (\Throwable $e) {
			if ($this->getResponseStatusCode($e) === null) {
				throw $e;
			}

			// Tham số không hợp lệ (404) = chặn route này, trang lỗi chỉ gửi khi route được truy cập.
			$this->rememberBlockedMiddlewareResponse($request, $e);
			return false;
		}

		[$allowed, $message, $status] = $this->authorizeAbility($ability, $arguments, $request);

		if (!$allowed) {
			// Policy từ chối bằng denyAsNotFound() / denyWithStatus() → trang lỗi mang đúng mã đó thay vì 403.
			if ($status !== null) {
				$this->rememberBlockedMiddlewareResponse($request, $this->makeDenialException($status, (string)$message));
			}

			// Lý do do chính Policy đưa ra, khác với dòng chẩn đoán và message mặc định bên dưới (xem rememberPolicyDenial()).
			$reason = $message ?: ($this->requestStash($request, $this->authorizationMessageKey())['reason'] ?? null);

			// WP_DEBUG + Gate từ chối mà không có message (thường là Gate không gọi tới Policy):
			// tự chẩn đoán để biết vì sao (user, đối số, Policy...).
			if (!$message && defined('WP_DEBUG') && WP_DEBUG) {
				$message = $value . ' is denied. ' . $this->describeAuthorizationContext($ability, $arguments);
			}

			$this->requestStash($request, $this->authorizationMessageKey(), [
				'message' => $message ?: 'This action is unauthorized.',
				'reason'  => $reason,
			]);

			if (function_exists('do_action')) {
				do_action($this->hookPrefix() . '_authorization_denied', $ability, $arguments, $message, $request);
			}
		}

		return $allowed;
	}

	/**
	 * 1 tham số của 'can:' → đối số cho Gate (giống Authorize::getModel() của Laravel).
	 */
	protected function resolveAuthorizationArgument(string $model, $request, array $args) {
		$model = trim($model);

		// Tên class (vd: App\Models\Post) → giữ nguyên, Gate tìm Policy theo class.
		if (str_contains($model, '\\')) {
			return $model;
		}

		$value = $this->resolveMiddlewareParameter($model, $request, $args);

		if ($value !== null) {
			return $value;
		}

		// Class không có namespace (vd: \WP_Post::class → 'WP_Post'): không có tham số route cùng tên
		// → coi là tên class, để ->can('view', \WP_Post::class) tìm được Policy như tên class có namespace.
		if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $model) && (class_exists($model) || interface_exists($model))) {
			return $model;
		}

		// Chuỗi literal trong nháy: 'draft' / "draft".
		return preg_match('/^[\'"](.*)[\'"]$/', $model, $matches) ? $matches[1] : null;
	}

	/**
	 * Giá trị tham số route $name tại thời điểm chạy middleware.
	 *
	 * Thứ tự:
	 * 1) $args['parameters'] — params đã bind (controller middleware chạy ngay trước action).
	 * 2) Action của route (RouteData::$callback) khai báo param $name kiểu Model hoặc enum
	 *    → model binding (xem resolveModelParam()), case của enum (xem resolveEnumParam()).
	 * 3) Giá trị thô, đọc theo cùng thứ tự với action (xem routeInput()).
	 *
	 * Route chưa chạy getCallParams() khi middleware được đánh giá, nên phải tự
	 * so khớp fullPath với URL hiện tại (xem routeMatchSources()).
	 *
	 * Không tìm thấy model / case của enum: gửi trang lỗi 404 nếu route đang được truy cập, ngược lại chỉ chặn riêng route này
	 * (xem isServingRoute()).
	 */
	protected function resolveMiddlewareParameter(string $name, $request, array $args) {
		if (isset($args['parameters']) && is_array($args['parameters']) && array_key_exists($name, $args['parameters'])) {
			return $args['parameters'][$name];
		}

		$route = $args['route'] ?? null;

		if (!$route instanceof RouteData) {
			return null;
		}

		$sources = $this->routeMatchSources($route, $request, $args['wpRestRequest'] ?? null);
		$param   = $this->routeActionParameter($route, $name);

		// #[CurrentUser] $user...: action không nhận giá trị này từ request, nên chỉ được đọc {user} trong đường dẫn.
		if ($param !== null && $this->contextualAttribute($param)) {
			$sources = ['named' => $sources['named']];
		}

		if ($param !== null) {
			[$isBound, $value] = $this->resolveBoundParam($param, $sources, $this->isServingRoute($route, $request));
			if ($isBound) {
				return $value;
			}
		}

		unset($sources['args']);

		return $this->routeInput($sources, $name)[1];
	}

	/**
	 * Route này có đang được truy cập không?
	 *
	 * Trang quản trị, shortcode, widget, post type... chạy middleware trên mọi trang để biết có được đăng ký hay không. Nếu một route
	 * trong số đó dừng cả request thì Dashboard và các trang không liên quan cũng báo 404.
	 */
	protected function isServingRoute(RouteData $route, $request): bool {
		// Các loại này chỉ chạy middleware sau khi URL đã khớp.
		if (in_array($route->type, ['Apis', 'Ajaxs', 'FrontPages', 'RewriteFrontPages'], true)) {
			return true;
		}

		// Cùng điều kiện với AdminPages::executeMethodGet().
		return $route->type === 'AdminPages'
			&& ($request->get('page') == $route->fullPath || $this->funcs->_matchRoutePath($route->fullPath, $request->getRequestUri()));
	}

	/**
	 * Giá trị của tham số $name: lấy từ nguồn đầu tiên trong $sources có tham số đó.
	 *
	 * Middleware ("can:edit_post,id"), model binding và action đều phải đọc qua hàm này. Nếu mỗi nơi theo một thứ tự riêng thì
	 * "?id=<bài của tôi>" gửi kèm POST "id=<bài của người khác>" qua được bước kiểm quyền, còn action lại nhận bài của người khác.
	 *
	 * @return array{0: bool, 1: mixed} [có tham số này?, giá trị].
	 */
	protected function routeInput(array $sources, string $name): array {
		foreach ($sources as $values) {
			if (array_key_exists($name, $values)) {
				return [true, $values[$name]];
			}
		}

		return [false, null];
	}

	/**
	 * Dữ liệu của request theo thứ tự ưu tiên: capture trong đường dẫn → request attributes → POST → query.
	 *
	 * PHP đã giải mã GET / POST, capture được giải mã ở matchedRouteUri() / restRouteMatches(): không giải mã thêm lần nào nữa,
	 * nếu không "C++" thành "C  " và "100%25" thành "100%".
	 */
	protected function requestSources(array $matches, $request, $wpRestRequest = null): array {
		[$query, $post] = $this->requestInput($request, $wpRestRequest);

		return [
			'named'      => array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY),
			'attributes' => $this->requestBag($request, 'attributes'),
			'post'       => $post,
			'query'      => $query,
		];
	}

	/**
	 * Nguồn dữ liệu của route cho request hiện tại (giống nhánh "route khớp" của getCallParams()), kèm RouteData::$args ở cuối.
	 */
	protected function routeMatchSources(RouteData $route, $request, $wpRestRequest = null): array {
		$requestPath = (is_object($request) && method_exists($request, 'getRequestUri'))
			? (string)$request->getRequestUri()
			: (string)($_SERVER['REQUEST_URI'] ?? '');

		$fullPath  = (string)$route->fullPath;
		$regexPath = $this->funcs->_regexPath($fullPath, $route->args['force_regex'] ?? false);
		$matches   = [];

		if ($wpRestRequest instanceof \WP_REST_Request) {
			$matches = $this->restRouteMatches($wpRestRequest, $route, $regexPath);
		}
		elseif (!empty($regexPath)) {
			$this->matchedRouteUri($route, $fullPath, $regexPath, $requestPath, $matches);
		}

		return $this->requestSources((array)$matches, $request, $wpRestRequest) + ['args' => (array)$route->args];
	}

	/**
	 * Các capture của route REST, lấy từ request của WordPress (WordPress đã khớp route này).
	 *
	 * Không lấy từ URL: URL có thể kèm "?a=1" ngay sau tham số cuối, còn rest_do_request() gọi route không qua URL.
	 */
	protected function restRouteMatches(\WP_REST_Request $wpRestRequest, $route, $regexPath): array {
		// Ghép giống lúc đăng ký với register_rest_route(), xem Apis::registerRestRoute().
		$namespace = trim(($route->namespace ?? $this->defaultNamespace) . '/' . ($route->version ?? $this->defaultVersion), '/');

		$this->funcs->_pregMatch('#^/' . $namespace . '/(?:' . trim($regexPath, '\/') . ')$#iu', $wpRestRequest->get_route(), $matches);

		$captures = array_replace((array)$matches, $wpRestRequest->get_url_params());

		// "?rest_route=/ns/v1/a%20b": PHP đã giải mã khi đọc $_GET. "/wp-json/ns/v1/a%20b": WordPress giữ nguyên "%20".
		return isset($_REQUEST['rest_route']) && !$this->isInternalRestRequest($wpRestRequest) ? $captures : $this->decodeCaptures($captures);
	}

	/**
	 * Capture lấy từ URL còn ở dạng mã hóa ("a%20b") → giải mã một lần, giống $_GET.
	 */
	protected function decodeCaptures(array $matches): array {
		return array_map(fn($value) => is_string($value) ? urldecode($value) : $value, $matches);
	}

	/**
	 * Các capture dùng theo thứ tự cho những tham số không có capture cùng tên.
	 *
	 * preg_match() trả capture có tên hai lần (['id' => '3', 1 => '3']). Tham số $id đã nhận theo tên thì không dùng lại
	 * cho tham số khác: với "post/{id}", fn($id, $page = 1) phải nhận $page = 1.
	 * Capture không có tham số cùng tên vẫn dùng theo thứ tự, như Laravel: "post/{id}" với fn($postId).
	 */
	protected function positionalCaptures(array $matches, array $parameters): array {
		$names  = array_map(fn($param) => $param->getName(), $parameters);
		$values = [];
		$bound  = false;

		foreach ($matches as $key => $value) {
			if (is_string($key)) {
				$bound = in_array($key, $names, true);
				continue;
			}

			if ($key > 0 && !$bound) {
				$values[] = $value;
			}

			$bound = false;
		}

		return $values;
	}

	/**
	 * Request REST được gọi từ trong PHP (rest_do_request(), "_embed"), không phải request mà trình duyệt đang gửi.
	 */
	protected function isInternalRestRequest(\WP_REST_Request $wpRestRequest): bool {
		static $served = null;

		if (untrailingslashit($GLOBALS['wp']->query_vars['rest_route'] ?? '') !== $wpRestRequest->get_route()) {
			return true;
		}

		// POST sach gọi nội bộ GET sach: cùng đường dẫn nhưng là request khác.
		$served ??= $wpRestRequest;

		return $served !== $wpRestRequest;
	}

	/**
	 * [GET, POST] dùng cho tham số của route.
	 *
	 * Request REST nội bộ → lấy dữ liệu của chính request đó, không lấy $_GET / $_POST của trang đang mở.
	 */
	protected function requestInput($request, $wpRestRequest = null): array {
		if ($wpRestRequest instanceof \WP_REST_Request && $this->isInternalRestRequest($wpRestRequest)) {
			return [$wpRestRequest->get_query_params(), $wpRestRequest->get_json_params() ?: $wpRestRequest->get_body_params()];
		}

		return [$this->requestBag($request, 'query'), $this->requestBag($request, 'request')];
	}

	/**
	 * URL khớp với route, kèm các capture (đã giải mã) trong $matches; null nếu không khớp.
	 *
	 * - Trang admin: thử cả bản viết lại theo thứ tự tham số của route (xem Funcs::_adminRouteUris()),
	 *   để action nhận đủ tham số khi URL viết khác thứ tự.
	 * - Trang front: thử đường dẫn không kèm query string trước, để "/blog/abc?utm=1" cho ra {slug} = "abc", không phải "abc?utm=1".
	 */
	protected function matchedRouteUri($route, $fullPath, $regexPath, $requestPath, &$matches = []): ?string {
		$uris = match ($route instanceof RouteData ? $route->type : null) {
			'AdminPages'                      => $this->funcs->_adminRouteUris($fullPath, $requestPath),
			'FrontPages', 'RewriteFrontPages' => $this->requestPathCandidates((string)$fullPath, (string)$requestPath),
			default                           => [(string)$requestPath],
		};

		foreach ($uris as $uri) {
			if ($this->funcs->_pregMatch('#' . $regexPath . '#iu', $uri, $matches) || $this->funcs->_pregMatch('#' . $fullPath . '#iu', $uri, $matches)) {
				$matches = $this->decodeCaptures($matches);
				return $uri;
			}
		}

		$matches = [];

		return null;
	}

	/**
	 * Các dạng của URL hiện tại dùng để so khớp route, theo thứ tự ưu tiên.
	 *
	 * Query string và dấu "/" cuối không thuộc đường dẫn, nên /login?a=1 và /login/ vẫn khớp route "login".
	 * Route tự bắt query string (có "\?" hoặc nhóm tên "queries") thì so với URL đầy đủ trước.
	 */
	protected function requestPathCandidates(string $fullPath, string $requestUri): array {
		[$path, $query] = array_pad(explode('?', $requestUri, 2), 2, null);

		$candidates = [$path, rtrim($path, '/')];
		$full       = [$requestUri, rtrim($path, '/') . ($query === null ? '' : '?' . $query)];

		$capturesQuery = str_contains($fullPath, '\\?') || str_contains($fullPath, '(?P<queries>');

		return array_values(array_unique($capturesQuery ? array_merge($full, $candidates) : array_merge($candidates, $full)));
	}

	/**
	 * ReflectionParameter tên $name của action route ([Class, 'method']), hoặc null.
	 */
	protected function routeActionParameter(RouteData $route, string $name): ?\ReflectionParameter {
		$callback = $route->callback;

		try {
			if ($callback instanceof \Closure) {
				$reflection = new \ReflectionFunction($callback);
			}
			elseif (is_array($callback) && isset($callback[0], $callback[1]) && is_string($callback[1]) && method_exists($callback[0], $callback[1])) {
				$reflection = $this->reflectCallable($callback[0], $callback[1]);
			}
			else {
				return null;
			}
		}
		catch (\Throwable $e) {
			return null;
		}

		foreach ($reflection->getParameters() as $param) {
			if ($param->getName() === $name) {
				return $param;
			}
		}

		return null;
	}

	/**
	 * Message từ chối của lần kiểm tra quyền gần nhất trên request (Policy deny message).
	 */
	protected function lastAuthorizationMessage($request = null): ?string {
		return $this->requestStash($request ?? $this->resolveCurrentRequest(), $this->authorizationMessageKey())['message'] ?? null;
	}

	/**
	 * 'can:' bị Policy từ chối kèm lý do (Response::deny('...')) → coi là response 403 mang lý do đó, giống Laravel.
	 *
	 * Dùng cho trang front và REST. Trang admin và Ajax đã có phản hồi 403 riêng (khách ở trang admin
	 * còn phải được chuyển tới trang đăng nhập). Middleware đã chặn bằng response riêng thì giữ response đó.
	 */
	protected function rememberPolicyDenial($request = null): void {
		$request = $request ?? $this->resolveCurrentRequest();
		$reason  = $this->requestStash($request, $this->authorizationMessageKey())['reason'] ?? null;

		if ($reason !== null) {
			$this->rememberBlockedMiddlewareResponse($request, $this->makeDenialException(403, $reason));
		}
	}

	protected function authorizationMessageKey(): string {
		return '_' . $this->hookPrefix() . '_authorization_message';
	}

	/**
	 * Lỗi xảy ra khi Gate / Policy chạy (không phải kết quả "không có quyền").
	 *
	 * - WP_DEBUG: ném lại để dev thấy đúng nguyên nhân (Ignition / trang lỗi). Với 2 lỗi
	 *   hay gặp, giữ NGUYÊN loại lỗi (vẫn là \Error, không bị catch (\Exception) nuốt mất)
	 *   nhưng thêm gợi ý cách sửa vào đầu message (lỗi gốc giữ ở getPrevious()).
	 * - Production: ghi error_log, từ chối với message chung.
	 *
	 * @return array{0: bool, 1: ?string, 2: ?int}
	 */
	protected function handleAuthorizationError(\Throwable $e, string $ability, array $arguments = []): array {
		$this->reportToLaravel($e);

		if (defined('WP_DEBUG') && WP_DEBUG) {
			$hint = $this->authorizationErrorHint($e, $ability, $arguments);

			if ($hint !== null && $e instanceof \ArgumentCountError) {
				throw new \ArgumentCountError($hint . ' — ' . $e->getMessage(), 0, $e);
			}

			if ($hint !== null && $e instanceof \TypeError) {
				throw new \TypeError($hint . ' — ' . $e->getMessage(), 0, $e);
			}

			throw $e;
		}

		error_log(sprintf('[%s] can:%s error while calling Gate / Policy: %s in %s:%d', static::class, $ability, $e->getMessage(), $e->getFile(), $e->getLine()));

		return [false, null, null];
	}

	/**
	 * Gợi ý cách sửa cho lỗi Gate / Policy hay gặp, hoặc null.
	 */
	protected function authorizationErrorHint(\Throwable $e, string $ability, array $arguments): ?string {
		$classArgument = null;
		foreach ($arguments as $argument) {
			if (is_string($argument) && class_exists($argument)) {
				$classArgument = $argument;
				break;
			}
		}

		// ->can('view', Model::class): Gate bỏ tên class → Policy::view($user) thiếu đối số model.
		if ($e instanceof \ArgumentCountError && $classArgument !== null) {
			return sprintf(
				"can:%s was passed CLASS NAME [%s]: Gate drops the class name and calls Policy::%s(\$user) without a model. "
				. "Ability does not need a model → use viewAny / create, or declare ?Model \$model = null in the Policy. "
				. "Ability needs a specific model → pass the route parameter name: ->can('%s', 'user') and type-hint the action with Model (UsersModel \$user)",
				$ability, $classArgument, $ability, $ability
			);
		}

		// Tham số đầu (user) của Policy không nhận kiểu user hiện tại (vd: WPUsersModel từ fallback WordPress).
		if ($e instanceof \TypeError && str_contains($e->getMessage(), 'Argument #1')) {
			return sprintf(
				"can:%s: user type does not match the Policy's first parameter. In wp-admin / front-end, the user may be the WordPress "
				. "fallback model (e.g. WPUsersModel) → declare a union type, e.g. UsersModel|WPUsersModel \$user",
				$ability
			);
		}

		return null;
	}

	/**
	 * Mô tả ngắn 1 đối số của Gate để chẩn đoán: Model#id, 'chuỗi' (string), null...
	 */
	protected function describeAuthorizationArgument($argument): string {
		if ($argument === null) {
			return 'null';
		}

		if (is_object($argument)) {
			$key = method_exists($argument, 'getKey') ? $argument->getKey() : null;
			return get_class($argument) . ($key !== null ? '#' . $key : '');
		}

		if (is_string($argument)) {
			return class_exists($argument) ? $argument . ' (class)' : "'" . $argument . "' (string)";
		}

		return var_export($argument, true) . ' (' . get_debug_type($argument) . ')';
	}

	/*
	 * =====================================================================
	 * BLOCKED MIDDLEWARE RESPONSE
	 * =====================================================================
	 */

	/**
	 * Response mà middleware đã dùng để chặn route ở lần isPassedMiddleware() gần nhất
	 * (vd: redirect('/login'), back()->withErrors(...), response 403).
	 * null nếu route PASS hoặc middleware chỉ trả false / \WP_Error.
	 */
	protected function getBlockedMiddlewareResponse($request = null) {
		$request  = $request ?? $this->resolveCurrentRequest();
		$response = $this->requestStash($request, $this->blockedMiddlewareResponseKey());

		return is_object($response) ? $response : null;
	}

	/**
	 * Lý do middleware chặn, dạng exception (xem $runningInternalRestRequest).
	 */
	protected function blockedMiddlewareException($request): \Throwable {
		$response = $this->getBlockedMiddlewareResponse($request);

		if ($response instanceof \Throwable) {
			return $response;
		}

		return $response === null
			? $this->makeDenialException(403, $this->lastAuthorizationMessage($request) ?? 'This action is unauthorized.')
			: $this->responseException($response);
	}

	/**
	 * Response dùng để chặn (redirect, response()->json([...], 401)...) → exception cùng mã lỗi.
	 */
	protected function responseException($response): \Throwable {
		$status = (int)$this->getResponseStatusCode($response);
		$status = $status >= 400 ? $status : rest_authorization_required_code(); // Redirect không phải mã lỗi.

		return $this->makeDenialException($status, get_status_header_desc($status));
	}

	/**
	 * Khách chưa đăng nhập bị chặn ở wp-admin → chuyển tới trang đăng nhập như WordPress.
	 *
	 * Route chạy ở 'init', trước auth_redirect() của wp-admin/admin.php, nên wp_die(403) tại đây
	 * sẽ khiến WordPress không bao giờ kịp chuyển hướng. Người đã đăng nhập thiếu quyền vẫn nhận 403.
	 */
	protected function redirectGuestToLogin(): void {
		if (is_admin() && !wp_doing_ajax() && !$this->funcs->_wantsJson() && !is_user_logged_in()) {
			auth_redirect();
		}
	}

	/**
	 * Gửi response đã chặn route ra client. Trả về true nếu đã gửi.
	 *
	 * Nơi gọi nên exit ngay sau khi hàm trả true:
	 *
	 *     if (!$this->isPassedMiddleware($middlewares, $request, $args)) {
	 *         if ($this->sendBlockedMiddlewareResponse($request)) exit;
	 *         wp_die(...403...);
	 *     }
	 *
	 * Trả false (không gửi gì) khi:
	 * - không có response, hoặc header đã gửi;
	 * - response là redirect về CHÍNH URL đang truy cập (sẽ thành vòng lặp redirect vô hạn,
	 *   vd: back() khi không có trang trước, redirect()->refresh());
	 * - filter "{app}_send_blocked_middleware_response" trả false (tắt hẳn tính năng):
	 *       add_filter('{app}_send_blocked_middleware_response', '__return_false');
	 *
	 * Action "{app}_before_send_middleware_response" chạy ngay trước khi gửi:
	 * nếu session được lưu ở cuối request bằng cơ chế riêng, có thể lưu tại đây
	 * để flash data của withErrors() / with() không bị mất. Sau khi gửi, header
	 * (kể cả Set-Cookie) không thể thêm được nữa.
	 */
	protected function sendBlockedMiddlewareResponse($request = null): bool {
		$request  = $request ?? $this->resolveCurrentRequest();
		$response = $this->getBlockedMiddlewareResponse($request);

		if ($response === null || headers_sent()) {
			return false;
		}

		if ($this->isRedirectToCurrentUrl($response, $request)) {
			return false;
		}

		// Middleware của controller chặn sau khi header của middleware ở route đã được gửi.
		$this->dropMiddlewareCacheHeaders();

		if (
			function_exists('apply_filters')
			&& !apply_filters($this->hookPrefix() . '_send_blocked_middleware_response', true, $response, $request)
		) {
			return false;
		}

		if (function_exists('do_action')) {
			do_action($this->hookPrefix() . '_before_send_middleware_response', $response, $request);
		}

		// Middleware ném exception (abort(404), ValidationException...) hoặc Policy từ chối kèm mã HTTP / lý do.
		if ($response instanceof \Throwable) {
			$this->renderBlockingException($response);
		}

		return $this->sendHttpResponse($response);
	}

	/**
	 * Gửi mã trạng thái, header và nội dung của một Response. false = đối tượng này không phải Response.
	 */
	protected function sendHttpResponse($response): bool {
		// Response có send(): Symfony / Illuminate / Lite Response, RedirectResponse...
		// Symfony send(bool $flush = true) gọi fastcgi_finish_request(): cắt kết nối ngay,
		// mọi header / cookie gửi sau đó (vd: lưu session lúc shutdown) bị mất.
		// → truyền $flush = false khi có tham số này, để request kết thúc bình thường bằng exit.
		if (method_exists($response, 'send')) {
			// Như Laravel: bổ sung Content-Type còn thiếu. Nếu không, HTML gửi từ route REST mang Content-Type JSON mà WordPress đã đặt.
			if (method_exists($response, 'prepare')) {
				$response->prepare($this->resolveCurrentRequest());
			}

			$response->send(...$this->responseSendArgs($response));
			return true;
		}

		// \WP_HTTP_Response / \WP_REST_Response.
		$status = $this->getResponseStatusCode($response);
		if ($status === null) {
			return false;
		}

		function_exists('status_header') ? status_header($status) : http_response_code($status);

		if (method_exists($response, 'get_headers')) {
			$this->sendHeaders((array)$response->get_headers());
		}

		if (method_exists($response, 'get_data')) {
			$data = $response->get_data();
			if (is_scalar($data)) {
				echo $data;
			}
			elseif ($data !== null) {
				$this->sendHeaders(['Content-Type' => 'application/json; charset=utf-8']);
				echo function_exists('wp_json_encode') ? wp_json_encode($data) : json_encode($data);
			}
		}

		return true;
	}

	/**
	 * Ghi nhớ response chặn route. Chỉ giữ response ĐẦU TIÊN
	 * (AND dừng ở FAIL đầu tiên nên đó chính là lý do bị chặn).
	 */
	protected function rememberBlockedMiddlewareResponse($request, $res): void {
		if (!is_object($res) || $this->getResponseStatusCode($res) === null) {
			return;
		}

		if ($this->getBlockedMiddlewareResponse($request) !== null) {
			return;
		}

		$this->requestStash($request, $this->blockedMiddlewareResponseKey(), $res);
	}

	protected function forgetBlockedMiddlewareResponse($request): void {
		$this->requestStash($request, $this->blockedMiddlewareResponseKey(), null);
	}

	protected function blockedMiddlewareResponseKey(): string {
		return '_' . $this->hookPrefix() . '_blocked_middleware_response';
	}

	/**
	 * Response có phải redirect (3xx) về chính URL đang truy cập hay không.
	 * So sánh path + query (query không phân biệt thứ tự), bỏ qua scheme / host / dấu "/" cuối.
	 */
	protected function isRedirectToCurrentUrl($response, $request): bool {
		$status = $this->getResponseStatusCode($response);

		if ($status === null || $status < 300 || $status >= 400) {
			return false;
		}

		$target = null;

		if (method_exists($response, 'getTargetUrl')) {
			$target = $response->getTargetUrl();
		}
		elseif (isset($response->headers) && is_object($response->headers) && method_exists($response->headers, 'get')) {
			$target = $response->headers->get('Location');
		}
		elseif (method_exists($response, 'get_headers')) {
			$headers = array_change_key_case((array)$response->get_headers(), CASE_LOWER);
			$target  = $headers['location'] ?? null;
		}

		if (!is_string($target) || $target === '') {
			return false;
		}

		$current = (is_object($request) && method_exists($request, 'getRequestUri'))
			? (string)$request->getRequestUri()
			: (string)($_SERVER['REQUEST_URI'] ?? '');

		return $this->urlCompareKey($target) === $this->urlCompareKey($current);
	}

	/**
	 * Khoá so sánh URL: path (bỏ "/" cuối) + query đã sắp xếp.
	 */
	protected function urlCompareKey(string $url): string {
		$parts = parse_url($url);

		if ($parts === false) {
			return $url;
		}

		$path = rtrim($parts['path'] ?? '', '/');
		parse_str($parts['query'] ?? '', $query);
		ksort($query);

		return ($path === '' ? '/' : $path) . '?' . http_build_query($query);
	}

	/**
	 * Đối số cho $response->send(): [false] nếu send() có tham số $flush (Symfony 6.4+),
	 * ngược lại [] (Symfony cũ / Lite Response).
	 */
	protected function responseSendArgs($response): array {
		try {
			$parameters = (new \ReflectionMethod($response, 'send'))->getParameters();
		}
		catch (\Throwable $e) {
			return [];
		}

		return (isset($parameters[0]) && $parameters[0]->getName() === 'flush') ? [false] : [];
	}

	/*
	 * =====================================================================
	 * HTTP / REQUEST HELPERS
	 * =====================================================================
	 */

	/**
	 * Lấy HTTP status code từ response bất kỳ (duck-typing).
	 * Hỗ trợ Symfony / Illuminate / Lite Response, \WP_HTTP_Response, \WP_REST_Response.
	 */
	protected function getResponseStatusCode($res): ?int {
		if (!is_object($res)) {
			return null;
		}
		if ($res instanceof \Throwable) {
			return $this->blockingExceptionStatus($res);
		}
		if (method_exists($res, 'getStatusCode')) {
			return (int)$res->getStatusCode();
		}
		if (method_exists($res, 'get_status')) {
			return (int)$res->get_status();
		}
		if (method_exists($res, 'status')) {
			return (int)$res->status();
		}
		return null;
	}

	/**
	 * Gửi header nếu chưa gửi output.
	 */
	protected function sendHeaders(array $headers): void {
		if (empty($headers) || headers_sent()) {
			return;
		}

		foreach ($headers as $name => $value) {
			header($name . ': ' . (is_array($value) ? implode(', ', $value) : $value));
		}
	}

	/**
	 * Không lộ message exception nội bộ ra ngoài khi không bật WP_DEBUG.
	 */
	protected function safeErrorMessage(\Throwable $e): string {
		return (defined('WP_DEBUG') && WP_DEBUG) ? $e->getMessage() : 'Internal Server Error.';
	}

	/**
	 * Container / application của plugin hiện tại.
	 *
	 * Kiểm tra is_object trước: method_exists(null, ...) ném TypeError ở PHP 8.
	 */
	protected function currentApp() {
		return (is_object($this->funcs) && method_exists($this->funcs, '_getApplication'))
			? $this->funcs->_getApplication()
			: null;
	}

	/**
	 * Lấy request hiện tại: $this->request → container → Request::capture().
	 *
	 * Luôn ưu tiên $this->request: đây là request đã gắn session của plugin,
	 * nơi chứa flash data (errors, old input) của redirect()->withErrors().
	 */
	protected function resolveCurrentRequest() {
		if (!empty($this->request)) {
			return $this->request;
		}

		$app = $this->currentApp();

		if ($app && method_exists($app, 'bound') && method_exists($app, 'make') && $app->bound('request')) {
			return $app->make('request');
		}

		if (class_exists(Request::class) && method_exists(Request::class, 'capture')) {
			return Request::capture();
		}

		return null;
	}

	/**
	 * Đọc 1 "bag" của request (query / request / attributes) dưới dạng mảng.\
	 * Request không có bag → fallback superglobal đã wp_unslash() (WP luôn addslashes $_GET/$_POST).
	 */
	protected function requestBag($request, string $bag): array {
		if (
			$request
			&& isset($request->{$bag})
			&& is_object($request->{$bag})
			&& method_exists($request->{$bag}, 'all')
		) {
			return (array)$request->{$bag}->all();
		}

		switch ($bag) {
			case 'query':
				return wp_unslash($_GET);
			case 'request':
				return wp_unslash($_POST);
			default:
				return [];
		}
	}

	/**
	 * Lưu / đọc 1 giá trị trong vòng đời 1 request.
	 *
	 * - requestStash($request, $key)          → đọc (null nếu chưa có).
	 * - requestStash($request, $key, $value)  → ghi; $value = null là xoá.
	 *
	 * Dùng WeakMap theo request object: mỗi request có ngăn nhớ riêng, tự xoá khi
	 * request bị giải phóng (spl_object_id có thể bị tái sử dụng cho request mới →
	 * dùng nhầm dữ liệu của request cũ). Request không phải object → bộ nhớ tĩnh.
	 *
	 * KHÔNG ghi vào $request->attributes: response bị chặn giữ tham chiếu ngược tới
	 * request / session → attributes phình to, Debugbar / log dump request sẽ hết bộ nhớ;
	 * đồng thời attributes còn được dùng để bind param (requestBag('attributes')).
	 */
	protected function requestStash($request, string $key, ...$value) {
		static $store = null, $global = [];
		$store ??= new \WeakMap();

		$write = count($value) > 0;
		$value = $value[0] ?? null;

		if (!is_object($request)) {
			if (!$write) {
				return $global[$key] ?? null;
			}
			if ($value === null) {
				unset($global[$key]);
			}
			else {
				$global[$key] = $value;
			}
			return $value;
		}

		$memo = $store[$request] ?? [];

		if (!$write) {
			return $memo[$key] ?? null;
		}

		if ($value === null) {
			unset($memo[$key]);
		}
		else {
			$memo[$key] = $value;
		}
		$store[$request] = $memo;

		return $value;
	}

	/**
	 * Prefix "{app}" của plugin hiện tại = Funcs::_getAppShortName().
	 *
	 * Dùng cho tên action / filter VÀ key lưu dữ liệu theo request (requestStash()).
	 * Mỗi plugin tạo bằng composer create-project từ WPSP / WPSPLITE có app short name
	 * riêng → hook và key không đụng nhau giữa các plugin.
	 *
	 * Vì sao key cũng cần prefix: requestStash() dùng static WeakMap trong trait. Class
	 * dùng trait (BaseInstances) chỉ nạp 1 lần cho cả process dù nhiều plugin cùng require
	 * core → các plugin dùng CHUNG biến static đó. Thiếu prefix, plugin này sẽ đọc nhầm
	 * kết quả throttle / response bị chặn của plugin kia trên cùng request.
	 *
	 * Không có funcs (hiếm) → defaultHookPrefix() của từng bản.
	 */
	protected function hookPrefix(): string {
		return (is_object($this->funcs) && method_exists($this->funcs, '_getAppShortName'))
			? $this->funcs->_getAppShortName()
			: $this->defaultHookPrefix();
	}

	/*
	 * =====================================================================
	 * CALLBACK PREPARATION
	 * =====================================================================
	 */

	/**
	 * Chuẩn bị callback cho route trước khi thực thi.
	 *
	 * Hỗ trợ các dạng callback:
	 *
	 * - Closure
	 * - [ClassName::class, 'method']
	 *
	 * Nếu callback là Closure, hàm sẽ trả về nguyên bản.
	 * Nếu callback là mảng chứa tên class và method, một instance của class
	 * sẽ được khởi tạo bằng các tham số truyền vào thông qua `$constructParams`,
	 * sau đó trả về dưới dạng callable `[object, method]`.
	 *
	 * Ví dụ:
	 *
	 * prepareRouteCallback(function () {});
	 *
	 * prepareRouteCallback([
	 *     UserController::class,
	 *     'index'
	 * ]);
	 *
	 * Nếu callback không thuộc các định dạng được hỗ trợ,
	 * RuntimeException sẽ được ném ra.
	 *
	 * @param mixed $callback        Callback cần chuẩn hóa.
	 * @param array $constructParams Các tham số truyền vào constructor của class.
	 *
	 * @return callable Callback đã được chuẩn hóa và sẵn sàng để thực thi.
	 *
	 * @throws \RuntimeException Khi callback không hợp lệ.
	 */
	protected function prepareRouteCallback($callback, $constructParams = []) {
		if ($callback instanceof \Closure) {
			return $callback;
		}

		if (is_array($callback)) {
			$class = new $callback[0](...($constructParams ?? []));
			return [$class, $callback[1] ?? null];
		}

		throw new \RuntimeException("Invalid callback");
	}

	/**
	 * Chuẩn bị callback cho các function đặc biệt, ví dụ: add_menu_page(), add_action()...\
	 * Sử dụng hàm này khi cần gọi "Callback Dependencies Injection" trong các class callback của Route.\
	 * Ví dụ:
	 * - Route::get('/my-page', [MyClass::class, 'myMethod']);
	 *
	 * Lúc này myMethod được gọi với DI tự động.\
	 * Nhưng trong myMethod chúng ta lại muốn gọi tiếp method khác, ví dụ: $this->secondMethod()
	 * Nếu không sử dụng hàm này, thì secondMethod() sẽ không được "Dependencies Injection".
	 *
	 * Closure trả về nhận các đối số WordPress truyền vào (hook args) và map chúng
	 * vào signature của method. Params được build LÚC CLOSURE CHẠY (lazy) để lấy
	 * đúng request / route tại thời điểm WordPress thực sự gọi callback.
	 *
	 * $class có thể là instance hoặc tên class (tự khởi tạo qua container).
	 */
	protected function prepareCallbackFunction($method, $path, $fullPath, $class = null, $args = [], $requestPath = null): \Closure {
		return function(...$wpParams) use ($method, $path, $fullPath, $class, $args, $requestPath) {
			$requestPath = $requestPath ?? $this->request->getRequestUri();

			// Nếu truyền tên class thay vì instance, tự khởi tạo class với DI.
			$targetInstance = $class;
			if (is_string($class) && class_exists($class)) {
				$targetInstance = $this->containerMake($class);
			}

			// build callback [instance, method]
			$callback = [$targetInstance ?? $this, $method];

			if (!isset($args['route'])) {
				$args['route'] = $this->extraParams['route'] ?? null;
			}

			// build params
			$callParams = $this->buildParametersForCallable($callback, $path, $fullPath, $requestPath, $args, $wpParams);

			// call
			return $this->resolveAndCall($callback, $callParams);
		};
	}

	/*
	 * =====================================================================
	 * PARAM BINDING
	 * =====================================================================
	 */

	/**
	 * Build params for callable (route callback).\
	 * Hàm này xử lý rất nhiều trường hợp params của method, bao gồm:
	 * - Detect callback type
	 * - Reflection callback signature (có cache)
	 * - WordPress hook args (add_action / add_filter) theo signature
	 * - Regex route matching / Ajax route compatibility
	 * - Fallback param build khi route không match, hoặc route không có URL riêng (shortcode, block, widget, meta box, cột...)
	 * - Regex capture parsing (named + positional)
	 * - Request source aggregation (attributes, POST, GET), chỉ với route HTTP
	 * - Primitive param binding
	 * - Class param binding (Request, __wpspConstruct, enum, model binding nếu có)
	 * - Metadata injection
	 * - Request → route parameter bridging
	 *
	 * Thứ tự ưu tiên giá trị cho param PRIMITIVE (khi route match):
	 *   0) WP hook args → 1) $args truyền sẵn (đối số của shortcode, block, meta box...) → 2) named capture (?P<name>)
	 *   → 3) request attributes → 4) POST → 5) query string → 6) positional capture → 7) default value → null
	 *
	 * Request attributes, POST, query chỉ dùng cho route HTTP (RouteData::isHttp()): đối số của shortcode, block, meta box,
	 * cột, action, filter... do WordPress quyết định, nếu không thì "?content=..." trên URL thay được nội dung của shortcode.
	 *
	 * Param kiểu class: xem resolveClassParam() (khác nhau giữa CORE / LITE).
	 * Param kiểu class không được resolve tại đây → KHÔNG đưa vào $callParams,
	 * container / manual DI tự inject khi gọi. Param có attribute của Laravel (#[CurrentUser], #[Config]...) cũng vậy,
	 * xem contextualAttribute().
	 *
	 * Khác biệt có chủ đích giữa 2 nhánh:
	 * - Route KHÔNG match: params < meta < $args (args ghi đè).
	 * - Route match      : meta ghi đè; $args chỉ điền vào key chưa có (isset).
	 */
	protected function getCallParams($path, $fullPath, $requestPath, $callbackOrClass, $method = null, $args = [], $wpParams = []) {
		if ($callbackOrClass instanceof \Closure) {
			$method = null;
		}

		$args       = (array)$args;
		$parameters = $this->reflectCallable($callbackOrClass, $method)->getParameters();
		$hookArgs   = $this->mapHookArgs($parameters, (array)$wpParams);
		$route      = $args['route'] ?? null;
		$isHook     = $this->isHookRoute($route);

		// Tên của shortcode, block, widget, hook... không phải đường dẫn: [contact] đặt ở trang /contact/ không phải là route đang được truy cập.
		$hasUrl = !$route instanceof RouteData || $route->isHttp();

		// Xét class của route chứ không xét tên class: class của trang cũng gọi hàm này và có thể tên là OrderFilters.
		$isHookRunner = $this instanceof Actions\Actions || $this instanceof Filters\Filters;

		// Path đã là regex pattern (có thể chứa (?P<name>...)) → KHÔNG escape.
		$forceRegex = $args['route']->args['force_regex'] ?? false;
		$regexPath  = $this->funcs->_regexPath($fullPath, $forceRegex);
		$matches    = [];
		$passed     = false;

		// Route "Ajaxs" với method POST → so khớp action.
		if ($this instanceof Ajaxs\Ajaxs && $this->request->getMethod() === 'POST') {
			$passed = ($this->request->all()['action'] ?? null) === $fullPath;
		}

		// "Actions" / "Filters" không có request path (add_action / add_filter) → luôn coi như đang ở đúng path.
		if ($isHookRunner) {
			$requestPath = $fullPath;
		}

		if (($args['wpRestRequest'] ?? null) instanceof \WP_REST_Request) {
			$matches = $this->restRouteMatches($args['wpRestRequest'], $args['route'] ?? null, $regexPath);
			$passed  = true;
		}
		// Chỉ thực sự bind dữ liệu khi đang truy cập đúng "path" / "fullPath",
		// tránh thực thi code không cần thiết khi đang ở URL khác.
		elseif (
			!empty($regexPath)
			&& (
				$isHookRunner
				|| ($hasUrl && ($this->matchedRouteUri($route, $fullPath, $regexPath, $requestPath, $matches) !== null || $fullPath == $requestPath))
			)
		) {
			$passed = true;
		}

		$meta = [
			'path'            => $path,
			'path_regex'      => $this->funcs->_regexPath($path),
			'full_path'       => $fullPath,
			'full_path_regex' => $this->funcs->_regexPath($fullPath),
			'request_path'    => $requestPath,
		];

		$contextual = []; // Tên các param do attribute của Laravel quyết định giá trị.

		/*
		 * ----- Route KHÔNG khớp: primitive = giá trị mặc định hoặc null, class để container inject -----
		 */
		if (!$passed) {
			$callParams = [];

			foreach ($parameters as $param) {
				$name = $param->getName();

				// Hook args vẫn được dùng dù route không khớp.
				if (array_key_exists($name, $hookArgs)) {
					$callParams[$name] = $hookArgs[$name];
					continue;
				}

				if ($this->contextualAttribute($param)) {
					$contextual[$name] = true;
					continue;
				}

				// Đối số WordPress truyền cho cột, shortcode, meta box... là chuỗi hoặc số: đổi thành case của enum hoặc model.
				if (is_scalar($args[$name] ?? null)) {
					[$isBound, $value] = $this->resolveBoundParam($param, ['args' => $args]);
					if ($isBound) {
						$args[$name] = $value;
						continue;
					}
				}

				if ($enum = $this->backedEnumOf($param)) {
					$callParams[$name] = $this->resolveEnumParam($param, $enum, null);
					continue;
				}

				if ($className = $this->getClassFromType($param->getType())) {
					// $sources = null: route không khớp → không model binding.
					[$resolved, $value] = $this->resolveClassParam($param, $className, $method, null);
					if ($resolved) {
						$callParams[$name] = $value;
					}
					continue;
				}

				// ...$params: không có gì để nhận.
				if ($param->isVariadic()) {
					continue;
				}

				// Primitive → giá trị mặc định, không có thì NULL.
				$callParams[$name] = $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null;
			}

			// Thứ tự ghi đè: params < meta < args. Phần dư hook args (variadic) nối vào cuối.
			return array_diff_key(array_merge($callParams, $meta, $args, $this->variadicHookArgs($hookArgs)), $contextual);
		}

		/*
		 * ----- Route khớp: bind đầy đủ -----
		 */
		// QUAN TRỌNG: request đã gắn session, không capture request mới.
		$baseRequest = $this->resolveCurrentRequest();

		$positional = $this->positionalCaptures($matches, $parameters); // Capture không có tên (1..n).

		// "route" không phải đối số của action: route có thể khai báo {route}.
		$sources = ['args' => array_diff_key($args, ['route' => true])] + $this->requestSources($matches, $baseRequest, $args['wpRestRequest'] ?? null);
		$named   = $sources['named'];

		if (($args['route'] ?? null) instanceof RouteData && !$args['route']->isHttp()) {
			unset($sources['attributes'], $sources['post'], $sources['query']);
		}

		$callParams = [];
		$posIndex   = 0;

		foreach ($parameters as $param) {
			$name = $param->getName();

			// 0) Hook args của WordPress luôn ưu tiên cao nhất.
			if (array_key_exists($name, $hookArgs)) {
				$callParams[$name] = $hookArgs[$name];
				continue;
			}

			// #[CurrentUser], #[Config]...: container lấy giá trị, không đọc từ request.
			// {user} trong đường dẫn vẫn được đổi thành model / enum như Laravel, cho #[RouteParameter] và $request->route('user').
			if ($attribute = $this->contextualAttribute($param)) {
				$contextual[$name] = $attribute;

				if (array_key_exists($name, $named)) {
					[$isBound, $value] = $this->resolveBoundParam($param, ['named' => $named]);
					if ($isBound) {
						$callParams[$name] = $value;
					}
				}
				continue;
			}

			// Param kiểu enum: đọc như primitive rồi đổi thành case tương ứng.
			if ($enum = $this->backedEnumOf($param)) {
				[$found, $value] = $this->routeInput($sources, $name);

				if (!$found && isset($positional[$posIndex])) {
					$value = $positional[$posIndex++];
				}

				$callParams[$name] = $this->resolveEnumParam($param, $enum, $value);
				continue;
			}

			// Param kiểu class: Request / __wpspConstruct / model binding, còn lại để container DI.
			if ($className = $this->getClassFromType($param->getType())) {
				[$resolved, $value] = $this->resolveClassParam($param, $className, $method, $sources, $isHook);
				if ($resolved) {
					$callParams[$name] = $value;
				}
				continue;
			}

			// 1-5) $args → named capture → request attributes → POST → query
			[$found, $value] = $this->routeInput($sources, $name);

			if (!$found) {
				// 6) Positional capture fallback
				if (isset($positional[$posIndex])) {
					$value = $positional[$posIndex++];
				}
				// 7) Default value from signature
				elseif ($param->isDefaultValueAvailable()) {
					$value = $param->getDefaultValue();
				}
				// ...$params không còn capture nào để nhận.
				elseif ($param->isVariadic()) {
					continue;
				}
				// else null
			}

			$callParams[$name] = $value;
		}

		// Meta luôn ghi đè.
		$callParams = array_merge($callParams, $meta);

		// Args chỉ bổ sung, không ghi đè giá trị đã có.
		foreach ($args as $argKey => $argValue) {
			if (!isset($callParams[$argKey])) {
				$callParams[$argKey] = $argValue;
			}
		}

		// Expose toàn bộ named captures (dù method không khai báo param cụ thể)
		// — giúp lấy được $routeParams['endpoint'] trong middleware hoặc log.
		foreach ($named as $k => $v) {
			if (!array_key_exists($k, $callParams)) {
				$callParams[$k] = $v;
			}
		}

		// Set parameters cho route.
		if (isset($args['route']) && $args['route'] instanceof RouteData) {
			$args['route']->parameters = $this->routeParametersFrom($callParams);
		}

		// Có mặt trong $callParams thì container dùng luôn giá trị đó, bỏ qua attribute.
		$routeParameters = array_intersect_key($callParams, $named);
		$callParams      = array_diff_key($callParams, $contextual);

		// #[RouteParameter('id')]: container đọc từ URL đang mở, còn rest_do_request() gọi route này từ một URL khác.
		foreach ($contextual as $name => $attribute) {
			if ($attribute->getName() === 'Illuminate\\Container\\Attributes\\RouteParameter') {
				$key = $attribute->newInstance()->parameter ?? $name;

				if (array_key_exists($key, $routeParameters)) {
					$callParams[$name] = $routeParameters[$key];
				}
			}
		}

		// Phần dư của hook args cho tham số variadic (key số → nối vào cuối).
		foreach ($this->variadicHookArgs($hookArgs) as $value) {
			$callParams[] = $value;
		}

		return $callParams;
	}

	/**
	 * Tham số lưu vào RouteData::$parameters (đọc lại bằng $request->route('id'),
	 * Debugbar, log...).
	 *
	 * Bỏ 'route' và object Request: Request giữ session, route resolver, container...
	 * Dump nó (print_r / var_export trong Debugbar collector) sẽ duyệt cả đồ thị object
	 * của plugin → chuỗi hàng GB → "Allowed memory size exhausted", trang load mãi.
	 */
	protected function routeParametersFrom(array $callParams): array {
		unset($callParams['route']);

		return array_filter($callParams, fn($value) => !($value instanceof Request));
	}

	/**
	 * Attribute của Laravel quyết định giá trị của param: #[CurrentUser], #[Config('app.name')], #[RouteParameter('id')]... (null = không có).
	 *
	 * Không được đọc giá trị của các param này từ request: nếu không, "?user=1" biến #[CurrentUser] $user thành tài khoản khác.
	 */
	protected function contextualAttribute(\ReflectionParameter $param): ?\ReflectionAttribute {
		$contract = 'Illuminate\\Contracts\\Container\\ContextualAttribute';

		return interface_exists($contract) ? ($param->getAttributes($contract, \ReflectionAttribute::IS_INSTANCEOF)[0] ?? null) : null;
	}

	/**
	 * Param nhận dữ liệu của request rồi đổi thành enum hoặc model.
	 *
	 * Không tìm thấy: $abort = true → gửi trang lỗi rồi dừng; false → ném exception cùng mã lỗi để nơi gọi chỉ chặn route này.
	 *
	 * @return array{0: bool, 1: mixed} [là enum / model?, giá trị].
	 */
	protected function resolveBoundParam(\ReflectionParameter $param, array $sources, bool $abort = true): array {
		if ($enum = $this->backedEnumOf($param)) {
			return [true, $this->resolveEnumParam($param, $enum, $this->routeInput($sources, $param->getName())[1], $abort)];
		}

		$className = $this->getClassFromType($param->getType());

		return $className ? $this->resolveModelParam($param, $className, $sources, $abort) : [false, null];
	}

	/**
	 * Tên enum của param nếu đó là enum có giá trị (enum Status: string), ngược lại null.
	 */
	protected function backedEnumOf(\ReflectionParameter $param): ?string {
		$className = $param->isVariadic() ? null : $this->getClassFromType($param->getType());

		return $className && is_a($className, \BackedEnum::class, true) ? $className : null;
	}

	/**
	 * Đổi dữ liệu của request thành case của enum, như Laravel.
	 *
	 * - Không có dữ liệu hoặc để trống ("?status="): giá trị mặc định của param, không có thì null.
	 * - Không khớp case nào: 404 ($abort: xem resolveBoundParam()).
	 */
	protected function resolveEnumParam(\ReflectionParameter $param, string $enum, $value, bool $abort = true) {
		if ($value instanceof $enum) {
			return $value;
		}

		if ($value === null || ($value === '' && $param->allowsNull()) || ($value === '' && $param->isDefaultValueAvailable())) {
			return $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null;
		}

		$case = null;

		if (is_scalar($value)) {
			// Enum số chỉ nhận số nguyên: tryFrom('abc') ném TypeError.
			$isInt = (string)(new \ReflectionEnum($enum))->getBackingType() === 'int';
			$value = $isInt ? filter_var($value, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE) : (string)$value;
			$case  = $value === null ? null : $enum::tryFrom($value);
		}

		if ($case === null) {
			$this->failDataNotFound($abort);
		}

		return $case;
	}

	/**
	 * Không có dữ liệu cho param của route ($abort: xem resolveBoundParam()).
	 */
	protected function failDataNotFound(bool $abort = true): void {
		$message = $this->funcs->_trans('Data not found.', [], true);

		if (!$abort) {
			throw $this->makeDenialException(404, $message);
		}

		$this->abortWithStatus($message, 404, '404 - Not Found');
	}

	/**
	 * Resolve 1 param kiểu class trong getCallParams().
	 *
	 * Thứ tự:
	 * 1) Đối số truyền sẵn đã đúng kiểu ($sources['args']) → dùng luôn. \WP_REST_Request nhận request REST đang xử lý,
	 *    dù tham số tên gì ($request, $wpRestRequest...); nếu để container tự tạo thì action nhận một request rỗng.
	 * 2) Request → request hiện tại (xem resolveRequestForType()).
	 * 3) Eloquent Model → model binding, chỉ khi route khớp ($sources !== null)
	 *    và chỉ ở bản có ORM (xem resolveModelParam()).
	 *    Action / filter ($isHook) không có dữ liệu của request để tìm model → giá trị mặc định hoặc null, xem invokeHook().
	 * 4) "__wpspConstruct" → tự khởi tạo class (xem injectConstructProperty()).
	 *
	 * Trong "__wpspConstruct", giá trị resolve được ở bước 1 / 2 / 3 cũng được gán
	 * thành property cùng tên, giống bước 4.
	 *
	 * @param array|null $sources Xem requestSources(), kèm 'args', khi route khớp; null khi không khớp.
	 *
	 * @return array{0: bool, 1: mixed} [đã resolve?, giá trị]. Chưa resolve → container / manual DI tự inject.
	 */
	protected function resolveClassParam(\ReflectionParameter $param, string $className, $method, ?array $sources, bool $isHook = false): array {
		$name        = $param->getName();
		$isConstruct = $method === '__wpspConstruct';

		// 1) Đối số truyền sẵn
		$given = $sources['args'][$name] ?? null;
		if (!$given instanceof $className && is_a($className, \WP_REST_Request::class, true)) {
			$given = $sources['args']['wpRestRequest'] ?? null;
		}
		if ($given instanceof $className) {
			if ($isConstruct) {
				$this->assignConstructProperty($name, $given, $className);
			}
			return [true, $given];
		}

		// 2) Request
		$request = $this->resolveRequestForType($className);
		if ($request !== null) {
			// Route khớp → FormRequest kiểm tra quyền và dữ liệu trước khi action chạy.
			if ($sources !== null) {
				$this->validateFormRequest($request);
			}

			if ($isConstruct) {
				$this->assignConstructProperty($name, $request, $className);
			}
			return [true, $request];
		}

		// 3) Model binding
		if ($sources !== null) {
			[$isModel, $model] = $isHook
				? [$this->isBindableModel($className), $param->isDefaultValueAvailable() ? $param->getDefaultValue() : null]
				: $this->resolveModelParam($param, $className, $sources);
			if ($isModel) {
				if ($isConstruct && is_object($model)) {
					$this->assignConstructProperty($name, $model, $className);
				}
				return [true, $model];
			}
		}

		// 4) __wpspConstruct
		if ($isConstruct && class_exists($className)) {
			$instance = $this->injectConstructProperty($name, $className);
			if ($instance !== null) {
				return [true, $instance];
			}
		}

		return [false, null];
	}

	/**
	 * Khởi tạo service cho tham số của __wpspConstruct và gán thành property.
	 *
	 * - Khởi tạo lỗi  → log, trả null để container / manual DI làm fallback.
	 * - Gán lỗi       → lỗi khai báo của dev: WP_DEBUG thì ném lại, ngược lại log.
	 *
	 * @return object|null Instance đã tạo, hoặc null nếu khởi tạo thất bại.
	 */
	protected function injectConstructProperty(string $name, string $className) {
		if ($name === '' || !class_exists($className)) {
			return null;
		}

		try {
			$instance = new $className($this->mainPath, $this->rootNamespace, $this->prefixEnv, $this->extraParams);
		}
		catch (\Throwable $e) {
			$this->handleInjectionError($e, $className, $name, false);
			return null;
		}

		$this->assignConstructProperty($name, $instance, $className);

		return $instance;
	}

	/**
	 * Gán giá trị thành property trong __wpspConstruct.
	 * Gán lỗi = lỗi khai báo của dev → WP_DEBUG thì ném lại, ngược lại log.
	 */
	protected function assignConstructProperty(string $name, $value, string $className): void {
		try {
			$this->assignInjectedProperty($name, $value);
		}
		catch (\Throwable $e) {
			$this->handleInjectionError($e, $className, $name, true);
		}
	}

	/**
	 * Gán property được inject, hỗ trợ private / protected / readonly
	 * khai báo ở bất kỳ class nào trong hierarchy.
	 *
	 * Cách làm: tìm class khai báo property (đi ngược lên parent), rồi bind
	 * closure vào scope của class đó để có quyền ghi private/readonly.
	 * Property static → bỏ qua. Không khai báo → dynamic property.
	 */
	protected function assignInjectedProperty(string $name, $value): void {
		$declaringClass = null;
		$ref            = new \ReflectionClass($this);

		do {
			if ($ref->hasProperty($name)) {
				$prop = $ref->getProperty($name);
				if ($prop->isStatic()) return;
				if ($prop->getDeclaringClass()->getName() === $ref->getName()) {
					$declaringClass = $ref->getName();
					break;
				}
			}
		}
		while ($ref = $ref->getParentClass());

		if ($declaringClass === null) {
			$this->{$name} = $value; // không khai báo → dynamic property như cũ
			return;
		}

		\Closure::bind(function($n, $v) {
			$this->{$n} = $v;
		}, $this, $declaringClass)($name, $value);
	}

	/**
	 * Xử lý lỗi auto-inject trong __wpspConstruct.
	 *
	 * - $rethrow + WP_DEBUG → ném LogicException (giữ exception gốc qua $previous).
	 * - Còn lại             → log (logger 'log' của container nếu có, ngược lại error_log)
	 *                         + action "{app}_injection_failed".
	 */
	protected function handleInjectionError(\Throwable $e, string $className, string $name, bool $rethrow): void {
		$message = sprintf(
			'[%s] Can not inject [%s] into property $%s: %s',
			static::class, $className, $name, $e->getMessage()
		);

		if ($rethrow && defined('WP_DEBUG') && WP_DEBUG) {
			throw new \LogicException($message, 0, $e);
		}

		$this->logError($message, ['exception' => $e]);

		// Hook cho plugin tự xử lý (Sentry, Query Monitor...).
		if (function_exists('do_action')) {
			do_action($this->hookPrefix() . '_injection_failed', $className, $name, $e, $this);
		}
	}

	/**
	 * Ghi log lỗi: logger 'log' của container nếu có, ngược lại error_log.
	 */
	protected function logError(string $message, array $context = []): void {
		try {
			$app = $this->currentApp();

			if ($app && method_exists($app, 'bound') && method_exists($app, 'make') && $app->bound('log')) {
				$app->make('log')->error($message, $context);
				return;
			}
		}
		catch (\Throwable $logError) {
		}

		error_log($message);
	}

	/*
	 * =====================================================================
	 * WORDPRESS HOOK ARGS
	 * =====================================================================
	 */

	/**
	 * Map đối số WordPress hook (add_action / add_filter) vào signature theo thứ tự.
	 *
	 * - Param không type / type builtin → nhận đối số hiện tại.
	 * - Param type class → chỉ nhận nếu đối số là instance của class đó (vd: \WP_Post $post),
	 *   ngược lại để DI (vd: TestService $service, Request $request) và KHÔNG tiêu thụ đối số.
	 * - Param nullable nhận được null từ WP → nhận null.
	 * - Param variadic → nhận toàn bộ phần còn lại (key số).
	 * - Param có attribute của Laravel (#[CurrentUser]...) → để DI, KHÔNG tiêu thụ đối số.
	 *
	 * Nhờ vậy cả 2 cách viết đều đúng:
	 * - updatePost($post_id, $post, $update, Request $request, TestService $testService)
	 * - updatePost(TestService $testService, $post_id, \WP_Post $post, $update, Request $request)
	 *
	 * do_action() gọi KHÔNG có đối số (hook trang admin của add_menu_page(),
	 * wp_ajax_*, template_redirect...) vẫn truyền '' cho callback. '' đơn lẻ này
	 * được coi là "không có hook args", TRỪ route Filters
	 * (apply_filters('x', '') là giá trị thật cần giữ).
	 *
	 * @param \ReflectionParameter[] $parameters
	 *
	 * @return array<string|int, mixed>
	 */
	protected function mapHookArgs(array $parameters, array $wpParams): array {
		if (empty($wpParams)) {
			return [];
		}

		$wpParams = array_values($wpParams);

		if ($this->isWpEmptyHookPlaceholder($wpParams)) {
			return [];
		}

		$total  = count($wpParams);
		$mapped = [];
		$i      = 0;

		foreach ($parameters as $param) {
			if ($i >= $total) {
				break;
			}

			if ($this->contextualAttribute($param)) {
				continue;
			}

			if ($param->isVariadic()) {
				foreach (array_slice($wpParams, $i) as $rest) {
					$mapped[] = $rest;
				}
				break;
			}

			$value     = $wpParams[$i];
			$className = $this->getClassFromType($param->getType());

			if ($className !== null) {
				if ($value instanceof $className || ($value === null && $param->allowsNull())) {
					$mapped[$param->getName()] = $value;
					$i++;
				}
				continue;
			}

			$mapped[$param->getName()] = $value;
			$i++;
		}

		return $mapped;
	}

	/**
	 * [''] là placeholder WordPress tự thêm khi do_action() không có đối số
	 * (WP_Hook: `if (empty($arg)) $arg[] = '';`). Không áp dụng cho route Filters.
	 */
	protected function isWpEmptyHookPlaceholder(array $wpParams): bool {
		return count($wpParams) === 1
			&& $wpParams[0] === ''
			&& !$this instanceof Filters\Filters;
	}

	/**
	 * Phần hook args dành cho tham số variadic (các key dạng số).
	 */
	protected function variadicHookArgs(array $hookArgs): array {
		return array_values(array_filter($hookArgs, 'is_int', ARRAY_FILTER_USE_KEY));
	}

	/**
	 * Gộp hook args của WordPress vào $callParams theo signature của callback.
	 */
	protected function withHookArgs($callback, array $callParams, array $wpParams): array {
		if (empty($wpParams)) {
			return $callParams;
		}

		try {
			$reflection = $this->reflectCallable($callback);
		}
		catch (\Throwable $e) {
			return $callParams;
		}

		return array_merge($callParams, $this->mapHookArgs($reflection->getParameters(), $wpParams));
	}

	/*
	 * =====================================================================
	 * ROUTE / REFLECTION
	 * =====================================================================
	 */

	/**
	 * Đưa route hiện tại vào request để callback có thể gọi $request->route('id').\
	 * Ví dụ:
	 * - /wpsp/posts/{id}
	 *
	 * Trong callback có thể gọi:
	 *
	 * protected function posts(Request \$request) {\
	 * ㅤ\$id = $request->route('id');\
	 * }
	 */
	protected function setRouteResolver() {
		$route = $this->funcs->_getRouteManager()->currentRoute() ?? null;

		if (!$route || !in_array($route->type, ['AdminPages', 'Apis', 'Ajaxs', 'FrontPages', 'RewriteFrontPages'])) {
			return;
		}

		if (!method_exists($this->request, 'setRouteResolver')) {
			return;
		}

		$requestMethod = strtoupper($this->request->getMethod());

		// HEAD dùng chung route GET.
		if ($requestMethod !== strtoupper($route->method) && !($requestMethod === 'HEAD' && strtoupper($route->method) === 'GET')) {
			return;
		}

		$fullPath    = $route->fullPath;
		$regexPath   = $this->funcs->_regexPath($fullPath, $route->args['force_regex'] ?? false);
		$requestPath = empty($regexPath) ? null : $this->matchedRouteUri($route, $fullPath, $regexPath, $this->request->getRequestUri());

		if ($requestPath === null) {
			return;
		}

		if (
			$this->funcs->_pregMatch('/' . $route->fullPathRegex . '/iu', $requestPath)
			|| $this->funcs->_pregMatch('/' . $fullPath . '/iu', $requestPath)
			|| $this->funcs->_pregMatch($route->fullPathRegex, $requestPath)
		) {
			$this->request->setRouteResolver(fn() => $route);
			$this->setRouterCurrentRoute($route);
		}
	}

	/**
	 * Reflection cho callable, cache theo Class::method (Closure không cache được).
	 */
	protected function reflectCallable($callbackOrClass, $method = null): \ReflectionFunctionAbstract {
		static $cache = [];

		if ($callbackOrClass instanceof \Closure) {
			return new \ReflectionFunction($callbackOrClass);
		}

		if (is_array($callbackOrClass)) {
			$method          = $callbackOrClass[1] ?? $method;
			$callbackOrClass = $callbackOrClass[0];
		}

		$class = is_object($callbackOrClass) ? get_class($callbackOrClass) : $callbackOrClass;

		return $cache[$class . '::' . $method] ??= new \ReflectionMethod($class, $method);
	}

	/**
	 * Lấy tên class từ một ReflectionType.
	 *
	 * Chỉ các kiểu đối tượng (class/interface) mới được trả về. Các kiểu
	 * dựng sẵn của PHP như string, int, bool, float, array... sẽ bị bỏ qua.
	 * Đối với Union Type, hàm sẽ trả về class đầu tiên tìm thấy.
	 *
	 * Ví dụ:
	 * - LoggerInterface      => "LoggerInterface"
	 * - string               => null
	 * - Logger|NullLogger    => "Logger"
	 */
	protected function getClassFromType(?\ReflectionType $type): ?string {
		if ($type instanceof \ReflectionNamedType) {
			return $type->isBuiltin() ? null : $type->getName();
		}

		if ($type instanceof \ReflectionUnionType) {
			foreach ($type->getTypes() as $t) {
				if ($t instanceof \ReflectionNamedType && !$t->isBuiltin()) {
					return $t->getName();
				}
			}
		}

		return null;
	}

	/*
	 * =====================================================================
	 * GIÁ TRỊ TRẢ VỀ CỦA ACTION
	 * ---------------------------------------------------------------------
	 * Trang rewrite, trang front, Ajax → sendReturnedResponse()
	 * REST API                         → restResult()
	 * Trang quản trị                   → handleAdminActionResult()
	 * =====================================================================
	 */

	/**
	 * Giá trị mà action của trang quản trị trả về:
	 * - Response (chuyển trang, JSON, tải tệp...) → gửi đi thay cho trang rồi dừng, kể cả khi khung wp-admin đã được in.
	 * - View hoặc chuỗi → in vào trang, chỉ khi action đang in nội dung trang ($print).
	 */
	protected function handleAdminActionResult($result, bool $print = false): void {
		if ($this->isReturnedResponse($result)) {
			$this->discardOutput();
			$this->sendReturnedResponse($result);
		}
		elseif ($print) {
			echo $this->runAction(fn() => $this->returnedHtml($result));
		}
	}

	/**
	 * Bỏ nội dung đã in nhưng chưa gửi, để không lẫn vào Response sắp gửi.
	 */
	protected function discardOutput(): void {
		while (!headers_sent() && ob_get_level() > 0 && @ob_end_clean());
	}

	/**
	 * Để WordPress gửi $rest như mọi kết quả REST (mã trạng thái, header, CORS...), riêng phần nội dung do $send tự in:
	 * HTML, tệp... không được chuyển thành JSON.
	 */
	protected function serveRestContent(\WP_REST_Response $rest, callable $send): \WP_REST_Response {
		add_filter('rest_pre_serve_request', function($served, $result) use ($rest, $send) {
			if ($served || $result !== $rest) {
				return $served;
			}

			// 304: trình duyệt đã có nội dung.
			if ($rest->get_status() !== 304) {
				$send();
			}
			return true;
		}, 10, 2);

		return $rest;
	}

	/*
	 * =====================================================================
	 * RESOLVE & CALL
	 * =====================================================================
	 */

	/**
	 * Trả về Closure chứa callback đã được resolve Dependency Injection.
	 */
	protected function resolveCallback($callback, $callParams = []) {
		return $this->resolveAndCall($callback, $callParams, false);
	}

	/**
	 * Call callback với Dependency Injection.\
	 * "callParams" có thể được chuẩn bị bằng method getCallParams().
	 *
	 * - $call = true : gọi ngay, trả kết quả callback.
	 * - $call = false: trả Closure để WordPress gọi sau (add_menu_page, add_action...).
	 *   Closure này nhận hook args của WordPress và map vào signature.
	 *
	 * Ngữ cảnh container được gắn ngay (giữ hành vi cũ) VÀ gắn lại tại thời điểm
	 * callback thực sự chạy, vì giữa 2 thời điểm đó plugin khác có thể đã chạy.
	 */
	protected function resolveAndCall($callback, $callParams = [], $call = true, $method = null) {
		// Set route resolver.
//		$this->setRouteResolver();

		$this->bindContainerContext();

		if (!$call) {
			return function(...$wpParams) use ($callback, $callParams) {
				return $this->invokeHook($callback, $this->withHookArgs($callback, (array)$callParams, $wpParams), $wpParams);
			};
		}

		return $this->invokeResolved($callback, (array)$callParams);
	}

	/**
	 * Gắn ngữ cảnh container, kiểm tra controller middleware (Policy...) rồi gọi callback với DI.
	 */
	protected function invokeResolved($callback, array $callParams) {
		$this->bindContainerContext();

		$route = $this->routeOfAction($callback, $callParams);

		$this->sendMiddlewareHeaders($route);
		$this->authorizeControllerAction($callback, $callParams);
		$this->sendMiddlewareHeaders($route); // Middleware của controller.

		if ($route?->isHttp() && ($param = $this->missingParam($callback, $callParams))) {
			$this->abortMissingParam($param);
		}

		return $this->runAction(function() use ($callback, $callParams, $route) {
			$params = $this->paramsForContainerCall($callback, $callParams);

			return $this->precognitionResponse($route, $callback, $params) ?? $this->callWithContainer($callback, $params);
		});
	}

	/**
	 * Gọi action của Route::action() / Route::filter() với các đối số WordPress truyền vào hook.
	 *
	 * Action có param bắt buộc kiểu enum / model mà hook không truyền vào thì không thể chạy: bỏ qua riêng action này rồi ghi log.
	 * Hook có thể chạy trên mọi trang, để TypeError hoặc gửi trang 404 thì các trang không liên quan cũng hỏng.
	 * Bỏ qua filter = trả về nguyên giá trị đang lọc.
	 */
	protected function invokeHook($callback, array $callParams, array $wpParams) {
		static $logged = [];

		$route = $callParams['route'] ?? null;
		$param = $this->isHookRoute($route) ? $this->missingParam($callback, $callParams, true) : null;

		if ($param === null) {
			return $this->invokeResolved($callback, $callParams);
		}

		$message = 'Skipped the "' . $route->fullPath . '" ' . $route->method . '. ' . $this->describeMissingParam($param);

		// Một hook có thể chạy hàng trăm lần trên một trang.
		if (!isset($logged[$message])) {
			$logged[$message] = true;
			$this->logError($message);
		}

		return $wpParams[0] ?? null;
	}

	/**
	 * Route::action() / Route::filter(), khai báo ở tệp route nào cũng vậy.
	 */
	protected function isHookRoute($route): bool {
		return $route instanceof RouteData && in_array($route->method, ['action', 'filter'], true);
	}

	/**
	 * Param bắt buộc của $callback không có giá trị trong $callParams (null, chắc chắn TypeError khi gọi), hoặc null nếu đủ cả.
	 *
	 * Param không có mặt trong $callParams do container tạo nên không tính là thiếu.
	 *
	 * @param bool $boundOnly Chỉ xét param kiểu enum / model.
	 */
	protected function missingParam($callback, array $callParams, bool $boundOnly = false): ?\ReflectionParameter {
		foreach ($this->reflectCallable($callback)->getParameters() as $param) {
			$name = $param->getName();

			if (
				array_key_exists($name, $callParams) && $callParams[$name] === null
				&& !$param->allowsNull()
				&& (!$boundOnly || $this->getClassFromType($param->getType()))
			) {
				return $param;
			}
		}

		return null;
	}

	/**
	 * URL thiếu tham số bắt buộc của action, vd: "?page=orders" với show(Order $order) → 404, như khi không tìm thấy model.
	 */
	protected function abortMissingParam(\ReflectionParameter $param): void {
		$message = $this->funcs->_trans('Data not found.', [], true);

		// Thường gặp khi đang viết code: tên param khác với tên trong đường dẫn.
		if (defined('WP_DEBUG') && WP_DEBUG) {
			$message .= ' ' . $this->describeMissingParam($param);
		}

		$this->abortWithStatus($message, 404, '404 - Not Found');
	}

	protected function describeMissingParam(\ReflectionParameter $param): string {
		$function = $param->getDeclaringFunction();
		$name     = $function instanceof \ReflectionMethod
			? $function->class . '::' . $function->name . '()'
			: 'the closure at ' . $function->getFileName() . ':' . $function->getStartLine();

		return 'Missing value for the required parameter $' . $param->getName() . ' of ' . $name . '.';
	}

	/**
	 * Route mà $callback chính là action của nó, null = callback khác (method vòng đời của page class, hook...).
	 */
	protected function routeOfAction($callback, array $callParams): ?RouteData {
		$route = $callParams['route'] ?? null;

		if (!$route instanceof RouteData) {
			return null;
		}

		$isAction = $callback instanceof \Closure
			? $callback === $route->callback
			: is_array($callback) && is_array($route->callback) && isset($callback[1]) && $callback[1] === ($route->callback[1] ?? null);

		return $isAction ? $route : null;
	}

	/**
	 * Chạy code của action (hoặc của view mà action trả về) và gửi đúng trang lỗi cho các exception đã biết.
	 */
	protected function runAction(\Closure $action) {
		if ($this->runningInternalRestRequest) {
			return $this->runInternalAction($action);
		}

		try {
			return $action();
		}
		catch (\Throwable $e) {
			$this->renderActionException($e);

			$this->dropMiddlewareCacheHeaders();

			// Lỗi ném ra ngoài chỉ tới log PHP (tắt debug) hoặc trang lỗi (bật debug) → báo cho Laravel tại đây.
			$this->reportToLaravel($e);

			throw $e;
		}
	}

	/**
	 * Chạy controller middleware của page class ngay trước ACTION của route.
	 *
	 * Controller middleware được khai báo trong page class, thường ở customProperties():
	 * - $this->authorizeResource(UsersModel::class, 'user');   (AuthorizesRequests)
	 *       index → can:viewAny,UsersModel   show → can:view,user      create / store → can:create,UsersModel
	 *       edit / update → can:update,user  destroy → can:delete,user
	 * - $this->middleware('can:update,user')->only('edit', 'update');   (InstanceMiddlewareTrait)
	 * - implements HasMiddleware + public static function middleware(): array   (Laravel 11+)
	 * - #[Middleware('auth')], #[Authorize('update', 'user')] trên class hoặc method   (Laravel 13)
	 *
	 * Chỉ áp dụng khi method đang gọi CHÍNH LÀ action của route (RouteData::$callback[1]),
	 * vd: 'show', 'update', hoặc 'index' khi trang admin render. Các method vòng đời
	 * (__wpspConstruct, customProperties, init, matchedCurrentAccess...) không bị chặn.
	 *
	 * Tham số model ('user') lấy từ $callParams đã bind (model binding của action).
	 * Bị từ chối → gửi response middleware (nếu có) hoặc dừng với 403 + message của Policy.
	 */
	protected function authorizeControllerAction($callback, array $callParams): void {
		if (!is_array($callback) || !is_object($callback[0] ?? null) || !is_string($callback[1] ?? null)) {
			return;
		}

		[$instance, $method] = $callback;
		$route = $callParams['route'] ?? null;

		if (!$route instanceof RouteData || !is_array($route->callback) || ($route->callback[1] ?? null) !== $method) {
			return;
		}

		$middlewares = $this->instanceMiddlewareFor($instance, $method);

		if (empty($middlewares)) {
			return;
		}

		$request = $this->resolveCurrentRequest();

		// Đã kiểm tra (và PASS) sớm bằng authorizeRouteActionEarly() trong request này → không chạy Policy lần 2.
		$authorizedKey = '_' . $this->hookPrefix() . '_instance_authorized.' . spl_object_id($route) . '.' . $method;

		// Route REST luôn kiểm tra lại: rest_do_request() và /batch/v1 gọi cùng một route nhiều lần với tham số khác nhau.
		if (!isset($callParams['wpRestRequest']) && $this->requestStash($request, $authorizedKey)) {
			return;
		}

		// 1 block AND: mọi controller middleware áp cho action đều phải PASS.
		// Gọi sớm (authorizeRouteActionEarly()) chưa có params đã bind → lấy tham số từ URL.
		$args = array_intersect_key($callParams, ['route' => 1, 'wpRestRequest' => 1]);

		if (empty($callParams['early'])) {
			$args['parameters'] = $callParams;
		}

		if ($this->isPassedMiddleware([$middlewares], $request, $args)) {
			$this->requestStash($request, $authorizedKey, true);
			return;
		}

		if ($this->runningInternalRestRequest) {
			throw $this->blockedMiddlewareException($request);
		}

		if ($this->sendBlockedMiddlewareResponse($request)) {
			exit;
		}

		$this->redirectGuestToLogin();

		$this->abortWithStatus(
			$this->lastAuthorizationMessage($request) ?? 'This action is unauthorized.',
			403,
			'403 - Forbidden'
		);
	}

	/**
	 * Kiểm tra controller middleware (authorizeResource(), $this->middleware(), HasMiddleware)
	 * của action route SỚM, trước khi WordPress in giao diện.
	 *
	 * Vì sao: action "index" của AdminPages được gọi trong callback render của add_menu_page(),
	 * lúc header wp-admin đã in ra. wp_die() khi đó chỉ in message bên trong giao diện wp-admin
	 * (WordPress bỏ khung HTML lỗi khi did_action('admin_head')). Gọi hàm này ngay sau khi tạo
	 * instance page (AdminPages, nhánh "init") để bị từ chối thì ra trang lỗi đầy đủ.
	 *
	 *     $callback = $this->prepareRouteCallback($callback, $constructParams);
	 *     if (đang truy cập đúng trang này) {
	 *         $this->authorizeRouteActionEarly($callback[0], $route);
	 *     }
	 *
	 * PASS → được ghi nhớ, lần gọi action thật không chạy Policy lần nữa.
	 * Tham số route lấy từ URL (named capture / query / POST), chưa có params đã bind của action.
	 */
	public function authorizeRouteActionEarly($instance, $route, ?string $method = null): void {
		if (!is_object($instance) || !$route instanceof RouteData) {
			return;
		}

		$method ??= (is_array($route->callback) && is_string($route->callback[1] ?? null)) ? $route->callback[1] : null;

		// Khi action chạy thì WordPress đã in khung wp-admin, không gửi header được nữa.
		$this->sendMiddlewareHeaders($route);

		if ($method === null) {
			return;
		}

		$this->authorizeControllerAction([$instance, $method], ['route' => $route, 'early' => true]);
		$this->sendMiddlewareHeaders($route);
	}

	/**
	 * Danh sách controller middleware của $instance áp cho $method.
	 *
	 * - getMiddleware(): [['middleware' => ..., 'options' => ['only' => [...], 'except' => [...]]], ...]
	 *   (Illuminate\Routing\Controller / InstanceMiddlewareTrait).
	 * - HasMiddleware: static middleware() trả Middleware (->only() / ->except()), string hoặc Closure.
	 * - Attribute #[Middleware], #[Authorize] (class con của #[Middleware]) trên class và method.
	 */
	protected function instanceMiddlewareFor($instance, string $method): array {
		$result = [];

		if (method_exists($instance, 'getMiddleware')) {
			foreach ((array)$instance->getMiddleware() as $entry) {
				if (is_array($entry) && array_key_exists('middleware', $entry)
					&& $this->middlewareAppliesTo((array)($entry['options'] ?? []), $method)) {
					$result[] = $entry['middleware'];
				}
			}
		}

		if (is_a($instance, 'Illuminate\\Routing\\Controllers\\HasMiddleware')) {
			foreach ((array)$instance::middleware() as $middleware) {
				if (is_object($middleware) && !$middleware instanceof \Closure && property_exists($middleware, 'middleware')) {
					$options = array_filter(['only' => $middleware->only ?? null, 'except' => $middleware->except ?? null], fn($v) => $v !== null);
					if ($this->middlewareAppliesTo($options, $method)) {
						$items = $middleware->middleware;

						// new Middleware(['can:a', 'can:b']): mỗi phần tử là một middleware.
						if (is_array($items) && !array_key_exists('relation', $items) && !$this->isClassMethodLeaf($items)) {
							array_push($result, ...array_values($items));
						}
						else {
							$result[] = $items;
						}
					}
				}
				else {
					$result[] = $middleware;
				}
			}
		}

		return array_merge($result, $this->controllerAttributes($instance, $method, 'Illuminate\\Routing\\Attributes\\Controllers\\Middleware'));
	}

	/**
	 * Middleware ghi trong các attribute $attribute áp cho $method: của class (class cha trước), rồi tới của method.
	 */
	protected function controllerAttributes($class, string $method, string $attribute): array {
		if (!class_exists($attribute) || !method_exists($class, $method)) {
			return [];
		}

		$targets = [new \ReflectionMethod($class, $method)];

		for ($reflection = new \ReflectionClass($class); $reflection; $reflection = $reflection->getParentClass()) {
			array_unshift($targets, $reflection);
		}

		$result = [];

		foreach ($targets as $target) {
			foreach ($target->getAttributes($attribute, \ReflectionAttribute::IS_INSTANCEOF) as $item) {
				$item = $item->newInstance();

				if ($this->middlewareAppliesTo(['only' => $item->only, 'except' => $item->except], $method)) {
					$result[] = $item->middleware;
				}
			}
		}

		return $result;
	}

	/**
	 * Kiểm tra options only / except của controller middleware.
	 */
	protected function middlewareAppliesTo(array $options, string $method): bool {
		if (isset($options['only']) && !in_array($method, (array)$options['only'], true)) {
			return false;
		}

		if (isset($options['except']) && in_array($method, (array)$options['except'], true)) {
			return false;
		}

		return true;
	}

	/**
	 * Container kiểu Laravel (BoundMethod) nối MỌI param thừa (array_values) vào cuối
	 * danh sách đối số. Với method thường, PHP bỏ qua đối số thừa nên vô hại. Nhưng
	 * với method có tham số variadic (...$rest), $rest sẽ nhận cả path, full_path, route...
	 *
	 * Chỉ với callback CÓ variadic: giữ key là tên param của callback và key số
	 * (hook args cho variadic), bỏ các key chuỗi thừa. Callback khác giữ nguyên.
	 */
	protected function paramsForContainerCall($callback, array $callParams): array {
		try {
			$parameters = $this->reflectCallable($callback)->getParameters();
		}
		catch (\Throwable $e) {
			return $callParams;
		}

		$hasVariadic = false;
		$names       = [];

		foreach ($parameters as $param) {
			$names[$param->getName()] = true;
			if ($param->isVariadic()) {
				$hasVariadic = true;
			}
		}

		if (!$hasVariadic) {
			return $callParams;
		}

		return array_filter($callParams, fn($k) => is_int($k) || isset($names[$k]), ARRAY_FILTER_USE_KEY);
	}

	/**
	 * Trả về callback với Dependency Injection.\
	 * Tự động hoàn toàn.
	 */
	protected function autoResolveCallback($path, $fullPath, $requestPath, $callbackOrClass, $method = null, $args = []) {
		return $this->autoResolveAndCall($path, $fullPath, $requestPath, $callbackOrClass, $method, $args, false);
	}

	/**
	 * Gọi callback với Dependency Injection.\
	 * Tự động hoàn toàn.
	 */
	protected function autoResolveAndCall($path, $fullPath, $requestPath, $callbackOrClass, $method = null, $args = [], $call = true) {
		$class  = is_array($callbackOrClass) ? $callbackOrClass[0] : $callbackOrClass;
		$method = $method ?? (is_array($callbackOrClass) ? ($callbackOrClass[1] ?? null) : null);
		$method = $method ?? '__instanceConstruct';

		if ($class && $method && method_exists($class, $method)) {
			$callback = $this->prepareCallbackFunction($method, $path, $fullPath, $class, $args);
			return $this->resolveAndCall($callback, [], $call, $method);
		}

		return null;
	}

	/*
	 * =====================================================================
	 * UTILS
	 * =====================================================================
	 */

	/**
	 * Chuẩn hóa callback để trả về [class, method].
	 */
	protected function normalizeCallback($callback) {
		if ($callback instanceof \Closure) {
			return [null, $callback];
		}

		if (is_array($callback) && is_object($callback[0]) && is_string($callback[1])) {
			return [$callback[0], $callback[1]];
		}

		throw new \RuntimeException("Invalid callback format");
	}

	/**
	 * Build params for callable (route callback).
	 */
	protected function buildParametersForCallable($callback, $path, $fullPath, $requestPath, $args = [], $wpParams = []) {
		[$class, $method] = $this->normalizeCallback($callback);

		// Closure: normalizeCallback trả [null, Closure] → reflect chính Closure.
		if ($class === null) {
			return $this->getCallParams($path, $fullPath, $requestPath, $method, null, $args, $wpParams);
		}

		return $this->getCallParams($path, $fullPath, $requestPath, $class, $method, $args, $wpParams);
	}

	/*
	 * =====================================================================
	 * RIÊNG CỦA BẢN CORE (Illuminate / Laravel Framework)
	 * =====================================================================
	 *
	 * Cùng tên, cùng vai trò, cùng thứ tự với section tương ứng của bản LITE.
	 */

	/**
	 * Response tạm mà $next trả về cho middleware.
	 *
	 * Nội dung mỗi lần một khác: middleware tự tính ETag từ nội dung này thì trình duyệt không nhầm là trang chưa thay đổi.
	 */
	protected function makeNextResponse() {
		return new LaravelResponse('OK ' . bin2hex(random_bytes(8)), 200);
	}

	/**
	 * Trình duyệt đã có đúng nội dung này (If-None-Match, If-Modified-Since) hay chưa.
	 */
	protected function isNotModified(array $headers): bool {
		return (new Response('', 200, $headers))->isNotModified($this->request);
	}

	/**
	 * Request Precognition trên route có middleware "precognitive": chỉ validate, không chạy action, như Laravel.
	 *
	 * Tạo các tham số của action là đủ: FormRequest tự validate lúc được tạo và ném ValidationException nếu dữ liệu sai.
	 * null = request bình thường.
	 */
	protected function precognitionResponse(?RouteData $route, $callback, array $params): ?Response {
		if ($route === null || !$this->requestStash($this->resolveCurrentRequest(), $this->precognitionKey($route))) {
			return null;
		}

		(new class extends BoundMethod {
			public static function resolve($container, $callback, array $params): void {
				static::getMethodDependencies($container, $callback, $params);
			}
		})::resolve($this->currentApp(), $callback, $params);

		return new Response('', 204, ['Precognition-Success' => 'true']);
	}

	protected function precognitionKey(RouteData $route): string {
		return '_' . $this->hookPrefix() . '_precognition.' . spl_object_id($route);
	}

	/**
	 * Khởi tạo class với DI constructor.
	 */
	protected function containerMake(string $class) {
		return $this->currentApp()->make($class);
	}

	/**
	 * Gọi callback với DI (theo tên param, type-hint, default value).
	 */
	protected function callWithContainer($callback, array $params) {
		return $this->currentApp()->call($callback, $params);
	}

	/**
	 * Gắn ngữ cảnh global của Laravel về application của plugin hiện tại.
	 *
	 * PHẢI chạy MỖI LẦN trước khi gọi callback. Không được "tối ưu" thành
	 * chạy 1 lần hay bỏ qua khi "có vẻ đã set". Trong môi trường nhiều plugin
	 * WPSP cùng chạy, mỗi plugin có container riêng. Các giá trị global
	 * (Container::$instance, Facade::$app, Model resolver) bị plugin chạy sau
	 * ghi đè bất kỳ lúc nào.
	 *
	 * Nếu sai ngữ cảnh:
	 * - redirect()->withErrors() / ->with() flash vào session của plugin khác
	 *   → trang đích không thấy $errors.
	 * - Model query nhầm connection, event không dispatch.
	 *
	 * Facade cache resolved instance trong static::$resolvedInstance, và
	 * setFacadeApplication() KHÔNG xoá cache này. Vì vậy khi đổi sang container
	 * khác, ta xoá cache để Session::, Redirect::, Validator::... resolve lại
	 * từ đúng container. Nếu container không đổi thì không xoá.
	 */
	protected function bindContainerContext(): void {
		$container = $this->currentApp();

		if (!$container) {
			return;
		}

		// Đổi các giá trị static dùng chung của Laravel (Blade Component, Paginator, lệnh Artisan...) sang plugin sắp chạy.
		SharedState::switch(Facade::getFacadeApplication(), $container);

		if (Facade::getFacadeApplication() !== $container) {
			Facade::clearResolvedInstances();
		}

		Container::setInstance($container);
		Facade::setFacadeApplication($container);
		Model::setConnectionResolver($container['db']);
		Model::setEventDispatcher($container['events']);

	}

	/**
	 * Nếu $className là Request mà request hiện tại là instance của nó → trả về request hiện tại.
	 * Ngược lại null.
	 *
	 * Class con khác (vd: FormRequest) để container resolve: Laravel cần chạy
	 * validation / authorize của FormRequest, không được copy thủ công.
	 */
	protected function resolveRequestForType(string $className) {
		if (!is_a($className, Request::class, true)) {
			return null;
		}

		$current = $this->resolveCurrentRequest();

		return ($current instanceof $className) ? $current : null;
	}

	/**
	 * Model binding cho 1 param (chỉ gọi khi route khớp): Eloquent, OptionModel, UserModel.
	 *
	 * OptionModel / UserModel (giống bản LITE) không tìm thấy: param cho phép null → null, ngược lại → 404.
	 *
	 * @return array{0: bool, 1: mixed} [là model?, giá trị binding].
	 */
	protected function resolveModelParam(\ReflectionParameter $param, string $className, array $sources, bool $abort = true): array {
		if (is_subclass_of($className, OptionModel::class) || is_a($className, UserModel::class, true)) {
			unset($sources['attributes']);
			$id    = $this->routeInput($sources, $param->getName())[1];
			$model = is_scalar($id) && $id !== '' ? $className::find($id) : null;

			if (!$model && !$param->allowsNull()) {
				$this->failDataNotFound($abort);
			}

			return [true, $model];
		}

		if (!is_subclass_of($className, Model::class)) {
			return [false, null];
		}

		return [true, $this->resolveModelBinding($className, $param, $sources, $abort)];
	}

	/**
	 * Class mà resolveModelParam() tìm được từ dữ liệu của request.
	 */
	protected function isBindableModel(string $className): bool {
		return is_subclass_of($className, Model::class) || is_subclass_of($className, OptionModel::class) || is_a($className, UserModel::class, true);
	}

	/**
	 * Hỏi Gate của Laravel (Policy / Gate::define) cho 'can:' middleware.
	 *
	 * Gate dùng user resolver của auth (đã có fallback user WordPress trong WPSP),
	 * giống Authorize middleware của Laravel. Dùng inspect() để lấy message của Policy.
	 *
	 * Lỗi khi gọi Policy là lỗi lập trình, không phải "không có quyền", vd:
	 * - ->can('view', Post::class): Gate bỏ tên class → view($user) thiếu đối số (ArgumentCountError).
	 * - Policy khai báo view(UsersModel $user, ...) nhưng user là WPUsersModel (TypeError).
	 * → WP_DEBUG: ném lại để thấy ngay (giống Laravel trả 500).
	 * → Production: từ chối + error_log để không lộ chi tiết.
	 *
	 * @return array{0: bool, 1: ?string, 2: ?int} [được phép?, message, mã HTTP Policy yêu cầu]
	 */
	protected function authorizeAbility(string $ability, array $arguments, $request): array {
		try {
			$gate = $this->currentApp()->make(\Illuminate\Contracts\Auth\Access\Gate::class);

			// raw() thay vì inspect(): cần biết Gate có xử lý ability này không (null = không có
			// before / Policy / define / after nào trả kết quả) để fallback sang capability WordPress.
			try {
				$result = $gate->raw($ability, $arguments);
			}
			catch (\Illuminate\Auth\Access\AuthorizationException $e) {
				$response = $e->toResponse();
				return [$response->allowed(), $response->message(), $response->status()];
			}

			if ($result === null && $this->capabilityFallbackEnabled()) {
				return $this->authorizeCapability($ability, $arguments);
			}

			// Phần còn lại giống Gate::inspect().
			if ($result instanceof \Illuminate\Auth\Access\Response) {
				return [$result->allowed(), $result->message(), $result->status()];
			}

			if ($result) {
				return [true, null, null];
			}

			$denial = (fn() => $this->defaultDenialResponse ?? null)->call($gate);

			return $denial instanceof \Illuminate\Auth\Access\Response
				? [false, $denial->message(), $denial->status()]
				: [false, null, null];
		}
		catch (\Throwable $e) {
			return $this->handleAuthorizationError($e, $ability, $arguments);
		}
	}

	/**
	 * Bật fallback sang capability WordPress (giống bản LITE): config('auth.capability_fallback'), mặc định true.
	 * Nhờ đó ->can('manage_options'), ->can('edit_post', 'post') dùng được mà không cần Gate::define().
	 */
	protected function capabilityFallbackEnabled(): bool {
		return CapabilityFallback::enabled($this->currentApp());
	}

	/**
	 * Kiểm tra bằng user_can() của WordPress với user WordPress đang đăng nhập (xem CapabilityFallback).
	 *
	 * @return array{0: bool, 1: ?string, 2: ?int}
	 */
	protected function authorizeCapability(string $ability, array $arguments = []): array {
		return [CapabilityFallback::check($ability, $arguments), null, null];
	}

	/**
	 * Exception mang mã HTTP và lý do từ chối của Policy.
	 */
	protected function makeDenialException(int $status, string $message): \Throwable {
		return new HttpException($status, $message);
	}

	/**
	 * Trang lỗi (hoặc JSON) của exception đã chặn route, rồi dừng.
	 */
	protected function renderBlockingException(\Throwable $e): void {
		// Lỗi 5xx khác abort() đã được ghi log lúc bắt (xem runMiddlewareLeaf()).
		$this->renderByPluginHandler($e, $e instanceof HttpExceptionInterface || $this->getResponseStatusCode($e) < 500);
	}

	/**
	 * Chẩn đoán vì sao Gate từ chối (chỉ dùng khi WP_DEBUG): user Gate thấy, đối số,
	 * Policy tìm được và method sẽ gọi. Các trường hợp Gate từ chối KHÔNG gọi Policy:
	 * - user null và tham số đầu của method Policy không nullable;
	 * - đối số đầu không phải model / class có Policy (vd: '5' vì action chưa khai báo kiểu Model);
	 * - không có Policy và không có Gate::define() cho ability.
	 */
	protected function describeAuthorizationContext(string $ability, array $arguments): string {
		try {
			$gate = $this->currentApp()->make(\Illuminate\Contracts\Auth\Access\Gate::class);
			$user = (fn() => $this->resolveUser())->call($gate);
			$args = implode(', ', array_map([$this, 'describeAuthorizationArgument'], $arguments));

			$first  = $arguments[0] ?? null;
			$policy = (is_object($first) || (is_string($first) && class_exists($first))) ? $gate->getPolicyFor($first) : null;

			$parts = [
				'User: ' . ($user === null ? 'null (guest — Gate denies access if the policy does not allow a nullable user)' : $this->describeAuthorizationArgument($user)),
				'Arguments: [' . $args . ']',
			];

			if ($policy) {
				$parts[] = 'Policy: ' . get_class($policy) . '::' . $ability . '()'
					. (method_exists($policy, $ability) ? '' : ' — Method not found');
			}
			elseif ($gate->has($ability)) {
				$parts[] = 'Gate::define(\'' . $ability . '\')';
			}
			elseif ($this->capabilityFallbackEnabled()) {
				$wpUser  = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
				$parts[] = "No Policy / Gate::define → capability WordPress user_can('" . $ability . "')"
					. (($wpUser instanceof \WP_User && $wpUser->exists()) ? ' with WP_User#' . $wpUser->ID : ' — not logged in WordPress')
					. (($first === null || is_object($first) || (is_string($first) && class_exists($first))) ? '' : ' (if you want to use Policy: first argument is not a model — action already declared Model type for the parameter?)');
			}
			else {
				$parts[] = 'No Policy / Gate::define for this ability (capability fallback is disabled)'
					. (is_object($first) || (is_string($first) && class_exists($first)) ? '' : ' — first argument is not a model (action already declared Model type for the parameter?)');
			}

			return implode(' | ', $parts);
		}
		catch (\Throwable $e) {
			return 'Can not diagnose: ' . $e->getMessage();
		}
	}

	/**
	 * ThrottleRequests của Laravel, inject đúng RateLimiter đang giữ named limiter (xem throttleRateLimiter()).
	 */
	protected function makeThrottleMiddleware(array $parameters) {
		return $this->currentApp()->make(ThrottleRequests::class, [
			'limiter' => $this->throttleRateLimiter($parameters),
		]);
	}

	/**
	 * RateLimiter cho ThrottleRequests.
	 *
	 * Named limiter ('throttle:30rpm') được tìm lần lượt trên:
	 * 1. Container: Illuminate\Cache\RateLimiter (singleton của CacheServiceProvider).
	 * 2. Binding 'rate.limiter' (nếu plugin có, giống quy ước bản LITE).
	 * 3. Facade của plugin: {RootNamespace}\App\Widen\Support\Facades\RateLimiter.
	 * 4. Facade Laravel: Illuminate\Support\Facades\RateLimiter.
	 * Instance đầu tiên có limiter đó được dùng.
	 *
	 * Vì sao cần: RateLimiter::for() gọi trong ServiceProvider::register() (thay vì boot())
	 * chạy TRƯỚC khi Laravel nạp deferred services → limiter có thể được đăng ký vào một
	 * instance khác singleton của container. Khi đó ThrottleRequests tra không thấy và ném
	 * "Rate limiter [...] is not defined.". Cách đúng vẫn là khai báo trong boot().
	 *
	 * Không phải named limiter (hoặc không tìm thấy) → instance của container (1).
	 */
	protected function throttleRateLimiter(array $parameters = []): \Illuminate\Cache\RateLimiter {
		$candidates = $this->rateLimiterCandidates();
		$name       = $parameters[0] ?? null;

		// ThrottleRequests::handle() chỉ tra named limiter khi có đúng 1 tham số không phải số.
		if (count($parameters) === 1 && is_string($name) && !is_numeric($name)) {
			foreach ($candidates as $limiter) {
				if ($limiter->limiter($name) !== null) {
					return $limiter;
				}
			}
		}

		return $candidates[0] ?? $this->currentApp()->make(\Illuminate\Cache\RateLimiter::class);
	}

	/**
	 * Throttle vượt giới hạn / lỗi → dừng request.
	 *
	 * - ThrottleRequestsException → 429 + Retry-After / X-RateLimit-*.
	 * - HttpResponseException (Limit::response() của named limiter) → gửi đúng response đó.
	 * - Lỗi khác → 500 (message chỉ hiện khi WP_DEBUG).
	 */
	protected function respondThrottleFailure(\Throwable $e): void {
		if ($e instanceof ThrottleRequestsException) {
			$this->abortWithStatus($e->getMessage(), 429, '429 - Too Many Requests', $e->getHeaders());
		}

		if ($e instanceof HttpResponseException) {
			$this->sendResponseAndExit($e->getResponse());
		}

		$this->reportException($e);
		$this->abortWithStatus($this->safeErrorMessage($e), 500, '500 - Internal Server Error');
	}

	/**
	 * Dừng request với status code: JSON nếu client muốn JSON, ngược lại wp_die().\
	 * Luôn dừng hẳn để không có output nào bị nối thêm sau response lỗi.
	 *
	 * $message là chữ thường (lý do của Policy, message của exception có thể chứa dữ liệu người dùng nhập):
	 * trang HTML escape tại đây, JSON giữ nguyên. Nơi gọi không tự escape.
	 */
	protected function abortWithStatus(string $message, int $status, string $title, array $headers = []): void {
		if ($this->runningInternalRestRequest) {
			throw $this->makeDenialException($status, $message);
		}

		if ($this->funcs->_wantsJson()) {
			$response = new JsonResponse($this->funcs->_response(false, null, $message), $status, $headers);
			$response->send(...$this->responseSendArgs($response));
			exit;
		}

		$this->sendHeaders($headers);

		// Action "index" của trang quản trị chạy khi wp-admin đã in khung trang: wp_die() chỉ in message vào khung, không gửi mã lỗi.
		if (!headers_sent()) {
			status_header($status);
		}

		wp_die('<h1>' . $title . '</h1><p>' . esc_html($message) . '</p>', $title, [
			'back_link' => true,
			'response'  => $status,
		]);

		exit;
	}

	/**
	 * Prefix dự phòng khi không có funcs (xem hookPrefix()).
	 */
	protected function defaultHookPrefix(): string {
		return 'wpsp';
	}

	/**
	 * Gửi giá trị mà action trả về rồi dừng, giống Laravel:
	 *
	 *   return view('...');                       return redirect('/...')->with('status', '...');
	 *   return response()->json([...], 201);      return response()->download($file);
	 *   return ['a' => 1];                        return 'Nội dung';
	 *
	 * null, true, false, số nguyên (vd: return include ...; return printf(...);): action đã tự in nội dung
	 * → request chạy tiếp như bình thường.
	 */
	protected function sendReturnedResponse($result): void {
		if ($result === null || is_bool($result) || is_int($result)) {
			return;
		}

		// Controller dùng chung với REST API.
		if (is_wp_error($result)) {
			$result = rest_convert_error_to_response($result);
		}

		if ($result instanceof \WP_HTTP_Response) {
			$this->mergeMiddlewareHeaders($result);
			$this->sendHttpResponse($result);
			exit;
		}

		$response = $this->runAction(fn() => Router::toResponse($this->request, $result));

		$this->mergeMiddlewareHeaders($response);

		// Không giữ tệp trong bộ đệm: tệp lớn sẽ hết bộ nhớ.
		if ($response instanceof BinaryFileResponse || $response instanceof StreamedResponse) {
			$this->discardOutput();
		}

		// Chỉ gửi một Cache-Control: giá trị mặc định của Laravel nhường cho giá trị WordPress đã đặt, vd: ở admin-ajax.php.
		if (preg_grep('/^cache-control:/i', headers_list())) {
			$this->hasDefaultCacheControl($response) ? $response->headers->remove('Cache-Control') : header_remove('Cache-Control');
		}

		$this->sendResponseAndExit($response);
	}

	/**
	 * Cache-Control này do Laravel tự đặt, không phải do action khai báo.
	 */
	protected function hasDefaultCacheControl(Response $response): bool {
		return in_array($response->headers->get('Cache-Control'), ['no-cache, private', 'private, must-revalidate', 'public'], true);
	}

	/**
	 * Giá trị mà action của REST API trả về. Mảng, model, \WP_REST_Response, \WP_Error: WordPress tự xử lý.
	 * Response của Laravel, API Resource và view → giữ đúng mã trạng thái, header, cookie và nội dung.
	 */
	protected function restResult($result) {
		if ($result instanceof Responsable) {
			$result = $this->runAction(fn() => $result->toResponse($this->request));
		}
		elseif ($result instanceof Renderable) {
			$result = $this->runAction(fn() => Router::toResponse($this->request, $result));
		}

		if (!$result instanceof Response) {
			return $this->mergeMiddlewareHeadersIntoData($result);
		}

		$result->prepare($this->request);

		$isJson  = $result instanceof JsonResponse;
		$headers = array_map(fn($values) => implode(', ', $values), $result->headers->allPreserveCaseWithoutCookies());

		// Giá trị mặc định của Laravel: để WordPress tự đặt.
		unset($headers['Date']);
		if ($this->hasDefaultCacheControl($result)) {
			unset($headers['Cache-Control']);
		}
		if ($isJson && ($headers['Content-Type'] ?? '') === 'application/json') {
			unset($headers['Content-Type']);
		}

		foreach ($result->headers->getCookies() as $cookie) {
			header('Set-Cookie: ' . $cookie, false);
		}

		$rest = new \WP_REST_Response($isJson ? $result->getData() : null, $result->getStatusCode(), $headers);

		$this->mergeMiddlewareHeaders($rest, (string)$result->getContent());

		if ($isJson) {
			return $rest;
		}

		return $this->serveRestContent($rest, function() use ($result) {
			if ($result instanceof BinaryFileResponse || $result instanceof StreamedResponse) {
				$this->discardOutput();
			}

			$result->sendContent();
		});
	}

	/**
	 * $result có phải một Response hoàn chỉnh (chuyển trang, JSON, tải tệp...) không.
	 */
	protected function isReturnedResponse($result): bool {
		return $result instanceof Response || $result instanceof Responsable || $result instanceof \WP_HTTP_Response;
	}

	/**
	 * HTML của view hoặc chuỗi mà action trả về, null = giá trị khác.
	 */
	protected function returnedHtml($result): ?string {
		return match (true) {
			is_string($result)             => $result,
			$result instanceof Renderable  => $result->render(),
			$result instanceof HtmlString  => $result->toHtml(),
			default                        => null,
		};
	}

	protected function sendResponseAndExit(Response $response): never {
		if ($this->runningInternalRestRequest) {
			throw $this->responseException($response);
		}

		$this->sendHttpResponse($response);
		exit;
	}

	/**
	 * Exception có method render() (giống Laravel), hoặc null nếu không có.
	 *
	 * - Lỗi trong view Blade được bọc bằng ViewException → lấy lỗi gốc.
	 * - Cron và dòng lệnh không có trang nào để hiện → null, để lỗi được ném lại và ghi log như bình thường.
	 */
	protected function renderableException(\Throwable $e): ?\Throwable {
		if (PHP_SAPI === 'cli' || (function_exists('wp_doing_cron') && wp_doing_cron())) {
			return null;
		}

		while ($e instanceof ViewException) {
			$e = $e->getPrevious();
		}

		return $e !== null && method_exists($e, 'render') ? $e : null;
	}

	/**
	 * Trả response cho exception bằng Handler của plugin (App\Widen\Exceptions\Handler).
	 *
	 * Gọi trực tiếp thay vì ném lại, vì:
	 * - app.debug = false: plugin không đăng ký handler toàn cục (tránh ảnh hưởng website),
	 *   exception thông thường (422, 403, 404) sẽ thành Fatal error.
	 * - app.debug = true: khối catch bên ngoài có thể nuốt exception trước khi tới handler toàn cục.
	 */
	protected function renderByPluginHandler(\Throwable $e, bool $report = true): never {
		$handler = $this->pluginExceptionHandler();

		if ($handler === null) {
			throw $e;
		}

		$this->dropMiddlewareCacheHeaders();

		if ($report) {
			// Lỗi 4xx là kết quả bình thường của route (sai dữ liệu, thiếu quyền...), không phải sự cố.
			if (ExceptionHandler::statusCodeOf($e) >= 500) {
				$this->reportToLaravel($e);
			}

			$handler->report($e);
		}

		$handler->render($e);
		exit;
	}

	/**
	 * Ghi log lỗi của route mà không dừng request.
	 */
	protected function reportException(\Throwable $e): void {
		$this->reportToLaravel($e);
		$this->pluginExceptionHandler()?->report($e);
	}

	/**
	 * Báo lỗi cho Exception Handler của Laravel: log của plugin, reportable(), Telescope, Sentry...
	 */
	protected function reportToLaravel(\Throwable $e): void {
		// Plugin khác có thể đã chạy từ lúc action bắt đầu.
		$this->bindContainerContext();

		$this->pluginExceptionHandler()?->reportToLaravel($e);
	}

	protected function pluginExceptionHandler() {
		$handler = $this->funcs->_getRootNamespace() . '\\App\\Widen\\Exceptions\\Handler';

		return is_callable([$handler, 'instance']) ? $handler::instance() : null;
	}

	/**
	 * terminate() của middleware chạy sau khi trang đã gửi xong, như Laravel.
	 */
	protected function rememberTerminableMiddleware(object $middleware, $request): void {
		$this->funcs->_getWPSP()?->rememberTerminable($middleware, $request);
	}

	/**
	 * Kiểm tra quyền và dữ liệu của FormRequest. Bản CORE: container của Laravel tự làm khi tạo FormRequest.
	 */
	protected function validateFormRequest($request): void {}

	/**
	 * Route::current(), Route::currentRouteName(), Route::is() đọc từ Router chứ không đọc từ request.
	 */
	protected function setRouterCurrentRoute(RouteData $route): void {
		$router = $this->funcs->_getApplication('router');
		(function() use ($route) { $this->current = $route; })->call($router);
	}

	/**
	 * Action của request REST nội bộ: để exception tới Apis::runRestRequest(), không render rồi exit.
	 */
	protected function runInternalAction(\Closure $action) {
		try {
			return $action();
		}
		catch (HttpResponseException $e) {
			// abort($response): như khi action trả về chính response đó.
			return $e->getResponse();
		}
		catch (\Throwable $e) {
			if (($this->getResponseStatusCode($e) ?? 500) >= 500) {
				$this->reportToLaravel($e);
			}

			throw $e;
		}
	}

	/**
	 * Gửi trang lỗi của exception mà action ném ra rồi dừng. Trở về bình thường = không có trang lỗi riêng, nơi gọi ném lại.
	 */
	protected function renderActionException(\Throwable $e): void {
		if ($e instanceof HttpResponseException) {
			// abort($response), throw new HttpResponseException($response).
			$this->mergeMiddlewareHeaders($e->getResponse());
			$this->sendResponseAndExit($e->getResponse());
		}

		if (
			$e instanceof ValidationException
			|| $e instanceof HttpExceptionInterface
			|| $e instanceof ModelNotFoundException
			|| $e instanceof AuthorizationException
			|| $e instanceof AuthenticationException
		) {
			$this->renderByPluginHandler($e);
		}

		// Exception tự có trang lỗi riêng, vd: các class trong App\Exceptions của plugin.
		$renderable = $this->renderableException($e);

		if ($renderable !== null) {
			$this->renderByPluginHandler($renderable);
		}
	}

	/**
	 * Middleware ném exception: ghi nhớ làm lý do chặn route, hoặc ném lại nếu là lỗi thật.
	 *
	 * Không dừng request tại đây, vì middleware của nhiều route (menu, widget...) chạy trên mọi trang;
	 * trang lỗi chỉ gửi khi route được truy cập.
	 */
	protected function blockByException(\Throwable $e, $request): void {
		if ($e instanceof HttpResponseException) {
			$this->rememberBlockedMiddlewareResponse($request, $e->getResponse());
			return;
		}

		$e      = ExceptionHandler::prepareException($e);
		$status = $this->blockingExceptionStatus($e);

		if ($status === null) {
			$this->reportToLaravel($e);
			throw $e;
		}

		// Trang lỗi có thể không bao giờ được gửi → lỗi 5xx phải ghi log ngay.
		if ($status >= 500 && !$e instanceof HttpExceptionInterface) {
			$this->reportException($e);
		}

		$this->rememberBlockedMiddlewareResponse($request, $e);
	}

	/**
	 * Mã lỗi khi exception ném trong middleware nghĩa là "chặn route này", hoặc null nếu là lỗi thật (phải ném lại).
	 */
	protected function blockingExceptionStatus(\Throwable $e): ?int {
		$isBlocking = $e instanceof HttpExceptionInterface
			|| $e instanceof AuthenticationException
			|| $e instanceof AuthorizationException
			|| $e instanceof ModelNotFoundException
			|| $e instanceof OriginMismatchException
			|| $e instanceof TokenMismatchException
			|| $e instanceof ValidationException
			|| $this->renderableException($e) === $e;

		return $isBlocking ? ExceptionHandler::statusCodeOf($e) : null;
	}

	/*
	 * ---------------------------------------------------------------------
	 * Chỉ có ở bản CORE
	 * ---------------------------------------------------------------------
	 */

	/**
	 * "php artisan down" chặn trang, REST và Ajax của plugin. Trang quản trị và các hook vẫn chạy.
	 */
	protected function maintenanceMiddleware($route): array {
		$isPublic = $this instanceof Apis || $this instanceof Ajaxs || $this instanceof FrontPages || $this instanceof RewriteFrontPages;

		return $isPublic && $route instanceof RouteData && !in_array($route->method, static::HOOK_METHODS, true) ? [PreventRequestsDuringMaintenance::class] : [];
	}

	/**
	 * Middleware dạng class, viết theo kiểu WPSP hoặc kiểu Laravel:
	 *
	 * - EditorCapability::class / [EditorCapability::class, 'method']
	 * - [SanctumMiddleware::class, 'abilities:create:posts,edit:posts']
	 *       → middleware đọc ở $args['abilities'] = ['create:posts', 'edit:posts']
	 * - RoleMiddleware::class . ':editor,author' / RoleMiddleware::using('editor')
	 *       → handle($request, $next, 'editor', 'author')
	 * - 'auth:sanctum', 'signed', 'role:editor'
	 *       → tên ngắn có sẵn của Laravel, hoặc đăng ký bằng Route::aliasMiddleware() trong AppServiceProvider::boot()
	 *
	 * Viết sai (tên không tồn tại, thiếu method, middleware không nhận tham số) → chặn route và báo lỗi, không lặng lẽ
	 * bỏ phần viết sai: khi đó route trông như đã được bảo vệ nhưng thật ra không.
	 */
	protected function classMiddlewareLeaf(string $name, $method, array $args): array {
		$invalid = fn(string $message) => ['type' => 'invalid', 'message' => $message];

		[$class, $params] = array_pad(explode(':', ltrim($name, '\\'), 2), 2, null);

		if (!class_exists($class)) {
			$target = $this->middlewareAlias($class);

			if ($target === null) {
				return $invalid("Route middleware [$name] is not defined.");
			}

			if ($target instanceof \Closure) {
				return ['type' => 'closure', 'closure' => $target, 'args' => $args];
			}

			// Tên ngắn có thể trỏ tới 'Class:tham số'.
			[$class, $params] = array_pad(explode(':', $target . ($params === null ? '' : ':' . $params), 2), 2, null);

			if (!class_exists($class)) {
				return $invalid("Class [$class] of route middleware [$name] does not exist.");
			}
		}

		$params = ($params === null || $params === '') ? [] : explode(',', $params);

		// Phần tử thứ hai không phải method: 'tên:giá trị,giá trị' → $args['tên'].
		$argument = null;

		if (!is_string($method) || !method_exists($class, $method)) {
			if (!is_string($method) || !preg_match('/^([A-Za-z_]\w*):(.+)$/s', $method, $matches) || !method_exists($class, 'handle')) {
				return $invalid(sprintf('Middleware [%s] has no method [%s].', $class, is_string($method) ? $method : get_debug_type($method)));
			}

			$args[$matches[1]] = array_map('trim', explode(',', $matches[2]));

			$argument = $method;
			$method   = 'handle';
		}

		$takesArgs = $this->middlewareTakesArgs($class, $method);

		if ($argument !== null && !$takesArgs) {
			return $invalid("Middleware [$class] cannot receive [$argument]: $method() must declare an \$args parameter.");
		}

		if ($params && $takesArgs && !(new \ReflectionMethod($class, $method))->isVariadic()) {
			return $invalid("Middleware [$class] cannot receive [" . implode(',', $params) . "]: $method() must declare ...\$parameters after \$args.");
		}

		return ['type' => 'class', 'class' => $class, 'method' => $method, 'args' => $args, 'params' => $params];
	}

	/**
	 * Class (hoặc Closure) của một tên ngắn middleware, vd: 'auth', 'signed', 'role'. Không có → null.
	 */
	protected function middlewareAlias(string $name) {
		$app = $this->currentApp();

		// HTTP Kernel đưa các tên ngắn có sẵn của Laravel vào Router khi được tạo.
		$app->make(\Illuminate\Contracts\Http\Kernel::class);

		return $app->make('router')->getMiddleware()[$name] ?? null;
	}

	/**
	 * Middleware viết theo kiểu WPSP: có tham số $args (route, wpRestRequest, block hiện tại...).
	 */
	protected function middlewareTakesArgs($class, string $method): bool {
		foreach ((new \ReflectionMethod($class, $method))->getParameters() as $parameter) {
			if ($parameter->getName() === 'args' && !$parameter->isVariadic()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hai tham số đầu đặt tên khác $request, $next (vd: handle($req, Closure $n)) thì không truyền theo tên được.
	 */
	protected function middlewareIsPositional($class, string $method): bool {
		foreach (array_slice((new \ReflectionMethod($class, $method))->getParameters(), 0, 2) as $parameter) {
			if ($parameter->isOptional() || in_array($parameter->getName(), ['request', 'next'], true)) {
				continue;
			}

			$type = $parameter->getType();

			if (!$type instanceof \ReflectionNamedType || $type->isBuiltin() || $type->getName() === \Closure::class) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Gọi middleware dạng class.
	 *
	 * - Kiểu WPSP: handle($request, $next, $args = [], ...$parameters), DI theo tên tham số.
	 * - Kiểu Laravel: handle($request, $next, ...$parameters). Không truyền $args, vì mảng này sẽ rơi vào $parameters.
	 */
	protected function callMiddleware(array $callback, $request, \Closure $next, array $args, array $params) {
		$takesArgs = $this->middlewareTakesArgs(...$callback);

		if ($callback[0] instanceof HandlePrecognitiveRequests && ($args['route'] ?? null) instanceof RouteData) {
			$this->requestStash($request, $this->precognitionKey($args['route']), $request->isAttemptingPrecognition());
		}

		if (!$takesArgs && ($params || $this->middlewareIsPositional(...$callback))) {
			return $callback($request, $next, ...$params);
		}

		$named = ['request' => $request, 'next' => $next] + ($takesArgs ? ['args' => $args] : []);

		return $this->callWithContainer($callback, array_merge($named, $params));
	}

	/**
	 * Middleware khai báo sai → ghi log và chặn route với mã 500. Message chỉ hiện khi bật debug.
	 *
	 * Không ném exception: middleware của nhiều route (menu, widget...) chạy trên mọi trang, một route viết sai sẽ làm hỏng cả website.
	 */
	protected function blockInvalidMiddleware(string $message, $request): bool {
		$e = new \InvalidArgumentException($message);

		$this->reportException($e);
		$this->rememberBlockedMiddlewareResponse($request, new HttpException(500, $this->funcs->_config('app.debug') ? $message : 'Internal Server Error.', $e));

		return false;
	}

	/**
	 * Các instance RateLimiter có thể đang giữ named limiter, theo thứ tự ưu tiên,
	 * không trùng nhau (xem throttleRateLimiter()). Lỗi resolve ở nguồn nào thì bỏ qua nguồn đó.
	 *
	 * @return \Illuminate\Cache\RateLimiter[]
	 */
	protected function rateLimiterCandidates(): array {
		$app        = $this->currentApp();
		$candidates = [];

		$add = function($limiter) use (&$candidates) {
			if ($limiter instanceof \Illuminate\Cache\RateLimiter && !in_array($limiter, $candidates, true)) {
				$candidates[] = $limiter;
			}
		};

		try {
			$add($app->make(\Illuminate\Cache\RateLimiter::class));
		}
		catch (\Throwable $e) {
		}

		try {
			if ($app->bound('rate.limiter')) {
				$add($app->make('rate.limiter'));
			}
		}
		catch (\Throwable $e) {
		}

		$rootNamespace = (is_object($this->funcs) && method_exists($this->funcs, '_getRootNamespace'))
			? $this->funcs->_getRootNamespace()
			: null;

		$facades = array_filter([
			$rootNamespace ? $rootNamespace . '\\App\\Widen\\Support\\Facades\\RateLimiter' : null,
			\Illuminate\Support\Facades\RateLimiter::class,
		]);

		foreach ($facades as $facade) {
			try {
				if (class_exists($facade) && method_exists($facade, 'getFacadeRoot')) {
					$add($facade::getFacadeRoot());
				}
			}
			catch (\Throwable $e) {
			}
		}

		return $candidates;
	}

	/**
	 * Eloquent model binding cho 1 param.
	 *
	 * - Có giá trị (đọc theo cùng thứ tự với các tham số khác, xem routeInput()): $model->resolveRouteBinding() như Laravel.
	 *   Mặc định tìm theo khóa chính; model đổi cột bằng getRouteKeyName() / #[RouteKey('slug')] hoặc tự viết resolveRouteBinding().
	 *   Không tìm thấy → do_action('{app}_model_not_found') rồi dừng với mã 404.
	 *   Lỗi khác khi truy vấn → ghi log rồi dừng với mã 500.
	 *   $abort = false: chỉ ném exception (xem resolveBoundParam()).
	 * - Không có ID, param có default: thử findOrFail(default),
	 *   lỗi thì dùng chính default.
	 * - Không có ID, không default: null.
	 *
	 * @return mixed Model instance, giá trị default, hoặc null.
	 */
	protected function resolveModelBinding(string $className, \ReflectionParameter $param, array $sources, bool $abort = true) {
		unset($sources['attributes']);
		$modelId = $this->routeInput($sources, $param->getName())[1];

		// Nếu có ID → binding. Nhớ theo request: 'can:' middleware và action dùng chung
		// 1 lần query (middleware bind trước, getCallParams() bind lại ngay sau đó).
		// "0" cũng là một giá trị như Laravel: "/posts/0" → 404, không phải gọi action với null.
		if (!empty($modelId) || is_numeric($modelId)) {
			$request = $this->resolveCurrentRequest();
			$memoKey = '_' . $this->hookPrefix() . '_model.' . $className . '#' . (is_scalar($modelId) ? $modelId : md5(serialize($modelId)));

			if (($cached = $this->requestStash($request, $memoKey)) !== null) {
				return $cached;
			}

			try {
				// Luôn so sánh dạng chuỗi như Laravel: body JSON gửi số 0 thì MySQL coi mọi slug không bắt đầu bằng số là bằng nhau.
				// "?id[]=1" không phải giá trị của một route.
				$model = is_scalar($modelId) ? $this->containerMake($className)->resolveRouteBinding((string)$modelId) : null;

				if ($model === null) {
					throw (new ModelNotFoundException)->setModel($className, is_scalar($modelId) ? [$modelId] : []);
				}

				return $this->requestStash($request, $memoKey, $model);
			}
			catch (ModelNotFoundException $exception) {
				// Nơi nghe action dưới đây thường gửi trang lỗi rồi exit.
				if ($this->runningInternalRestRequest || !$abort) {
					throw $exception;
				}

				do_action($this->hookPrefix() . '_model_not_found', $className, $modelId, $exception);

				// Message chứa id lấy từ URL: abortWithStatus() escape khi in ra trang HTML, trả JSON cho AJAX / REST.
				$this->abortWithStatus($exception->getMessage(), 404, '404 - Not Found');
			}
			catch (\Exception $exception) {
				// Lỗi khác (vd: QueryException) không phải "không tìm thấy", message có thể chứa câu SQL, tên máy chủ, tên database:
				// không chạy "_model_not_found" vì nơi nghe action này in message ra trang, chỉ ghi log.
				$this->reportException($exception);

				if (!$abort) {
					throw $this->makeDenialException(500, $this->safeErrorMessage($exception));
				}

				$this->abortWithStatus($this->safeErrorMessage($exception), 500, '500 - Internal Server Error');
			}
		}

		// Không có id nhưng param optional → default / null
		if ($param->isDefaultValueAvailable()) {
			$defaultValue = $param->getDefaultValue();
			try {
				return $className::query()->findOrFail($defaultValue);
			}
			catch (\Exception $e) {
				return $defaultValue;
			}
		}

		return null;
	}

}

<?php

namespace WPSPCORE\App\Routes;

use WPSPCORE\BaseInstances;

class RouteManager extends BaseInstances {

	/**
	 * Danh sách toàn bộ route đã được tạo.
	 * Mỗi phần tử là một đối tượng RouteData.
	 */
	private $routes       = [];
	private $routeByTypes = [];

	public $matchedRoutes 			= [];
	public ?RouteData $currentRoute = null;

	/**
	 * Stack chứa các group attributes (prefix, name, middlewares)\
	 * được push/pop trong quá trình xử lý group().
	 *
	 * Cơ chế:
	 * - Mỗi lần vào group(), push attributes
	 * - Khi thoát group(), pop attributes
	 * - Dồn tất cả attributes của các group lại cho route con
	 */
	private $groupStack = [];

	/**
	 * Closure đã được add vào hook bởi các route action / filter của plugin này.
	 * [hook][priority][callbackKey] => Closure[]
	 * Dùng cho Route::remove_action() / remove_filter() (xem HookRunnerTrait::remove_hook()).
	 */
	private $hookCallbacks = [];

	/**
	 * Push một group attribute mới vào stack.
	 *
	 * Ví dụ:
	 *   Route::prefix('api')->middleware(...)->group(...)
	 *
	 * → groupStack sẽ lưu:
	 *   [
	 *       'prefix' => 'api',
	 *       'name' => ...,
	 *       'middlewares' => [...],
	 *   ]
	 */
	public function pushGroupAttributes($attrs) {

		// Chuẩn hóa giá trị để đảm bảo đủ key prefix/name/middlewares
		$attrs = [
			'prefix'      => $attrs['prefix'] ?? '',
			'name'        => $attrs['name'] ?? '',
			'middlewares' => $attrs['middlewares'] ?? [],
			'namespace'   => $attrs['namespace'] ?? null,
			'version'     => $attrs['version'] ?? null,
		];

		// Push vào stack
		$this->groupStack[] = $attrs;
	}

	/**
	 * Pop group attribute cuối cùng khỏi stack.
	 * Gọi khi kết thúc một group().
	 */
	public function popGroupAttributes() {
		array_pop($this->groupStack);
	}

	/**
	 * Lấy toàn bộ prefix, name, middleware đã merge từ tất cả group cha.\
	 * Cơ chế: group cha luôn bao group con.
	 *
	 * Kết quả hợp nhất có dạng:
	 * [
	 *     'prefix' => 'api/v1/',
	 *     'name' => 'admin.user.',
	 *     'middlewares' => [...],
	 * ]
	 */
	public function currentGroupAttributes($type = null) {
		// Khởi tạo giá trị trống
		$merged = [
			'prefix'      => '',
			'name'        => '',
			'middlewares' => [],
			'namespace'   => $type !== 'Apis' ? ($this->funcs->_getRootNamespace() ?? null) : null,
			'version'     => null,
		];

		// Lần lượt merge từ group bên ngoài → group vào trong
		foreach ($this->groupStack as $g) {

			/**
			 * Merge prefix:
			 * - loại bỏ slash thừa
			 * - ghép prefix chính xác
			 * * Phần này được loại bỏ vì prefix cho phép tùy chỉnh seperator.\
			 * Thay bằng code phía dưới.
			 */
//			if (!empty($g['prefix'])) {
//
//				$prefix = rtrim($g['prefix'], '/');
//
//				if ($prefix !== '') {
//					// Ghép prefix cha + prefix con
//					$merged['prefix'] =
//						rtrim($merged['prefix'], '/') . '/' . ltrim($prefix, '/');
//
//					// Chuẩn hóa: bỏ slash đầu/cuối
//					$merged['prefix'] = trim($merged['prefix'], '/\\');
//
//					// Nếu có prefix → thêm slash cho đúng chuẩn
//					if ($merged['prefix'] !== '') {
//						$merged['prefix'] .= '/';
//					}
//				}
//			}

			if (($g['prefix'] ?? '') !== '') {
				// Prefix đã được chuẩn hoá (kèm separator) từ BaseRoute::prefix()
				$merged['prefix'] .= $g['prefix'];
			}

			/**
			 * Merge route name prefix
			 * Ví dụ:
			 *   group cha: admin.
			 *   group con: user.
			 *   → admin.user.
			 */
			if (!empty($g['name'])) {
				$merged['name'] .= $g['name'];
			}

			/**
			 * Merge middleware (stack)
			 */
			if (!empty($g['middlewares'])) {
				$merged['middlewares'] = array_merge(
					$merged['middlewares'],
					$g['middlewares']
				);
			}

			/**
			 * Merge namespace (override).
			 */
			if (!empty($g['namespace'])) {
				$merged['namespace'] = $g['namespace'];
			}

			/**
			 * Merge version (override).
			 */
			if (!empty($g['version'])) {
				$merged['version'] = $g['version'];
			}
		}

		// Đảm bảo prefix phải kết thúc bằng '/'
		// Bỏ đoạn này vì prefix sẽ cho tùy chỉnh dấu phân cách.
//		if ($merged['prefix'] !== '' && substr($merged['prefix'], -1) !== '/') {
//			$merged['prefix'] .= '/';
//		}

		return $merged;
	}

	/**
	 * Lưu một route vào danh sách tất cả routes.\
	 * Route được truyền vào là những đối tượng RouteData đã hoàn chỉnh.
	 */
	public function addRoute(RouteData $route) {
		$this->routes[] = $route;
		$this->routeByTypes[$route->type][] = $route;
	}

	/**
	 * Bỏ một route đã lưu, khi chưa chạy route đó (xem RouteData::__call()).
	 */
	public function removeRoute(RouteData $route) {
		$keep = fn($item) => $item !== $route;

		$this->routes                     = array_values(array_filter($this->routes, $keep));
		$this->routeByTypes[$route->type] = array_values(array_filter($this->routeByTypes[$route->type] ?? [], $keep));
	}

	/**
	 * Lấy toàn bộ route đã tạo.
	 */
	public function all() {
		return $this->routes;
//		return array_map(function($route) {
//			unset($route->funcs);
//			return $route;
//		}, $this->routes);
	}

	/**
	 * Thực thi một route đã được xác định.
	 *
	 * @param ?RouteData $routeItem Đối tượng chứa thông tin về route cần thực thi, bao gồm loại route, phương thức,
	 *                          và các thông tin khác liên quan đến route như tên, middlewares, callback, v.v.
	 *
	 * @return void
	 */
	public function executeRoute($routeItem) {
		$routeItem->markExecuted();

		$type          = $routeItem->type;
		$route         = $routeItem->route;
//		$parentRoute   = '\\' . trim($routeItem->parentRoute, '\\');
		$method        = $routeItem->method;
		$path          = $routeItem->path;
		$pathRegex     = $routeItem->pathRegex;
		$fullPath      = $routeItem->fullPath;
		$fullPathRegex = $routeItem->fullPathRegex;
//		$callback      = $routeItem->callback;
//		$args          = $routeItem->args;
//		$name          = $routeItem->name;
//		$middlewares   = $routeItem->middlewares;

		// Measure key cho Laravel Debugbar.
		$measureKey = $type . '|' . $method . '|' . $fullPath;

		/**
		 * Nếu route là Actions hoặc Filters thì method sẽ là "action" và "filter".\
		 * Như thế sẽ chạy vào hook() thay vì execute() => Sai\
		 * Vì vậy cần phải lọc điều kiện "type" để loại trừ việc Actions và Filter chạy hook().\
		 * Actions và Filters cần phải chạy phương thức execute() tương tự các route khác.
		 */
		if ($type !== 'Actions' && $type !== 'Filters' && ($method == 'action' || $method == 'filter')) {
			$route::instance()->hook($routeItem);
		}
		elseif ($method == 'remove_action' || $method == 'remove_filter') {
			$route::instance()->remove_hook($routeItem);
		}
		else {
			// Set "currentRoute" là route đang truy cập thực sự qua URL.
			if (in_array($type, ['AdminPages', 'Apis', 'Ajaxs', 'FrontPages', 'RewriteFrontPages'])) {
				$requestPath = $this->request->getRequestUri();
				$requestMethod = $this->request->method();

				if (
					($requestMethod == strtoupper($method) || ($requestMethod == 'HEAD' && $method == 'get')) // HEAD dùng chung route GET.
					&& (
						(
						in_array($type, ['AdminPages', 'FrontPages', 'RewriteFrontPages'])
							? $this->funcs->_matchRoutePath($fullPath, $requestPath, $type === 'AdminPages')
							// Apis / Ajaxs có URL riêng (wp-json, admin-ajax) → giữ cách khớp cũ.
							: ($this->funcs->_pregMatch('/' . $this->funcs->_regexPath($fullPath) . '$/iu', $requestPath)
								|| $this->funcs->_pregMatch('/' . $this->funcs->_regexPath($fullPath) . '/iu', $requestPath)
								|| $this->funcs->_pregMatch('/' . $fullPath . '/iu', $requestPath)
								|| $this->funcs->_pregMatch($fullPathRegex, $requestPath))
					)
					)
				) {
					// Add route vào route matches để phục vụ cho Laravel Debugbar.
					$this->addMatchedRoute($routeItem);

					do_action($this->funcs->_getAppShortName() . '_add_matched_route', $routeItem, $measureKey);
				}
			}

			// Các loại còn lại cần class có method init(). Bỏ qua kèm thông báo,
			// thay vì lỗi "Cannot use object of type Closure as array" làm sập trang.
			if ($routeItem->callback instanceof \Closure && !in_array($type, ['Actions', 'Filters', 'Ajaxs', 'Apis'], true)) {
				_doing_it_wrong('Route::' . $method, 'Route ' . $type . ' [' . $fullPath . '] does not support closures. Use [YourClass::class, \'index\'] instead.', '');
				return;
			}

			// Chạy route.
			$route::instance()->execute($routeItem);

			do_action($this->funcs->_getAppShortName() . '_after_execute_route', $routeItem, $measureKey);
		}
	}

	/**
	 * Chạy tất cả các route đã tạo.
	 */
	public function executeAllRoutes($excludeTypes = []) {
		foreach ($this->routes as $routeItem) {
			if (in_array($routeItem->type, $excludeTypes)) continue;
			$this->executeRoute($routeItem);
		}
	}

	/**
	 * Thực thi các route dựa trên các loại được cung cấp.
	 *
	 * @param array $types Danh sách các loại route cần thực thi.
	 *
	 * @return void
	 */
	public function executeRouteByTypes($types = []) {
		foreach ($types as $type) {
			if (empty($this->routeByTypes[$type])) continue;
			foreach ($this->routeByTypes[$type] as $routeItem) {
				$this->executeRoute($routeItem);
			}
		}
	}

	/*
	 *
	 */

	/**
	 * Add route vào route matches để phục vụ cho Laravel Debugbar.
	 *
	 * @param RouteData|null $route
	 *
	 * @return void
	 */
	public function addMatchedRoute(?RouteData $route) {
		$key = md5(
			$route->type . '|' .
			$route->method . '|' .
			$route->fullPath . '|' .
			$route->name
		);

//		$this->matchedRoutes[]     = $route;
		$this->matchedRoutes[$key] = $route;
		$this->currentRoute        = $route;
	}

	/**
	 * Xóa danh sách route đã khớp và đặt lại route hiện tại.
	 *
	 * @return void
	 */
	public function clearMatchedRoutes() {
		$this->matchedRoutes = [];
		$this->currentRoute  = null;
	}

	/**
	 * Lấy route hiện tại đang được xử lý.
	 *
	 * @return RouteData|null Route hiện tại hoặc null nếu chưa có route nào được xác định.
	 */
	public function currentRoute(): ?RouteData {
		return $this->currentRoute;
	}

	/**
	 * Lấy danh sách các route đã được khớp.
	 *
	 * @return array Danh sách route đã khớp, được đánh lại chỉ mục.
	 */
	public function matchedRoutes() {
//		return $this->matchedRoutes;
		return array_values($this->matchedRoutes);
	}

	/*
	 * Hook callbacks (phục vụ remove_action / remove_filter)
	 */

	/**
	 * Ghi nhớ closure đã add vào hook cho callback khai báo ở route.
	 *
	 * @param string          $hook
	 * @param int             $priority
	 * @param mixed           $routeCallback Callback khai báo ở route: [Class::class, 'method'] / Closure / string.
	 * @param callable        $resolved      Callable thực sự đã add_action() / add_filter().
	 */
	public function rememberHookCallback($hook, $priority, $routeCallback, $resolved) {
		$this->hookCallbacks[$hook][(int)$priority][$this->hookCallbackKey($routeCallback)][] = $resolved;
	}

	/**
	 * Lấy (và xoá khỏi registry) các closure đã add cho callback khai báo ở route.
	 *
	 * @return callable[]
	 */
	public function pullHookCallbacks($hook, $priority, $routeCallback) {
		$priority = (int)$priority;
		$key      = $this->hookCallbackKey($routeCallback);
		$found    = $this->hookCallbacks[$hook][$priority][$key] ?? [];

		unset($this->hookCallbacks[$hook][$priority][$key]);

		return $found;
	}

	/**
	 * Khoá so khớp callback: "Class::method", tên function, hoặc id của Closure / object.
	 */
	protected function hookCallbackKey($callback) {
		if (is_array($callback) && isset($callback[0])) {
			$class = is_object($callback[0]) ? get_class($callback[0]) : ltrim((string)$callback[0], '\\');
			return $class . '::' . ($callback[1] ?? '');
		}

		if (is_string($callback)) {
			return ltrim($callback, '\\');
		}

		if (is_object($callback)) {
			return 'object#' . spl_object_id($callback);
		}

		return md5(serialize($callback));
	}

}
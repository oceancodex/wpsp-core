<?php

namespace WPSPCORE\App\Routes\RewriteFrontPages;

use WPSPCORE\App\Routes\BaseRoute;

/**
 * @method static $this get(string $path, callable|array $callback, array $args = [])
 * @method static $this post(string $path, callable|array $callback, array $args = [])
 * @method static $this put(string $path, callable|array $callback, array $args = [])
 * @method static $this patch(string $path, callable|array $callback, array $args = [])
 * @method static $this delete(string $path, callable|array $callback, array $args = [])
 * @method static $this options(string $path, callable|array $callback, array $args = [])
 * @method static $this head(string $path, callable|array $callback, array $args = [])
 */
class RewriteFrontPages extends BaseRoute {

	public function beforeConstruct() {}

	/**
	 * Xử lý route đã được đăng ký thông qua Route Manager.\
	 * RouteManager::executeAllRoutes()
	 */
	public function execute($route) {
		$requestPath = $this->request->getRequestUri();

		$path          = $route->path;
		$pathRegex     = $route->pathRegex;
		$fullPath      = $route->fullPath;
		$fullPathRegex = $route->fullPathRegex;
		$method        = $route->method;
		$callback      = $route->callback;
		$middlewares   = $route->middlewares;

		/**
		 * Tách điều kiện "đúng method + đúng path" ra khỏi điều kiện middleware
		 * để biết chắc route này đang được truy cập khi middleware chặn.
		 * Thứ tự đánh giá giữ nguyên như cũ: middleware chỉ chạy khi path khớp.
		 */
		$requestMethod  = $this->request->method();
		$isCurrentRoute = ($requestMethod == strtoupper($method) || ($requestMethod == 'HEAD' && $method == 'get')) // HEAD dùng chung route GET.
			&& (
				$this->funcs->_matchRoutePath($fullPath, $requestPath, false)
			);

		if (!$isCurrentRoute) {
			return;
		}

		if (!$this->isPassedMiddleware($middlewares, $this->request, ['route' => $route])) {
			/**
			 * Middleware chặn bằng response riêng (vd: redirect('/login'),
			 * back()->withErrors(...)) → gửi đúng response đó.
			 * Policy từ chối kèm lý do (Response::deny('...')) → 403 kèm lý do đó.
			 * Không có cả hai → im lặng như cũ (WordPress xử lý tiếp).
			 */
			$this->rememberPolicyDenial($this->request);

			if ($this->sendBlockedMiddlewareResponse($this->request)) {
				exit;
			}
			return;
		}

		$constructParams = [
			$this->funcs->_getMainPath(),
			$this->funcs->_getRootNamespace(),
			$this->funcs->_getPrefixEnv(),
			[
				'path'              => $path,
				'path_regex'        => $pathRegex,
				'full_path'         => $fullPath,
				'full_path_regex'   => $fullPathRegex,
				'callback_function' => $callback[1] ?? null,
			],
		];

		/**
		 * Khi callback có method là "index", thì sẽ thay đổi method thành "init".\
		 * Mục đích sẽ gọi method "init" trong Base để khởi tạo Rewrite front page.
		 */
		$callback[1] = 'init';

		/**
		 * Vì thế, DI tại đây được triển khai với method "init".\
		 * Thành ra method "index" khi gọi trong "init" sẽ không có DI.\
		 * Cần phải truyền thêm "route" vào "extraParams" trong "constructParams"\
		 * để DI hoạt động được với method "index".
		 */
		$constructParams[3]['route'] = $route;

		/**
		 * Hợp nhất contructParams[3] (gọi là extraParams) với args được truyền từ route vào nhau.\
		 * Mục đích để callback Class có thể sử dụng được.
		 */
		$constructParams[3] = array_merge($constructParams[3], $route->args);

		/**
		 * Set route resolver.
		 */
		$this->setRouteResolver();

		/**
		 * Thực hiện các công việc với Callback.
		 * 1. Chuẩn bị callback.
		 * 2. Chuẩn bị parameters mà callback sử dụng.
		 * 3. Xử lý callback với parameters (DI).
		 * 4. Gọi callback.
		 */
		$callback   = $this->prepareRouteCallback($callback, $constructParams);
		$callParams = $this->getCallParams($path, $fullPath, $requestPath, $callback[0], $callback[1], ['route' => $route]);
		$this->resolveAndCall($callback, $callParams);
	}

}

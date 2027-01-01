<?php

namespace WPSPCORE\App\Routes\AdminPages;

use WPSPCORE\App\Routes\BaseRoute;

/**
 * $args = [
 * 'force_init',
 * 'force_init_priority',
 * 'force_init_is_submenu_page',
 * 'force_init_parent_slug',
 * 'force_init_page_title',
 * 'force_init_menu_title',
 * 'force_init_capability',
 * 'force_init_slug',
 * 'force_init_callback',
 * 'force_init_icon_url',
 * 'force_init_position'
 * ]
 *
 * @method static $this get(string $path, callable|array $callback, array $args = [])
 * @method static $this post(string $path, callable|array $callback, array $args = [])
 * @method static $this put(string $path, callable|array $callback, array $args = [])
 * @method static $this patch(string $path, callable|array $callback, array $args = [])
 * @method static $this delete(string $path, callable|array $callback, array $args = [])
 * @method static $this options(string $path, callable|array $callback, array $args = [])
 * @method static $this head(string $path, callable|array $callback, array $args = [])
 */
class AdminPages extends BaseRoute {

	public function beforeConstruct() {}

	/**
	 * Xử lý route đã được đăng ký thông qua Route Manager.\
	 * RouteManager::executeAllRoutes()
	 */
	public function execute($route) {
		$request  = $this->request;
		$method   = $route->method;
		$callback = $route->callback;

		// Không loại request muốn nhận JSON: jQuery và axios luôn gửi kèm header đó, kể cả khi mở trang hay gửi form của trang quản trị.
		if (!empty($callback) && is_admin() && !wp_doing_ajax() && !wp_doing_cron()) {
			if ($method == 'get') {
				$this->executeMethodGet($route);
			}
			elseif ($request->getMethod() !== 'GET' && $request->isMethod(strtoupper($method))) {
				$this->executeMethod($route);
			}
		}
	}

	/*
	 *
	 */

	public function executeMethod($route) {
		$request = $this->request;

		$path          = $route->path;
		$pathRegex     = $route->pathRegex;
		$fullPath      = $route->fullPath;
		$fullPathRegex = $route->fullPathRegex;
		$callback      = $route->callback;
		$middlewares   = $route->middlewares;


		$screenOptions = $request->get('wp_screen_options');
		if ($screenOptions) {
			return;
		}

		$requestPath = $request->getRequestUri();

		if (
			(
				(is_array($callback) || is_callable($callback))
				&&
				(isset($callback[1]) && $callback[1] !== 'index')
			)
			&&
			(
				($request->get('page') == $fullPath && $this->funcs->_matchRoutePath($fullPath, $requestPath))
				|| $this->funcs->_matchRoutePath($fullPath, $requestPath)
			)
		) {
			if ($this->isPassedMiddleware($middlewares, $request, ['route' => $route])) {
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
				$this->handleAdminActionResult($this->resolveAndCall($callback, $callParams));
			}
			else {
				/**
				 * Middleware chặn bằng response riêng (vd: redirect('/login'),
				 * back()->withErrors(...)) → gửi đúng response đó.
				 * Không có response riêng → 403 như cũ.
				 */
				if ($this->sendBlockedMiddlewareResponse($request)) {
					exit;
				}

				$this->redirectGuestToLogin();

				wp_die(
					'<h1>ERROR: 403 - Access denied</h1>' .
					'<p>You are not allowed to access this page.</p>' .
					$this->accessDeniedReasonHtml($request),
					'ERROR: 403 - Access denied',
					[
						'response'  => 403,
						'back_link' => true,
					]
				);
			}
		}
	}

	public function executeMethodGet($route) {
		$request     = $this->request;
		$requestPath = $request->getRequestUri();

		$method      = $route->method;
		$path        = $route->path;
		$fullPath    = $route->fullPath;
		$callback    = $route->callback;
		$middlewares = $route->middlewares;

		try {
			if (
				(is_array($callback) || is_callable($callback) || is_null($callback[1]))
				&& (
					!isset($callback[1])
					|| $callback[1] == 'index'
					|| (isset($route->args['force_init']) && $route->args['force_init'])
					|| $request->get('page') == $fullPath
					|| $this->funcs->_matchRoutePath($fullPath, $requestPath)
				)
			) {
				if ($this->isPassedMiddleware($middlewares, $request, ['route' => $route])) {
					$constructParams = [
						$this->funcs->_getMainPath(),
						$this->funcs->_getRootNamespace(),
						$this->funcs->_getPrefixEnv(),
						[
							'path'              => $path,
							'full_path'         => $fullPath,
							'callback_function' => $callback[1] ?? null,
						],
					];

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

					// Nếu method của callback không phải index, hoặc không force_init, đây không phải route khởi tạo admin page.
					if ((isset($callback[1]) && is_string($callback[1]) && $callback[1] !== 'index') && (!isset($route->args['force_init']))) {
						if (
							$request->get('page') == $fullPath
							|| $this->funcs->_matchRoutePath($fullPath, $requestPath)
						) {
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
							$this->handleAdminActionResult($this->resolveAndCall($callback, $callParams));
						}
					}

					// Ngược lại, đây chính là route khởi tạo admin page.
					else {
						/**
						 * Khi callback có method là "index", thay đổi method thành "init".\
						 * Mục đích sẽ gọi method "init" trong Base để khởi tạo Admin menu page.
						 */
						if (isset($callback[1]) && $callback[1] == 'index' || !isset($callback[1]) || isset($route->args['force_init'])) {
							$callback[1] = 'init';
						}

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
						$callback = $this->prepareRouteCallback($callback, $constructParams);

						/**
						 * Đang truy cập đúng trang này: kiểm tra controller middleware của action "index"
						 * (authorizeResource(), $this->middleware()->only('index')...) NGAY BÂY GIỜ.
						 * Action "index" chạy trong callback render của add_menu_page(), lúc header wp-admin
						 * đã in ra → wp_die() lúc đó chỉ hiện message bên trong giao diện wp-admin.
						 * Kiểm tra sớm ở đây → bị từ chối thì ra trang lỗi wp_die() đầy đủ.
						 */
						if (
							$request->get('page') == $fullPath
							|| $this->funcs->_matchRoutePath($fullPath, $requestPath)
						) {
							$this->authorizeRouteActionEarly($callback[0], $route);
						}

						$callParams = $this->getCallParams($path, $fullPath, $requestPath, $callback[0], $callback[1], ['route' => $route]);
						$this->resolveAndCall($callback, $callParams);
					}
				}
				elseif (
					$request->get('page') == $fullPath
					|| $this->funcs->_matchRoutePath($fullPath, $requestPath)
				) {
					/**
					 * Chỉ khi đang truy cập đúng trang này: middleware chặn bằng
					 * response riêng → gửi response đó, ngược lại 403 như cũ.
					 */
					if ($this->sendBlockedMiddlewareResponse($request)) {
						exit;
					}

					$this->redirectGuestToLogin();

					wp_die(
						'<h1>ERROR: 403 - Access denied</h1>' .
						'<p>You are not allowed to access this page.</p>' .
						$this->accessDeniedReasonHtml($request),
						'ERROR: 403 - Access denied',
						[
							'response'  => 403,
							'back_link' => true,
						]
					);
				}
			}
		}
		catch (\Exception $e) {
			// Đang mở đúng trang này: nuốt lỗi thì trang cha có cùng "page" vẫn hiện, như thể middleware đã cho qua.
			if ($request->get('page') == $fullPath || $this->funcs->_matchRoutePath($fullPath, $requestPath)) {
				throw $e;
			}

			// Trang khác trong menu: chỉ bỏ trang đó, không làm hỏng cả wp-admin.
			$this->reportException($e);
		}
	}


	/**
	 * Lý do bị từ chối (message của Policy / chẩn đoán Gate) — chỉ hiện khi WP_DEBUG.
	 */
	protected function accessDeniedReasonHtml($request): string {
		if (!(defined('WP_DEBUG') && WP_DEBUG)) {
			return '';
		}

		$reason = $this->lastAuthorizationMessage($request);

		return $reason ? '<p><strong>WP_DEBUG:</strong> <code>' . esc_html($reason) . '</code></p>' : '';
	}

}
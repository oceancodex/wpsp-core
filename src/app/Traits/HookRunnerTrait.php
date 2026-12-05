<?php

namespace WPSPCORE\App\Traits;

trait HookRunnerTrait {

	public function hooks() {
		$this->actions();
		$this->filters();
	}

	/*
	 *
	 */

	public function actions() {}

	public function filters() {}

	/*
	 *
	 */

	public function hook($route) {
		$method       = $route->method;
		$path         = $route->path;
		$fullPath     = $route->fullPath;
		$callback     = $route->callback;
		$middlewares  = $route->middlewares;
		$priority     = $route->args['priority'] ?? 10;
		$acceptedArgs = $route->args['accepted_args'] ?? 1;

		if (static::isPassedMiddleware($route->middlewares, $this->request, [
			'method'      => $method,
			'path'        => $path,
			'middlewares' => $middlewares,
			'route'       => $route,
		])) {
			$constructParams = [
				[
					'path'      => $path,
					'full_path' => $fullPath,
					'method'    => $method,
				],
			];
			$constructParams = array_merge([
				$this->mainPath,
				$this->rootNamespace,
				$this->prefixEnv,
			], $constructParams);

			$requestPath = $this->request->getRequestUri();
			$callback    = $this->prepareRouteCallback($callback, $constructParams);
			$callParams  = $this->getCallParams($path, $fullPath, $requestPath, $callback, $method, ['route' => $route]);
			$resolved    = $this->resolveCallback($callback, $callParams);
			if ($method == 'action') {
				add_action($path, $resolved, $priority, $acceptedArgs);
			}
			elseif ($method == 'filter') {
				add_filter($path, $resolved, $priority, $acceptedArgs);
			}

			// Ghi nhớ closure đã add để Route::remove_action() / remove_filter() gỡ được đúng callback này.
			$this->funcs->_getRouteManager()?->rememberHookCallback($path, $priority, $route->callback, $resolved);
		}
	}

	/**
	 * Gỡ callback khỏi hook: Route::remove_action('hook', $callback, ['priority' => 10]).
	 *
	 * Không thể tạo instance mới rồi remove_action(): WordPress so khớp callback object theo
	 * spl_object_hash, instance mới không bao giờ khớp. Thay vào đó:
	 * 1. Callback do chính plugin này add qua route (Route::action / Route::filter): gỡ đúng
	 *    closure đã add (lấy từ RouteManager). Nếu route add được khai báo SAU route remove,
	 *    thử lại ở "wp_loaded".
	 * 2. Callback của WordPress core / plugin khác dạng chuỗi ('wp_welcome_panel') hoặc static
	 *    method ([Class::class, 'method'] / 'Class::method'): gỡ trực tiếp.
	 */
	public function remove_hook($route) {
		$method       = $route->method;
		$path         = $route->path;
		$callback     = $route->callback;
		$middlewares  = $route->middlewares;
		$priority     = $route->args['priority'] ?? 10;

		if (!$this->isPassedMiddleware($middlewares, $this->request, [
			'method'      => $method,
			'path'        => $path,
			'middlewares' => $middlewares,
			'route'       => $route,
		])) {
			return;
		}

		// Route Actions / Filters add theo fullPath, hook() add theo path → thử cả hai tên hook.
		$hookNames = array_values(array_unique(array_filter([(string)$route->fullPath, (string)$path], 'strlen')));

		$remove = function() use ($method, $hookNames, $callback, $priority) {
			$removed      = false;
			$function     = $method == 'remove_filter' ? 'remove_filter' : 'remove_action';
			$routeManager = $this->funcs->_getRouteManager();

			foreach ($hookNames as $hookName) {
				// 1. Closure do route của plugin này add.
				foreach (($routeManager?->pullHookCallbacks($hookName, $priority, $callback) ?? []) as $resolved) {
					$removed = $function($hookName, $resolved, $priority) || $removed;
				}

				// 2. Callback dạng chuỗi / static method (WordPress core, plugin khác).
				if (is_string($callback) && $callback !== '') {
					$removed = $function($hookName, ltrim($callback, '\\'), $priority) || $removed;
				}
				elseif (is_array($callback) && isset($callback[0], $callback[1]) && is_string($callback[0]) && is_string($callback[1])) {
					$removed = $function($hookName, [ltrim($callback[0], '\\'), $callback[1]], $priority) || $removed;
				}
			}

			return $removed;
		};

		if (!$remove() && function_exists('did_action') && !did_action('wp_loaded')) {
			add_action('wp_loaded', $remove, PHP_INT_MIN);
		}
	}

}
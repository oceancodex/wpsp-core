<?php

namespace WPSPCORE\App\Routes\Apis;

use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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
class Apis extends BaseRoute {

	public $defaultNamespace = 'wpsp'; // Dòng này không có tác dụng, khai báo cho đẹp thôi, vì nó bị ghi đè trong "beforeConstruct" bên dưới.
	public $defaultVersion   = 'v1';

	/**
	 * Endpoint đã đăng ký với WordPress: [namespace/đường dẫn => [phương thức => endpoint]].
	 */
	protected $restEndpoints = [];

	/*
	 *
	 */

	public function beforeConstruct() {
		$this->defaultNamespace = $this->funcs->_getAppShortName();
	}

	/**
	 * Xử lý route đã được đăng ký thông qua Route Manager.\
	 * RouteManager::executeAllRoutes()
	 */
	public function execute($route) {
		add_action('rest_api_init', function() use ($route) {
			$this->registerRestRoute($route);
		}, 9999999999);
	}

	/*
	 *
	 */

	public function registerRestRoute($route) {
		$requestPath = $this->request->getRequestUri();

		$method      = $route->method;
		$path        = $route->path;
		$fullPath    = $route->fullPath;
		$callback    = $route->callback;
		$middlewares = $route->middlewares ?? [];
		$namespace   = $route->namespace ?? $this->defaultNamespace;
		$version     = $route->version ?? $this->defaultVersion;

		$pathRegex     = $this->funcs->_regexPath($path);
		$fullPathRegex = $this->funcs->_regexPath($fullPath);

		$constructParams = [
			$this->mainPath,
			$this->rootNamespace,
			$this->prefixEnv,
			[
				'path'              => $path,
				'path_regex'        => $pathRegex,
				'full_path'         => $fullPath,
				'full_path_regex'   => $fullPathRegex,
				'method'            => $method,
				'callback_function' => is_array($callback) ? ($callback[1] ?? null) : null, // Callback có thể là Closure.
			]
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
		 * Thực hiện các công việc với Callback.
		 * 1. Chuẩn bị callback.
		 * 2. Chuẩn bị parameters mà callback sử dụng.
		 * 3. Xử lý callback với parameters (DI).
		 * 4. Gọi callback.
		 */
		$callback = $this->prepareRouteCallback($callback, $constructParams);

		$routeNamespace = $namespace . '/' . $version;
//		$routeNamespace = $this->funcs->_regexPath($routeNamespace);

		$this->addRestEndpoint(
			$routeNamespace,
			trim($fullPathRegex, '\/'), // preg_replace('#\\\\/$#', '', $fullPathRegex),
			[
				'methods'  => strtoupper($method),
				'callback' => function(\WP_REST_Request $wpRestRequest) use ($callback, $path, $pathRegex, $fullPath, $fullPathRegex, $requestPath, $route) {
					return $this->runRestRequest($wpRestRequest, function() use ($wpRestRequest, $callback, $path, $fullPath, $requestPath, $route) {
						$this->setRouteResolver();

						$callParams = $this->getCallParams($path, $fullPath, $requestPath, is_array($callback) ? $callback[0] : $callback, is_array($callback) ? $callback[1] : null, ['wpRestRequest' => $wpRestRequest, 'route' => $route]);
						return $this->restResult($this->resolveAndCall($callback, $callParams));
					});
				},
				'args' => [
//				    'id' => [
//					    'validate_callback' => function($param, $request, $key) {
//						    return is_numeric($param);
//					    }
//				    ],
				],
				'permission_callback' => function(\WP_REST_Request $wpRestRequest) use ($route, $middlewares) {
					/**
					 * Để tạo header "Allow", WordPress gọi permission_callback của MỌI phương thức cùng đường dẫn.
					 * Không chạy middleware của phương thức khác: AuthenticationMiddleware của POST sẽ chặn cả GET công khai.
					 */
					if (!$this->matchesRestMethod($route, $wpRestRequest)) {
						return empty($middlewares);
					}

					/**
					 * WordPress gọi lại permission_callback sau khi dispatch (rest_send_allow_header),
					 * nên cần nhớ kết quả. Chỉ nhớ theo đúng (request object, user): 1 process có thể
					 * dispatch nhiều request (rest_do_request, batch/v1) với user / tham số khác nhau.
					 */
					static $results = null;
					$results ??= new \WeakMap();

					$userId = get_current_user_id();
					$cached = $results[$wpRestRequest] ?? [];

					if (!isset($cached[$userId])) {
						$cached[$userId] = $this->runRestRequest($wpRestRequest, fn() => $this->isPassedMiddleware(
							$middlewares,
							$this->request,
							[
								'wpRestRequest' => $wpRestRequest,
								'route'         => $route,
							]
						));

						// Policy từ chối kèm lý do (Response::deny('...')) → 403 kèm lý do đó.
						if (!$cached[$userId]) {
							$this->rememberPolicyDenial($this->request);
						}

						// Middleware ném exception: abort(404, '...'), AuthorizationException, ValidationException...
						// → REST trả đúng status + message, thay vì 401 / 403 mặc định.
						$blocked = $cached[$userId] ? null : $this->getBlockedMiddlewareResponse($this->request);
						if ($blocked instanceof \Throwable) {
							$cached[$userId] = $this->throwableError($blocked);
						}
						elseif ($blocked !== null) {
							$cached[$userId] = $this->blockedResponseError($blocked);
						}

						$results[$wpRestRequest] = $cached;
					}

					return $cached[$userId];
				},
			]
		);
	}

	/**
	 * Đăng ký endpoint, gộp với các phương thức khác đã khai báo cho cùng đường dẫn (GET sach, POST sach...).
	 *
	 * WordPress coi mỗi đường dẫn là một route: đăng ký riêng từng phương thức với $override = true thì phương thức sau
	 * xoá phương thức trước. Vì vậy luôn đăng ký lại cả nhóm. Khai báo trùng cả phương thức thì lần sau thay lần trước.
	 */
	protected function addRestEndpoint(string $namespace, string $path, array $endpoint): void {
		$route = $namespace . '/' . $path;

		$this->restEndpoints[$route][$endpoint['methods']] = $endpoint;

		register_rest_route($namespace, $path, array_values($this->restEndpoints[$route]), true);
	}

	/**
	 * Request có đúng phương thức của route không. Giống WordPress, HEAD dùng endpoint GET.
	 */
	protected function matchesRestMethod($route, \WP_REST_Request $wpRestRequest): bool {
		$method        = strtoupper($route->method);
		$requestMethod = $wpRestRequest->get_method();

		return $method === $requestMethod || ($method === 'GET' && $requestMethod === 'HEAD');
	}

	/**
	 * Chạy một phần việc của request REST.
	 *
	 * Request nội bộ (rest_do_request(), "_embed") bị từ chối hoặc không tìm thấy dữ liệu → trả WP_Error cho nơi gọi,
	 * không gửi response rồi dừng cả trang đang mở. Lỗi khác vẫn ném ra như callback thường của WordPress.
	 */
	protected function runRestRequest(\WP_REST_Request $wpRestRequest, \Closure $action) {
		$previous        = $this->runningInternalRestRequest;
		$previousHeaders = $this->activeMiddlewareHeaders();

		$this->runningInternalRestRequest = $this->isInternalRestRequest($wpRestRequest);
		$this->activeMiddlewareHeaders([]); // Header của route bên ngoài không thuộc về kết quả của request này.

		try {
			return $action();
		}
		catch (\Throwable $e) {
			if (!$this->runningInternalRestRequest || $this->getResponseStatusCode($e) === null) {
				throw $e;
			}

			return $this->throwableError($e);
		}
		finally {
			$this->runningInternalRestRequest = $previous;
			$this->activeMiddlewareHeaders($previousHeaders);
		}
	}

	/**
	 * Exception của middleware / action → WP_Error cùng mã lỗi.
	 */
	protected function throwableError(\Throwable $e): \WP_Error {
		$status  = $this->getResponseStatusCode($e);
		$message = $e->getMessage();
		$data    = ['status' => $status];

		// Lỗi 5xx khác abort() có thể chứa câu SQL, đường dẫn... → chỉ hiện nguyên nhân khi bật debug.
		if ($status >= 500 && !$e instanceof HttpExceptionInterface && !$this->funcs->_config('app.debug')) {
			$message = 'Internal Server Error.';
		}

		// InvalidDataException của plugin giữ lỗi validate gốc ở getPrevious().
		$invalid = $e instanceof ValidationException ? $e : $e->getPrevious();

		if ($invalid instanceof ValidationException) {
			$data['errors'] = $invalid->errors();
		}

		return new \WP_Error('rest_http_' . $status, $message ?: get_status_header_desc($status), $data);
	}

	/**
	 * Middleware chặn bằng response riêng, vd: response()->json([...], 401), redirect(...) → client nhận đúng response đó.
	 *
	 * permission_callback chỉ báo từ chối được bằng WP_Error, và WordPress còn gọi nó sau khi đã xử lý xong request
	 * (rest_send_allow_header) → không gửi response ngay tại đây mà đợi tới lúc WordPress in kết quả ra.
	 * Request nội bộ (rest_do_request(), batch/v1) không in gì ra nên nhận WP_Error cùng mã lỗi.
	 */
	protected function blockedResponseError($response): \WP_Error {
		$status = $this->getResponseStatusCode($response);
		$status = $status >= 400 ? $status : rest_authorization_required_code(); // Redirect không phải mã lỗi.
		$error  = new \WP_Error('rest_http_' . $status, get_status_header_desc($status), ['status' => $status]);

		add_filter('rest_request_after_callbacks', function($result, $handler, $wpRestRequest) use ($error, $response) {
			if ($result === $error) {
				// Priority 100: sau khi WordPress và plugin khác đã gửi xong header (CORS...).
				add_filter('rest_pre_serve_request', function($served, $restResponse, $servedRequest) use ($wpRestRequest, $response) {
					if ($served || $servedRequest !== $wpRestRequest) {
						return $served;
					}

					// Response không khai báo Content-Type là HTML, trong khi WordPress đã gửi sẵn Content-Type JSON.
					$this->sendHeaders(['Content-Type' => 'text/html; charset=UTF-8']);
					$this->requestStash($this->request, $this->blockedMiddlewareResponseKey(), $response);

					if ($this->sendBlockedMiddlewareResponse($this->request)) {
						return true;
					}

					$this->sendHeaders(['Content-Type' => 'application/json; charset=UTF-8']);
					return false;
				}, 100, 3);
			}

			return $result;
		}, 10, 3);

		return $error;
	}

}

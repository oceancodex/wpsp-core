<?php

namespace WPSPCORE\App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\OriginMismatchException;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Facade;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use WPSPCORE\App\Exceptions\Renderer as WPSPRenderer;
use WPSPCORE\App\Routes\RouteManager;
use WPSPCORE\BaseInstances;

class Handler extends BaseInstances {

	public $dontReport = [];
	public $dontFlash  = [
		'current_password',
		'password',
		'password_confirmation',
	];

	protected $existsExceptionHandler = null;

	/**
	 * Các exception đã báo cho Laravel, xem reportToLaravel().
	 */
	protected static ?\WeakMap $reportedToLaravel = null;

	/*
	 *
	 */

	public function __construct($mainPath = null, $rootNamespace = null, $prefixEnv = null, $extraParams = []) {
		parent::__construct($mainPath, $rootNamespace, $prefixEnv, $extraParams);
		$this->existsExceptionHandler = $extraParams['exists_exception_handler'] ?? null;
	}

	/*
	 *
	 */

	public function render(\Throwable $e) {
		$e = static::prepareException($e);

		// REST API đã gửi sẵn "Content-Type: application/json": trang lỗi HTML phải ghi đè, nếu không trình duyệt hiện mã nguồn.
		if (!headers_sent() && !$this->expectsJson()) {
			header('Content-Type: text/html; charset=UTF-8');
		}

		// Kiểm tra xem exception có method render() không
		if (method_exists($e, 'render')) {
			try {
				// Mã lỗi mặc định, render() có thể gửi mã khác. Không gửi trước thì trang lỗi mang mã 200.
				status_header(static::statusCodeOf($e));

				$request = $this->currentRequest();
				$result  = $e->render($request);

				// Giống Laravel: render() có thể trả về response hoặc mảng (JSON).
				if ($result instanceof Response || $result instanceof Responsable || is_array($result)) {
					$response = Router::toResponse($request, $result);

					if (is_array($result)) {
						$response->setStatusCode(static::statusCodeOf($e));
					}

					$response->send(false);
					exit;
				}

				// Nếu render() trả về giá trị hoặc đã echo, return
				if ($result !== null) {
					echo $result;
					exit;
				}

				// Nếu render() đã echo và exit, code sẽ không chạy đến đây
				return;
			}
			catch (\Throwable $renderException) {
				// Nếu render() gặp lỗi, fallback sang Ignition
				$this->fallbackException($e);
			}
		}

		// abort(404), abort(403)... của Laravel ném HttpException của Symfony (không có render())
		// → trang lỗi với đúng status code, kể cả khi bật debug (giống Laravel).
		// OriginMismatchException: middleware PreventRequestForgery khi request đến từ trang khác.
		if ($e instanceof HttpExceptionInterface || $e instanceof OriginMismatchException) {
			$this->handleHttpException($e);
			exit;
		}

		// Auth::authenticate(), middleware "auth"... của Laravel khi chưa đăng nhập.
		if ($e instanceof AuthenticationException) {
			$this->handleAuthenticationException($e);
			exit;
		}
	}

	protected function currentRequest(): Request {
		$app = $this->funcs->_getApplication();

		return $app && $app->bound('request') ? $app->make('request') : Request::capture();
	}

	public function report(\Throwable $e) {
		if ($this->shouldntReport($e)) {
			return;
		}

		if (method_exists($e, 'report')) {
			// Laravel đã gọi report() của exception này.
			return isset(static::$reportedToLaravel[$e]) ? null : $e->report();
		}

		// Tắt debug: lỗi 5xx có trang lỗi riêng không còn là Fatal error nên PHP không ghi log → ghi tại đây.
		if (!$e instanceof HttpExceptionInterface && static::statusCodeOf($e) >= 500) {
			$this->logWhenDebugIsOff($e);
		}
	}

	/**
	 * Báo lỗi cho Exception Handler của Laravel (log của plugin, reportable(), Telescope, Sentry...).
	 * Mỗi exception chỉ báo một lần, dù được bắt rồi ném lại ở nhiều nơi.
	 */
	public function reportToLaravel(\Throwable $e): void {
		static::$reportedToLaravel ??= new \WeakMap();

		if ($this->shouldntReport($e) || isset(static::$reportedToLaravel[$e])) {
			return;
		}

		static::$reportedToLaravel[$e] = true;

		try {
			$this->funcs->_getApplication()?->make(ExceptionHandler::class)->report($e);
		}
		catch (\Throwable) {
			// Không ghi được log (vd: thư mục storage không cho ghi) thì vẫn phải thấy lỗi gốc.
		}
	}

	protected function logWhenDebugIsOff(\Throwable $e): void {
		if (!$this->funcs->_config('app.debug')) {
			error_log('Uncaught ' . $e);
		}
	}

	/*
	 *
	 */

	public function register() {
		//
	}

	public function shouldReport(\Throwable $e) {
		return !$this->shouldntReport($e);
	}

	public function shouldntReport(\Throwable $e) {
		foreach ($this->dontReport as $type) {
			if ($e instanceof $type) {
				return true;
			}
		}

		return false;
	}

	public function wantsJson() {
		return $this->expectsJson();
	}

	public function expectsJson() {
		return $this->funcs->_expectsJson();
	}

	/**
	 * Lỗi phải trả về dạng JSON: client yêu cầu JSON, hoặc đang ở trong REST API (luôn là JSON).
	 */
	protected function shouldReturnJson(): bool {
		return $this->expectsJson() || (function_exists('wp_is_serving_rest_request') && wp_is_serving_rest_request());
	}

	public function prepareResponse(\Throwable $e) {
		if ($this->shouldReturnJson()) {
			$this->prepareJsonResponse($e);
			exit;
		}

		// Production: không lộ message nội bộ, đường dẫn file và stack trace ra trình duyệt.
		$body = $this->isDebugMode()
			? '<h1>ERROR: 500</h1><p>' . esc_html($e->getMessage()) . ' in <strong>' . esc_html($e->getFile() . ':' . $e->getLine()) . '</strong></p><pre>' . esc_html($e->getTraceAsString()) . '</pre>'
			: '<h1>ERROR: 500</h1><p>Internal Server Error.</p>';

		wp_die(
			$body,
			'ERROR: 500',
			[
				'response'  => 500,
				'back_link' => true,
			]
		);
	}

	/**
	 * Debug theo config('app.debug') của plugin, hoặc WP_DEBUG.
	 */
	protected function isDebugMode(): bool {
		$debug = $this->funcs->_config('app.debug');

		return filter_var($debug, FILTER_VALIDATE_BOOLEAN) || (defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_DISPLAY') && WP_DEBUG_DISPLAY);
	}

	public function prepareJsonResponse(\Throwable $e) {
		$debug = $this->isDebugMode();
		$data  = ['message' => $debug ? $e->getMessage() : 'Internal Server Error.'];

		if ($debug) {
			$data['exception'] = get_class($e);
			$data['file']      = $e->getFile();
			$data['line']      = $e->getLine();
			// Bỏ tham số của từng hàm (giống Laravel): có thể chứa mật khẩu, hoặc object lồng nhau làm hỏng JSON.
			$data['trace'] = array_map(fn($frame) => array_diff_key($frame, ['args' => null]), $e->getTrace());
		}

		// wp_send_json() cảnh báo khi được gọi trong REST API, và cảnh báo đó in ra trước JSON. Request kết thúc ở đây nên tắt luôn.
		add_filter('doing_it_wrong_trigger_error', '__return_false');

		wp_send_json($data, static::statusCodeOf($e));
		exit;
	}

	public function redirectBack($params = []) {
		$redirectUrl = wp_get_raw_referer() ?: admin_url();

		foreach ($params as $key => $value) {
			$redirectUrl = add_query_arg($key, $value, $redirectUrl);
		}

		wp_safe_redirect($redirectUrl);
		exit;
	}

	/**
	 * Mã HTTP của trang lỗi, giống Laravel: lỗi HTTP và lỗi validate giữ mã riêng, còn lại là 500.
	 */
	public static function statusCodeOf(\Throwable $e): int {
		return static::declareStatus(match (true) {
			$e instanceof HttpExceptionInterface  => $e->getStatusCode(),
			$e instanceof ValidationException     => $e->status,
			$e instanceof AuthenticationException => 401,
			$e instanceof AuthorizationException  => $e->status() ?? 403,
			$e instanceof OriginMismatchException => 403,
			$e instanceof ModelNotFoundException  => 404,
			$e instanceof TokenMismatchException  => 419,
			default                               => static::ownStatusCodeOf($e) ?? 500,
		});
	}

	/**
	 * Policy từ chối kèm mã riêng (denyAsNotFound(), denyWithStatus()) → lỗi HTTP với mã đó, giống Laravel.
	 *
	 * Không dùng message mặc định "This action is unauthorized.": lỗi 404 dùng để giấu việc nội dung có tồn tại.
	 */
	public static function prepareException(\Throwable $e): \Throwable {
		return $e instanceof AuthorizationException && $e->hasStatus()
			? new HttpException($e->status(), $e->response()?->message() ?: '', $e)
			: $e;
	}

	/**
	 * Khai báo mã lỗi WordPress không biết (vd: 419 của Laravel).
	 * Không khai báo thì status_header() bỏ qua mã đó và trang lỗi mang mã 200.
	 */
	protected static function declareStatus(int $status): int {
		if (function_exists('get_status_header_desc') && get_status_header_desc($status) === '') {
			$GLOBALS['wp_header_to_desc'][$status] = $status === 419 ? 'Page Expired' : (Response::$statusTexts[$status] ?? 'Error');
		}

		return $status;
	}

	/**
	 * Mã lỗi (4xx, 5xx) mà exception của plugin tự khai báo bằng getStatusCode() hoặc public $statusCode.
	 */
	protected static function ownStatusCodeOf(\Throwable $e): ?int {
		$status = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : ($e->statusCode ?? null);

		return is_numeric($status) && $status >= 400 && $status < 600 ? (int)$status : null;
	}

	public function fallbackException(\Throwable $e) {
		$app = $this->funcs->_getApplication();

		// 1) Ưu tiên dùng Exception Handler của Laravel 12+.
		// Chỉ chạy renderer nếu cấu hình debug của CHÍNH container hiện tại đang bật
		if ($app && $this->funcs->_config('app.debug') && class_exists(WPSPRenderer::class)) {
			// Ép Laravel nhận diện lại đúng Application Container hiện tại của plugin này
			Container::setInstance($app);
			Facade::setFacadeApplication($app);
			Model::setConnectionResolver($app['db']);
			Model::setEventDispatcher($app['events']);

			// JavaScript và client API không đọc được trang lỗi HTML.
			if ($this->shouldReturnJson()) {
				$this->prepareJsonResponse($e);
			}

			try {
				$currentPluginPath = $this->funcs->_getPluginDirPathFromPath($e->getFile());
				$request           = $this->request ?? $app->make('request') ?? \Illuminate\Http\Request::capture();
				$renderer          = $app->make(WPSPRenderer::class, ['basePath' => $currentPluginPath]);
				$response          = $renderer->render($request, $e, $this->funcs, $this->funcs->_getRouteManager());

				if (is_object($response) && method_exists($response, 'getContent')) {
					$content = $response->getContent();
					$status  = method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 500;

					if (trim((string)$content) !== '') {
						// Không dùng http_response_code(): PHP bỏ qua nó khi WordPress đã gọi status_header() trước đó.
						status_header($status);
						echo $content;
						exit;
					}
				}
				elseif (is_string($response) && trim($response) !== '') {
					// Renderer chỉ trả về HTML, không kèm mã trạng thái: tự gửi, nếu không trang lỗi mang mã 200.
					status_header(static::statusCodeOf($e));
					echo $response;
					exit;
				}
			}
			catch (\Throwable $renderException) {
				// Nếu quá trình render lỗi bằng Blade gặp trục trặc (như lỗi "No hint path"),
				// âm thầm fallback xuống cơ chế an toàn tiếp theo dưới đây
			}
		}

		// Trang lỗi không nêu nguyên nhân khi tắt debug → ghi log, nếu không lỗi bị mất dấu. Lỗi 5xx đã ghi ở report().
		if (static::statusCodeOf($e) < 500) {
			$this->logWhenDebugIsOff($e);
		}

		// 2) Nếu tồn tại handler trước đó của WordPress/Plugin khác thì gọi lại.
		if ($this->existsExceptionHandler && is_callable($this->existsExceptionHandler)) {
			call_user_func($this->existsExceptionHandler, $e);
			return;
		}

		// 3) Nếu không có handler nào, fallback về "wp_die" hoặc JSON response an toàn.
		$this->prepareResponse($e);
	}


	/*
	 *
	 */

	protected function handleAuthenticationException(\Throwable $e) {
		status_header(401);

		$message    = $e->getMessage();
		$guards     = method_exists($e, 'guards') ? $e->guards() : [];
		$redirectTo = method_exists($e, 'redirectTo') ? $e->redirectTo($this->currentRequest()) : null;

		/**
		 * Với request AJAX hoặc REST API.
		 */

		if ($this->wantsJson()) {
			wp_send_json([
				'success' => false,
				'data'    => null,
				'errors'  => [
					[
						'type'   => 'AuthenticationException',
						'guards' => $guards,
					],
				],
				'message' => $message,
			], 401);
			exit;
		}

		/**
		 * Với request thông thường.
		 */

		// Redirect.
		if ($redirectTo) {
			wp_redirect($redirectTo);
			exit;
		}

		// Sử dụng view.
		try {
			echo $this->funcs->view('errors.401', [
				'message' => $message,
			]);
			exit;
		}
		catch (\Throwable $viewException) {
		}

		// Sử dụng wp_die.
		wp_die(
			'<h1>ERROR: 401 - ' . $this->funcs->_trans('Unauthenticated', [], true) . '</h1><p>'.esc_html($message).'</p>',
			'ERROR: 401 - ' . $this->funcs->_trans('Unauthenticated', [], true),
			[
				'response'  => 401,
				'back_link' => true,
			]
		);
	}

	protected function handleAuthorizationException(\Throwable $e) {
		status_header(403);

		$message = $e->getMessage();

		/**
		 * Với request AJAX hoặc REST API.
		 */
		if ($this->wantsJson()) {
			wp_send_json([
				'success' => false,
				'data'    => null,
				'errors'  => [
					[
						'type' => 'AuthorizationException',
					],
				],
				'message' => $message,
			], 403);
			exit;
		}

		/**
		 * Với request thông thường.
		 */

		// Sử dụng view.
		try {
			echo $this->funcs->view('errors.403', [
				'message' => $message,
			]);
			exit;
		}
		catch (\Throwable $viewException) {
		}

		// Sử dụng wp_die.
		wp_die(
			'<h1>ERROR: 403 - ' . $this->funcs->_trans('Access denied', [], true) . '</h1><p>'.esc_html($message).'</p>',
			'ERROR: 403 - ' . $this->funcs->_trans('Access denied', [], true),
			[
				'response'  => 403,
				'back_link' => true,
			]
		);
	}

	protected function handleHttpException(\Throwable $e) {
		$statusCode = method_exists($e, 'getStatusCode') ? static::declareStatus($e->getStatusCode()) : static::statusCodeOf($e);
		$message    = $e->getMessage() ?: (Response::$statusTexts[$statusCode] ?? '');
		$headers    = method_exists($e, 'getHeaders') ? $e->getHeaders() : [];

		status_header($statusCode);

		// Set headers bổ sung.
		foreach ($headers as $key => $value) {
			if (!headers_sent()) {
				header("{$key}: {$value}");
			}
		}

		/**
		 * Với request AJAX hoặc REST API.
		 */

		if ($this->wantsJson()) {
			wp_send_json([
				'success' => false,
				'data'    => null,
				'errors'  => [
					[
						'type' => 'HttpException',
					],
				],
				'message' => $message,
			], $statusCode);
			exit;
		}

		/**
		 * Với request thông thường.
		 */

		// Sử dụng view.
		try {
			$viewName     = "errors.{$statusCode}";
			$viewInstance = $this->funcs->_viewInstance();

			if ($viewInstance->exists($viewName)) {
				echo $this->funcs->view($viewName, [
					'message' => $message,
					'code'    => $statusCode,
					'status'  => $this->funcs->_trans('HTTP error', [], true),
				]);
				exit;
			}

			if ($viewInstance->exists('errors.default')) {
				echo $this->funcs->view('errors.default', [
					'message' => $message,
					'code'    => $statusCode,
					'status'  => $this->funcs->_trans('HTTP error', [], true),
				]);
				exit;
			}
		}
		catch (\Throwable $viewException) {
		}

		// Sử dụng wp_die.
		wp_die(
			'<h1>ERROR: '.$statusCode.' - ' . $this->funcs->_trans('HTTP error', [], true) . '</h1><p>'.esc_html($message).'</p>',
			'ERROR: '.$statusCode.' - ' . $this->funcs->_trans('HTTP error', [], true),
			[
				'response'  => $statusCode,
				'back_link' => true,
			]
		);
	}

	protected function handleValidationException(\Throwable $e) {
		status_header(422);

		/**
		 * Với request AJAX hoặc REST API.
		 */
		if ($this->wantsJson()) {
			wp_send_json([
				'success' => false,
				'data'    => null,
				'errors'  => $e->validator->errors()->messages(),
				'message' => $e->getMessage(),
			], 422);
			exit;
		}

		/**
		 * Với request thông thường.
		 */

		// Debug mode.
		if ($this->funcs->_isDebug()) {
			$this->fallbackException($e);
		}

		// Production mode.
		else {
			// Lấy danh sách lỗi.
			$errors = $e->validator->errors()->all();

			// Tạo danh sách lỗi HTML.
			$errorList = '<ul>';
			foreach ($errors as $error) {
				$errorList .= '<li>'.esc_html($error).'</li>';
			}
			$errorList .= '</ul>';

			// Sử dụng view.
			try {
				echo $this->funcs->view('errors.default', [
					'message'      => $this->funcs->_trans('Please check your data:', [], true),
					'code'         => 422,
					'errorMessage' => $errorList,
					'status'       => $this->funcs->_trans('Invalid data', [], true),
				]);
				exit;
			}
			catch (\Throwable $viewException) {
			}

			// Sử dụng wp_die.
			wp_die(
				'<h1>ERROR: 422 - ' . $this->funcs->_trans('Invalid data', [], true) . '</h1><p>'.$errorList.'</p>',
				'ERROR: 422 - ' . $this->funcs->_trans('Invalid data', [], true),
				[
					'response'  => 422,
					'back_link' => true,
				]
			);
		}
	}

	protected function handleModelNotFoundException(\Throwable $e) {
		status_header(404);

		$message   = $e->getMessage();
		$modelName = method_exists($e, 'getModelName') ? $e->getModelName() : null;

		/**
		 * Với request AJAX hoặc REST API.
		 */
		if ($this->wantsJson()) {
			wp_send_json([
				'success' => false,
				'data'    => null,
				'errors'  => [
					[
						'type'  => 'ModelNotFoundException',
						'model' => $modelName,
					],
				],
				'message' => $message,
			], 404);
			exit;
		}

		/**
		 * Với request thông thường.
		 */

		// Sử dụng view.
		try {
			echo $this->funcs->view('errors.model-not-found', [
				'message' => $message,
				'model'   => $modelName,
			]);
			exit;
		}
		catch (\Throwable $viewException) {
		}

		// Sử dụng wp_die.
		wp_die(
			'<h1>ERROR: 404 - ' . $this->funcs->_trans('Record not found', [], true) . '</h1><p>'.esc_html($message).'</p>',
			'ERROR: 404 - ' . $this->funcs->_trans('Record not found', [], true),
			[
				'response'  => 404,
				'back_link' => true,
			]
		);
	}

	protected function handleQueryException(\Throwable $e) {
		status_header(500);

		global $wpdb;

		$message  = $e->getMessage();
		$sql      = method_exists($e, 'getSql') ? $e->getSql() : null;
		$bindings = method_exists($e, 'getBindings') ? $e->getBindings() : [];

		/**
		 * Với request AJAX hoặc REST API.
		 */
		if ($this->wantsJson()) {

			// Debug mode.
			if ($this->funcs->isDebug()) {
				wp_send_json([
					'success' => false,
					'data'    => null,
					'errors'  => [
						[
							'type'     => 'QueryException',
							'sql'      => $sql,
							'bindings' => $bindings,
							'error'    => $wpdb->last_error ?? null,
						],
					],
					'message' => $message,
				], 500);
			}

			// Production mode.
			else {
				wp_send_json([
					'success' => false,
					'data'    => null,
					'errors'  => [
						[
							'type' => 'QueryException',
						],
					],
					'message' => $this->funcs->_trans('A system error has occurred. Please try again later or contact the administrator.', [], true),
				], 500);
			}

			exit;
		}

		/**
		 * Với request thông thường.
		 */

		// Debug mode.
		if ($this->funcs->isDebug()) {
			// Sử dụng view.
			try {
				echo $this->funcs->view('errors.query', [
					'message'  => $message,
					'sql'      => $sql ?? null,
					'bindings' => $bindings ?? [],
					'error'    => $wpdb->last_error ?? null,
				]);
				exit;
			}
			catch (\Throwable $viewException) {
			}

			// Sử dụng wp_die.
			wp_die(
				'<h1>ERROR: 500 - ' . $this->funcs->_trans('Database query error', [], true) . '</h1><p>'.esc_html($message).'</p>',
				'ERROR: 500 - ' . $this->funcs->_trans('Database query error', [], true),
				[
					'response'  => 500,
					'back_link' => true,
				]
			);
		}

		// Production mode: không hiển thị lỗi database.
		else {
			// Sử dụng view.
			try {
				echo $this->funcs->view('errors.default', [
					'message' => $this->funcs->_trans('A system error has occurred. Please try again later or contact the administrator.', [], true),
					'code'    => 500,
					'status'  => $this->funcs->_trans('System error', [], true),
				]);
				exit;
			}
			catch (\Throwable $viewException) {
			}

			// Sử dụng wp_die.
			wp_die(
				'<h1>ERROR: 500 - ' . $this->funcs->_trans('Database query error', [], true) . '</h1><p>' . $this->funcs->_trans('A system error has occurred. Please try again later or contact the administrator.', [], true) . '</p>',
				'ERROR: 500 - ' . $this->funcs->_trans('Database query error', [], true),
				[
					'response'  => 500,
					'back_link' => true,
				]
			);
		}
	}

}
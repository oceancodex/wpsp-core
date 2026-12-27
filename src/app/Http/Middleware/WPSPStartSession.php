<?php

namespace WPSPCORE\App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;

class WPSPStartSession {

	/**
	 * Client có gửi cookie session lên không (kể cả cookie không còn hợp lệ).
	 */
	public bool $hadSessionCookie = false;

	/**
	 * Session đã tồn tại trên server và có dữ liệu (đọc được từ handler) hay không.
	 */
	public bool $sessionExisted = false;

	/**
	 * Session chỉ nằm trong bộ nhớ vì không đọc được nơi lưu (xem useMemorySession()).
	 */
	public bool $memoryOnly = false;

	/**
	 * Start session and attach to request, then set request to auth factory.
	 * This middleware is safe to run for REST/API requests.
	 *
	 * Lazy session (config('session.lazy'), mặc định true):
	 * - Khách KHÔNG có cookie session → không đọc handler (không query database), chỉ tạo
	 *   session mới trong bộ nhớ với CSRF token mới. Session chỉ được lưu + gửi cookie nếu
	 *   request thực sự dùng tới (xem WPSP::shouldPersistSession()).
	 * - Có cookie session → đọc session như bình thường.
	 */
	public function handle(Request $request, Closure $next, $args = []) {
		$this->hadSessionCookie = false;
		$this->sessionExisted   = false;
		$this->memoryOnly       = false;

		// Bỏ qua hoàn toàn với CRON / CLI / WP loopback
		if ($args['funcs']->_isWPInternalRequest($request)) {
			return $next($request);
		}

		// Không start session cho asset tĩnh
		$uri = $request->getPathInfo();
		if (preg_match('#\.(ico|png|jpe?g|gif|svg|webp|css|js|map|txt|xml|woff2?|ttf|eot)$#i', $uri)) {
			return $next($request);
		}

		try {
			/** @var \Illuminate\Session\Store $session */
			$session = $args['funcs']->_getApplication('session.store');
			$sessionCookieName = $session->getName();

			// Gắn $request vào Session Handler trước khi read/start session
			// Giải quyết lỗi: Warning: Attempt to read property "cookies" on null in .../vendor/laravel/framework/src/Illuminate/Session/CookieSessionHandler.php
			// khi cài đặt config/session.php với session driver là "cookie"
			$session->setRequestOnHandler($request);

			// Lấy Cookie đã mã hóa từ Client gửi lên
			$rawCookie = $request->cookie($sessionCookieName);
			$clientSessionId = null;

			if ($rawCookie) {
				/** @var Encrypter $encrypter */
				$encrypter = $args['funcs']->_getApplication(Encrypter::class);

				try {
					// 1. Giải mã Cookie (Laravel mặc định serialize = false đối với Cookie thông thường)
					$decrypted = $encrypter->decrypt($rawCookie, false);

					// 2. Xác thực tiền tố bảo mật (CookieValuePrefix) để tránh giả mạo chéo tên Cookie
					$clientSessionId = CookieValuePrefix::validate(
						$sessionCookieName,
						$decrypted,
						$encrypter->getAllKeys()
					);
				} catch (DecryptException $e) {
					// Nếu giải mã thất bại (cookie bị can thiệp hoặc đổi APP_KEY), coi như session không hợp lệ
					$clientSessionId = null;
				}
			}

			$this->hadSessionCookie = !empty($rawCookie);
			$lazy                   = filter_var($args['funcs']->_config('session.lazy', true), FILTER_VALIDATE_BOOLEAN);

			if ($clientSessionId) {
				$session->setId($clientSessionId);

				if (!$session->isStarted()) {
					/**
					 * Giống Store::start(), nhưng ghi nhận session có dữ liệu trên server hay không:
					 * session hết hạn / bị xoá → handler trả rỗng → không có "_token".
					 */
					$this->sessionExisted = (bool)(function() {
						$this->loadSession();

						$existed = $this->has('_token');

						if (!$existed) {
							$this->regenerateToken();
						}

						$this->started = true;

						return $existed;
					})->call($session);
				}
				else {
					$this->sessionExisted = true;
				}
			}
			else {
				// Không có cookie hợp lệ -> khởi tạo session mới hoàn toàn
				if (!$session->isStarted()) {
					if ($lazy) {
						/**
						 * Session ID mới (ngẫu nhiên) chắc chắn chưa có dữ liệu → bỏ qua loadSession()
						 * để không query handler (database / redis / file) cho mỗi lượt xem của khách.
						 */
						(function() {
							$this->regenerateToken();
							$this->started = true;
						})->call($session);
					}
					else {
						$session->start();
					}
				}
			}

			// Gắn Session Store vào Request để các Controller/View dùng được $request->session() hay session()
			$request->setLaravelSession($session);
		}
		catch (\Throwable $e) {
			$this->useMemorySession($request, $args['funcs'], $e);
		}

		return $next($request);
	}

	/**
	 * Không đọc được session (chưa có bảng "sessions", mất kết nối Redis...): dùng session trong bộ nhớ, chỉ sống trong
	 * request này. Nhờ vậy $request->session() vẫn chạy, và quản trị viên vẫn mở được trang quản trị để sửa lỗi.
	 */
	private function useMemorySession(Request $request, $funcs, \Throwable $e): void {
		error_log('[' . $funcs->_getMainBaseName() . '] Session: ' . ($e->getPrevious() ?? $e)->getMessage());

		$this->memoryOnly       = true;
		$this->hadSessionCookie = false;
		$this->sessionExisted   = false;

		try {
			$app     = $funcs->_getApplication();
			$manager = $app->make('session');
			$session = $manager->driver('array');
			$session->start();

			$manager->setDefaultDriver('array');
			$app->instance('session.store', $session);
			$request->setLaravelSession($session);
		}
		catch (\Throwable) {}
	}

}
<?php

namespace WPSPCORE\App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance as Middleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * "php artisan down": trang, REST và Ajax của plugin trả 503. Phần còn lại của website không bị ảnh hưởng.
 *
 * Tự chạy trước middleware của route, xem RouteTrait::maintenanceMiddleware(). Địa chỉ --secret: xem MaintenanceSecret.
 */
class PreventRequestsDuringMaintenance extends Middleware {

	public function handle($request, \Closure $next, $args = []) {
		$isAjax = wp_doing_ajax();
		$isRest = isset($args['wpRestRequest']);

		// Trang quản trị của plugin vẫn mở nên Ajax của trang đó cũng phải chạy.
		if ($isAjax && current_user_can('manage_options')) {
			return $next($request);
		}

		// REST và Ajax luôn nhận mã lỗi, không nhận trang HTML (--render) hay chuyển hướng (--redirect).
		if ($isAjax || $isRest) {
			$request = $request->duplicate();
			$request->headers->set('Accept', 'application/json');
		}

		try {
			return parent::handle($request, $next);
		}
		catch (HttpExceptionInterface $e) {
			// WordPress trả lỗi REST dạng \WP_Error, không mang theo header (Retry-After...).
			if ($isRest && defined('REST_REQUEST') && REST_REQUEST && !headers_sent()) {
				foreach ($e->getHeaders() as $name => $value) {
					header("$name: $value");
				}
			}

			throw $e;
		}
	}

}

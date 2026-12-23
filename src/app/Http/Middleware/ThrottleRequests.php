<?php

namespace WPSPCORE\App\Http\Middleware;

/**
 * ThrottleRequests của Laravel cho route của WordPress.
 *
 * Laravel tạo khoá đếm từ route của Laravel. Route của WPSP không có đối tượng đó, nên "throttle:10,1" sẽ lỗi 500 với khách.
 * Ở đây: đã đăng nhập → đếm theo ID user, khách → đếm theo host + IP.
 */
class ThrottleRequests extends \Illuminate\Routing\Middleware\ThrottleRequests {

	protected function resolveRequestSignature($request) {
		$user = $request->user();
		$id   = is_object($user)
			? (method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->ID ?? null))
			: null;

		return sha1($id ? (string)$id : $request->getHost() . '|' . $request->ip());
	}

}

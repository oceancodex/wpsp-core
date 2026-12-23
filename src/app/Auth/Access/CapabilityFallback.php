<?php

namespace WPSPCORE\App\Auth\Access;

use Illuminate\Contracts\Auth\Access\Gate;

/**
 * Ability không có Gate::define() và không có Policy → hỏi capability của WordPress.
 * Nhờ đó Gate::allows('manage_options'), ->can('edit_post', $id), @can... dùng được mà không cần define từng ability.
 *
 * Tắt bằng config('auth.capability_fallback') = false.
 */
class CapabilityFallback {

	public static function enabled($app): bool {
		try {
			$value = $app->make('config')->get('auth.capability_fallback', true);
		}
		catch (\Throwable $e) {
			$value = true;
		}

		return filter_var($value, FILTER_VALIDATE_BOOLEAN);
	}

	public static function register(Gate $gate, $app): void {
		$gate->before(static function($user, $ability, $arguments = []) use ($gate, $app) {
			// Đã có Gate::define() → để Gate xử lý bình thường.
			if (!static::enabled($app) || $gate->has($ability)) {
				return null;
			}

			// Đối số đầu là model / class có Policy → để Policy xử lý.
			$first = $arguments[0] ?? null;
			if ((is_object($first) || (is_string($first) && class_exists($first))) && $gate->getPolicyFor($first)) {
				return null;
			}

			// Chỉ "cho phép" mới ghi đè. Không có quyền → null để Gate xử lý tiếp,
			// không chặn nhầm các after callback / ability khác.
			return static::check((string)$ability, (array)$arguments, $user) ? true : null;
		});
	}

	/**
	 * user_can() với user được truyền vào nếu là user WordPress, ngược lại với user WordPress đang đăng nhập.
	 * Đối số: model (getKey / ID / id) / số → ID; tên class → bỏ qua; scalar khác → giữ nguyên. Khách → từ chối.
	 */
	public static function check(string $ability, array $arguments = [], $user = null): bool {
		if (!function_exists('user_can') || !function_exists('wp_get_current_user')) {
			return false;
		}

		if (is_object($user) && method_exists($user, 'wpUser')) {
			$user = $user->wpUser();
		}

		$wpUser = $user instanceof \WP_User ? $user : wp_get_current_user();

		if (!$wpUser instanceof \WP_User || !$wpUser->exists()) {
			return false;
		}

		$capabilityArgs = [];
		foreach ($arguments as $argument) {
			if (is_object($argument)) {
				$id = method_exists($argument, 'getKey') ? $argument->getKey() : ($argument->ID ?? $argument->id ?? null);
				if (is_numeric($id)) {
					$capabilityArgs[] = (int)$id;
				}
			}
			elseif (is_int($argument) || (is_string($argument) && ctype_digit($argument))) {
				$capabilityArgs[] = (int)$argument;
			}
			elseif (is_string($argument) && class_exists($argument)) {
				continue;
			}
			elseif (is_scalar($argument)) {
				$capabilityArgs[] = $argument;
			}
		}

		return (bool)user_can($wpUser, $ability, ...$capabilityArgs);
	}

}

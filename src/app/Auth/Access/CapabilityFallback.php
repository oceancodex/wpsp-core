<?php

namespace WPSPCORE\App\Auth\Access;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Model;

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
			return static::check((string)$ability, (array)$arguments, $user, $app) ? true : null;
		});
	}

	/**
	 * user_can() với tài khoản WordPress của $user (xem wordPressUserOf()), $user = null: tài khoản WordPress đang đăng nhập.
	 * Đối số: model (getKey / ID / id) / số → ID; tên class → bỏ qua; scalar khác → giữ nguyên. Khách → từ chối.
	 */
	public static function check(string $ability, array $arguments = [], $user = null, $app = null): bool {
		if (!function_exists('user_can') || !function_exists('wp_get_current_user')) {
			return false;
		}

		$wpUser = $user === null ? wp_get_current_user() : static::wordPressUserOf($user, $app ?? Container::getInstance());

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

	/**
	 * Tài khoản WordPress dùng để kiểm tra quyền của $user, null = không có quyền WordPress nào.
	 *
	 * - \WP_User, UserModel, model của bảng users: chính tài khoản đó, không phải người đang đăng nhập.
	 * - Tài khoản riêng của plugin (UsersModel) không có quyền WordPress. Riêng tài khoản đang dùng trang thì theo tài khoản WordPress
	 *   đang đăng nhập cùng lúc. Nếu áp cho mọi tài khoản, Gate::forUser($khach)->allows('manage_options') được duyệt chỉ vì
	 *   người mở trang là quản trị viên.
	 */
	protected static function wordPressUserOf($user, $app): ?\WP_User {
		if ($user instanceof \WP_User) {
			return $user;
		}

		if (is_object($user) && method_exists($user, 'wpUser')) {
			return $user->wpUser();
		}

		if ($user instanceof Model && static::isWordPressTable($user)) {
			return get_userdata((int)$user->getKey()) ?: null;
		}

		return static::isCurrentUser($user, $app) ? wp_get_current_user() : null;
	}

	/** Model đọc đúng bảng users của WordPress. So cả tên database: plugin có thể có bảng cùng tên ở database khác. */
	protected static function isWordPressTable(Model $user): bool {
		global $wpdb;

		$connection = $user->getConnection();

		return $connection->getTablePrefix() . $user->getTable() === $wpdb->users && $connection->getDatabaseName() === DB_NAME;
	}

	/** $user có phải tài khoản đang đăng nhập (guard mặc định) không. */
	protected static function isCurrentUser($user, $app): bool {
		try {
			$current = ($app->make('auth')->userResolver())();
		}
		catch (\Throwable $e) {
			return false;
		}

		if (!is_object($current) || $current === $user) {
			return $current === $user;
		}

		return $current::class === $user::class
			&& method_exists($user, 'getAuthIdentifier')
			&& $user->getAuthIdentifier() !== null
			&& (string)$user->getAuthIdentifier() === (string)$current->getAuthIdentifier();
	}

}

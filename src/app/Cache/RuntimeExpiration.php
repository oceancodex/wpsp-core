<?php

namespace WPSPCORE\App\Cache;

/**
 * TTL cho wp_cache_* trong cùng một tiến trình.
 *
 * WordPress giữ giá trị trong bộ nhớ của request và bỏ qua TTL, nên tiến trình chạy lâu
 * (artisan, WP-CLI, worker) vẫn đọc được key đã hết hạn. Class này ghi nhớ thời điểm hết hạn của các key do plugin ghi.
 */
class RuntimeExpiration {

	/** @var array<string, float> */
	protected static array $expiresAt = [];

	/**
	 * Gọi sau khi ghi key. $seconds <= 0 = không hết hạn.
	 */
	public static function remember(string $key, string $group, int $seconds): void {
		if ($seconds > 0) {
			static::$expiresAt[static::id($key, $group)] = microtime(true) + $seconds;
		}
		else {
			static::forget($key, $group);
		}
	}

	public static function forget(string $key, string $group): void {
		unset(static::$expiresAt[static::id($key, $group)]);
	}

	public static function expired(string $key, string $group): bool {
		$expiresAt = static::$expiresAt[static::id($key, $group)] ?? null;

		return $expiresAt !== null && microtime(true) >= $expiresAt;
	}

	/**
	 * wp_cache_get() có tính TTL.
	 */
	public static function get(string $key, string $group, ?bool &$found = null): mixed {
		static::purge($key, $group);

		// Còn đánh dấu hết hạn = có Redis / Memcached: bỏ qua bản trong bộ nhớ, đọc lại từ server.
		return wp_cache_get($key, $group, static::expired($key, $group), $found);
	}

	/**
	 * Xoá key đã hết hạn khi cache chỉ nằm trong bộ nhớ. Có Redis / Memcached thì server tự xoá,
	 * và không được xoá ở đây vì tiến trình khác có thể vừa ghi giá trị mới.
	 */
	public static function purge(string $key, string $group): void {
		if (static::expired($key, $group) && !wp_using_ext_object_cache()) {
			wp_cache_delete($key, $group);
			static::forget($key, $group);
		}
	}

	protected static function id(string $key, string $group): string {
		return get_current_blog_id() . ':' . $group . ':' . $key;
	}

}

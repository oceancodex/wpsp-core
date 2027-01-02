<?php

namespace WPSPCORE\App\Cache\Stores;

use Closure;
use WPSPCORE\App\Cache\CachePrefix;
use Illuminate\Cache\RetrievesMultipleKeys;
use Illuminate\Contracts\Cache\Lock as LockContract;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Cache\Lock;
use Illuminate\Cache\TaggableStore;
use WPSPCORE\App\Cache\Locks\ObjectCacheLock;
use WPSPCORE\App\Cache\Locks\TransientLock;

/**
 * Cache store on the WordPress Transients API (driver "transient").
 *
 * - No persistent object cache: rows in wp_options (Laravel "database" driver equivalent).
 * - Redis / Memcached object-cache.php drop-in: WordPress sends transients there automatically.
 * - 'network' => true: site transients (shared by every site of a multisite network).
 *
 * Values are stored as ['v' => value, 'e' => expiresAt] so false / 0 / '' can be cached
 * (get_transient() returns false on a miss) and increment() keeps the original expiry.
 *
 * Every key is "{prefix}.{key}" (default "wpsp_.{key}"); flush() only removes this plugin's keys,
 * even when another plugin's prefix starts with the same characters (see CachePrefix).
 */
class TransientStore extends TaggableStore implements LockProvider {

	use RetrievesMultipleKeys {
		many as protected manyOneByOne;
	}

	/**
	 * Without an object cache, a transient with expiration 0 is autoloaded on EVERY request.
	 * "Forever" therefore means 10 years in that mode.
	 */
	public const FOREVER_FALLBACK = 315360000;

	protected string  $prefix;
	protected string  $base;
	protected bool    $network;
	protected array   $lockLottery;
	protected int     $lockTimeout;
	protected bool    $atomicIncrements;
	protected ?string $lockGroup;
	protected ?string $namespaceVersion = null;

	/**
	 * @param array{network?: bool, lock_lottery?: array, lock_timeout?: int, atomic_increments?: bool, lock_group?: string} $options
	 */
	public function __construct(string $prefix = CachePrefix::DEFAULT_PREFIX, array $options = []) {
		$this->prefix           = CachePrefix::keyPrefix($prefix);
		$this->base             = CachePrefix::base($prefix);
		$this->network          = (bool) ($options['network'] ?? false);
		$this->lockLottery      = $options['lock_lottery'] ?? [2, 100];
		$this->lockTimeout      = (int) ($options['lock_timeout'] ?? 86400);
		$this->atomicIncrements = (bool) ($options['atomic_increments'] ?? true);
		$this->lockGroup        = $options['lock_group'] ?? null;
	}

	/*
	 * Store contract.
	 */

	public function get($key): mixed {
		$payload = $this->payload($key);
		return $payload === null ? null : $payload['v'];
	}

	/**
	 * Loads every row in one query (wp_prime_option_caches) before reading the keys.
	 */
	public function many(array $keys): array {
		$this->primeOptionCaches($keys);
		return $this->manyOneByOne($keys);
	}

	public function put($key, $value, $seconds): bool {
		$seconds = max(1, (int) $seconds);
		return $this->write($key, $value, time() + $seconds, $seconds);
	}

	/**
	 * Store an item only if it doesn't exist (atomic, like Laravel's DatabaseStore::add()).
	 */
	public function add($key, $value, $seconds): bool {
		$seconds = max(1, (int) $seconds);

		if ($this->usingObjectCache()) {
			$payload = ['v' => $value, 'e' => time() + $seconds];
			return (bool) wp_cache_add($this->transientKey($key), $payload, $this->objectCacheGroup(), $seconds);
		}

		// Đọc lại từ nơi lưu trong khi giữ khoá, vì request khác có thể vừa ghi. Không lấy được khoá thì coi như chưa thêm.
		return $this->whileLocked($key, function() use ($key, $value, $seconds) {
			$this->forgetRuntimeCopy($key);
			return $this->payload($key) === null && $this->put($key, $value, $seconds);
		}, fn() => false);
	}

	public function increment($key, $value = 1): int|bool {
		return $this->atomically($key, fn() => $this->incrementOrDecrement($key, $value, fn($current, $value) => $current + $value));
	}

	public function decrement($key, $value = 1): int|bool {
		return $this->atomically($key, fn() => $this->incrementOrDecrement($key, $value, fn($current, $value) => $current - $value));
	}

	public function forever($key, $value): bool {
		return $this->write($key, $value, 0, $this->foreverTtl());
	}

	/**
	 * Laravel 12 Cache::touch(): set a new expiration on an existing item.
	 */
	public function touch($key, $seconds): bool {
		$payload = $this->payload($key);

		if ($payload === null) {
			return false;
		}

		return $this->put($key, $payload['v'], $seconds);
	}

	public function forget($key): bool {
		$name = $this->transientKey($key);

		return (bool) ($this->network ? delete_site_transient($name) : delete_transient($name));
	}

	/**
	 * Remove every item of this plugin, never other plugins' transients.
	 */
	public function flush(): bool {
		if ($this->prefix === '') {
			return false; // Refuse to wipe every transient of the site.
		}

		if ($this->usingObjectCache()) {
			// Object caches can't delete by prefix: switch to a fresh key namespace.
			$this->namespaceVersion = CachePrefix::newVersion();
			$this->setRaw($this->versionKey(), $this->namespaceVersion, 0);
			return true;
		}

		global $wpdb;

		$valueLike   = $wpdb->esc_like($this->valuePrefix() . $this->prefix) . '%';
		$timeoutLike = $wpdb->esc_like($this->timeoutPrefix() . $this->prefix) . '%';

		if ($this->usesSitemeta()) {
			$result = $wpdb->query($wpdb->prepare(
				"DELETE FROM {$wpdb->sitemeta} WHERE site_id = %d AND (meta_key LIKE %s OR meta_key LIKE %s)",
				get_current_network_id(),
				$valueLike,
				$timeoutLike
			));
			$this->flushRuntimeCacheGroup('site-options');
		}
		else {
			$result = $wpdb->query($wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$valueLike,
				$timeoutLike
			));
			$this->flushRuntimeCacheGroup('options');
		}

		return $result !== false;
	}

	public function getPrefix(): string {
		return $this->prefix;
	}

	public function setPrefix(string $prefix): void {
		$this->prefix           = CachePrefix::keyPrefix($prefix);
		$this->base             = CachePrefix::base($prefix);
		$this->namespaceVersion = null;
	}

	/*
	 * Locks.
	 */

	public function lock($name, $seconds = 0, $owner = null): LockContract {
		if ($this->usingObjectCache()) {
			return new ObjectCacheLock($this->prefix . $name, $seconds, $owner, $this->lockGroup ?? $this->base . '_cache_locks');
		}

		return new TransientLock(
			$this->lockTable(),
			$this->prefix . 'lock' . CachePrefix::SEPARATOR,
			$name,
			$seconds,
			$owner,
			$this->lockLottery,
			$this->lockTimeout
		);
	}

	public function restoreLock($name, $owner): LockContract {
		return $this->lock($name, 0, $owner);
	}

	/*
	 * Internals.
	 */

	protected function payload($key): ?array {
		$raw = $this->getRaw($this->transientKey($key));

		if (!is_array($raw) || !array_key_exists('v', $raw)) {
			return null;
		}

		$expiresAt = (int) ($raw['e'] ?? 0);

		if ($expiresAt !== 0 && $expiresAt <= time()) {
			// Không xoá: request khác có thể vừa ghi giá trị mới vào đúng khoá này. WordPress tự dọn transient hết hạn mỗi ngày.
			$this->forgetRuntimeCopy($key);
			return null;
		}

		return ['v' => $raw['v'], 'e' => $expiresAt];
	}

	protected function write($key, $value, int $expiresAt, int $ttl): bool {
		$name    = $this->transientKey($key);
		$payload = ['v' => $value, 'e' => $expiresAt];

		if ($this->setRaw($name, $payload, $ttl)) {
			return true;
		}

		// update_option() returns false when the stored value is identical; that is still a success.
		return $this->getRaw($name) == $payload;
	}

	protected function incrementOrDecrement($key, $value, Closure $callback): int|bool {
		$this->forgetRuntimeCopy($key);

		$payload = $this->payload($key);

		if ($payload === null) {
			$new = $callback(0, (int) $value);
			return $this->forever($key, $new) ? $new : false;
		}

		$new = $callback((int) $payload['v'], (int) $value);
		$ttl = $payload['e'] === 0 ? $this->foreverTtl() : max(1, $payload['e'] - time());

		return $this->write($key, $new, $payload['e'], $ttl) ? $new : false;
	}

	/**
	 * Run a read-modify-write under a short lock (Laravel's DatabaseStore uses a transaction for this).
	 */
	protected function atomically($key, Closure $callback): mixed {
		return $this->atomicIncrements ? $this->whileLocked($key, $callback, $callback) : $callback();
	}

	/**
	 * $onTimeout: chạy khi request khác giữ khoá quá lâu.
	 */
	protected function whileLocked($key, Closure $callback, Closure $onTimeout): mixed {
		$lock = $this->lock('incr:' . $key, 10);

		if ($lock instanceof Lock) {
			$lock->betweenBlockedAttemptsSleepFor(10);
		}

		try {
			return $lock->block(3, $callback);
		}
		catch (LockTimeoutException $e) {
			return $onTimeout();
		}
	}

	protected function getRaw(string $name): mixed {
		if ($this->usingObjectCache()) {
			return $this->network ? get_site_transient($name) : get_transient($name);
		}

		// get_transient() xoá dòng hết hạn ngay khi đọc, có thể xoá nhầm giá trị mới của request khác. Hạn dùng đã có trong 'e'.
		$option = $this->valuePrefix() . $name;

		return $this->network ? get_site_option($option) : get_option($option);
	}

	protected function setRaw(string $name, $value, int $ttl): bool {
		return (bool) ($this->network ? set_site_transient($name, $value, $ttl) : set_transient($name, $value, $ttl));
	}

	protected function transientKey($key): string {
		$base = $this->prefix . $this->namespaceSegment();
		$full = $base . $key;

		// Transient names: 172 chars, site transient names: 167 chars.
		if (strlen($full) > ($this->network ? 167 : 172)) {
			$full = $base . 'h_' . sha1((string) $key);
		}

		return $full;
	}

	protected function namespaceSegment(): string {
		if (!$this->usingObjectCache()) {
			return '';
		}

		if ($this->namespaceVersion === null) {
			$version = $this->getRaw($this->versionKey());

			if (!is_string($version) || $version === '') {
				$version = CachePrefix::newVersion();
				$this->setRaw($this->versionKey(), $version, 0);
			}

			$this->namespaceVersion = $version;
		}

		return $this->namespaceVersion . CachePrefix::SEPARATOR;
	}

	protected function primeOptionCaches(array $keys): void {
		if (count($keys) < 2 || $this->usingObjectCache()) {
			return;
		}

		$names = [];
		foreach ($keys as $key) {
			$name    = $this->transientKey($key);
			$names[] = $this->valuePrefix() . $name;
			$names[] = $this->timeoutPrefix() . $name;
		}

		if ($this->usesSitemeta()) {
			if (function_exists('wp_prime_network_option_caches')) {
				wp_prime_network_option_caches(get_current_network_id(), $names);
			}
		}
		elseif (function_exists('wp_prime_option_caches')) {
			wp_prime_option_caches($names);
		}
	}

	/**
	 * WordPress nhớ giá trị đã đọc trong suốt request. Đang giữ khoá để tăng / giảm số đếm thì phải đọc lại từ nơi lưu,
	 * nếu không các request chạy cùng lúc sẽ cùng cộng từ một số cũ rồi ghi đè lên nhau.
	 */
	protected function forgetRuntimeCopy($key): void {
		$name = $this->transientKey($key);

		if ($this->usingObjectCache()) {
			// Tham số force: drop-in đọc lại từ Redis / Memcached thay vì bản đang nhớ.
			wp_cache_get($name, $this->objectCacheGroup(), true);
			return;
		}

		$names = [$this->timeoutPrefix() . $name, $this->valuePrefix() . $name];

		$this->usesSitemeta()
			? $this->forgetOptionCaches($names, 'site-options', get_current_network_id() . ':')
			: $this->forgetOptionCaches($names);
	}

	/**
	 * Clear WordPress' per-request option caches after writing rows directly.
	 */
	protected function forgetOptionCaches(array $names, string $group = 'options', string $keyPrefix = ''): void {
		foreach ($names as $name) {
			wp_cache_delete($keyPrefix . $name, $group);
		}

		$notOptions = wp_cache_get($keyPrefix . 'notoptions', $group);

		if (is_array($notOptions)) {
			$changed = false;

			foreach ($names as $name) {
				if (isset($notOptions[$name])) {
					unset($notOptions[$name]);
					$changed = true;
				}
			}

			if ($changed) {
				wp_cache_set($keyPrefix . 'notoptions', $notOptions, $group);
			}
		}
	}

	protected function flushRuntimeCacheGroup(string $group): void {
		if (function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
			wp_cache_flush_group($group);
		}
		elseif (function_exists('wp_cache_flush_runtime')) {
			wp_cache_flush_runtime();
		}
	}

	protected function lockTable(): string {
		global $wpdb;

		// Network cache: locks live in the main site's options table.
		if ($this->network && function_exists('is_multisite') && is_multisite()) {
			return $wpdb->get_blog_prefix(get_main_site_id()) . 'options';
		}

		return $wpdb->options;
	}

	protected function valuePrefix(): string {
		return $this->network ? '_site_transient_' : '_transient_';
	}

	protected function timeoutPrefix(): string {
		return $this->network ? '_site_transient_timeout_' : '_transient_timeout_';
	}

	protected function objectCacheGroup(): string {
		return $this->network ? 'site-transient' : 'transient';
	}

	protected function usesSitemeta(): bool {
		return $this->network && function_exists('is_multisite') && is_multisite();
	}

	protected function versionKey(): string {
		return $this->prefix . '_ns';
	}

	protected function foreverTtl(): int {
		return $this->usingObjectCache() ? 0 : static::FOREVER_FALLBACK;
	}

	protected function usingObjectCache(): bool {
		return function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache();
	}

}

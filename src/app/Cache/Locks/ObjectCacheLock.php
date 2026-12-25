<?php

namespace WPSPCORE\App\Cache\Locks;

use Illuminate\Cache\Lock;
use WPSPCORE\App\Cache\RuntimeExpiration;

/**
 * Lock on the WordPress object cache (wp_cache_add is atomic on Redis / Memcached drop-ins,
 * like Laravel's RedisLock / MemcachedLock).
 *
 * Without a persistent object cache the lock only lives for the current request.
 */
class ObjectCacheLock extends Lock {

	protected string $group;

	public function __construct($name, $seconds, $owner = null, string $group = 'wpsp_cache_locks') {
		parent::__construct($name, $seconds, $owner);
		$this->group = $group;
	}

	public function acquire(): bool {
		$seconds = max(0, (int) $this->seconds);

		RuntimeExpiration::purge($this->name, $this->group);

		if (!wp_cache_add($this->name, $this->owner, $this->group, $seconds)) {
			return false;
		}

		RuntimeExpiration::remember($this->name, $this->group, $seconds);

		return true;
	}

	public function release(): bool {
		if (!$this->isOwnedByCurrentProcess()) {
			return false;
		}

		RuntimeExpiration::forget($this->name, $this->group);

		return (bool) wp_cache_delete($this->name, $this->group);
	}

	public function forceRelease(): void {
		RuntimeExpiration::forget($this->name, $this->group);
		wp_cache_delete($this->name, $this->group);
	}

	protected function getCurrentOwner(): ?string {
		$found = false;
		$owner = RuntimeExpiration::get($this->name, $this->group, $found);

		return ($found && $owner !== false) ? (string) $owner : null;
	}

	public function getGroup(): string {
		return $this->group;
	}

}

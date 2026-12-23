<?php

namespace WPSPCORELITE\App\Cache;

class RateLimiter extends \Illuminate\Cache\RateLimiter {

	/** @return string[] Tên các limiter đã khai báo bằng for(). */
	public function limiters(): array {
		return array_keys($this->limiters);
	}

	public function getCache() {
		return $this->cache;
	}

}

<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiter as IlluminateRateLimiter;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\RateLimiter
 */
abstract class RateLimiter extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateRateLimiter $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateRateLimiter {
		return $this->facade;
	}

	public function setFacade() {
		/** @var CacheManager $cacheManager */
		$this->facade = $this->funcs->_getApplication(IlluminateRateLimiter::class);
	}

}

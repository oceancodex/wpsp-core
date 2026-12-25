<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Cache\CacheManager as IlluminateCache;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Cache
 */
abstract class Cache extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateCache $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateCache {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('cache');
	}

}

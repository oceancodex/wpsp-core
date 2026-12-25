<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Redis\RedisManager as IlluminateRedis;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Redis
 */
abstract class Redis extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateRedis $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateRedis {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('redis');
	}

}

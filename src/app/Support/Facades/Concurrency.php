<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Concurrency\ConcurrencyManager as IlluminateConcurrency;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Concurrency
 */
abstract class Concurrency extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateConcurrency $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateConcurrency {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateConcurrency::class);
	}

}

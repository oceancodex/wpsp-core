<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Testing\ParallelTesting as IlluminateParallelTesting;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\ParallelTesting
 */
abstract class ParallelTesting extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateParallelTesting $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateParallelTesting {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateParallelTesting::class);
	}

}

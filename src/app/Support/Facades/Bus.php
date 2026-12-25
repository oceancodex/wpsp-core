<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Bus\Dispatcher as IlluminateBus;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Bus
 */
abstract class Bus extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateBus $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateBus {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateBus::class);
	}

}

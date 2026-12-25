<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Auth\Access\Gate as IlluminateGate;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Gate
 */
abstract class Gate extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateGate $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateGate {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateGate::class);
	}

}

<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Debug\ExceptionHandler as IlluminateExceptions;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Exceptions
 */
abstract class Exceptions extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateExceptions $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateExceptions {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateExceptions::class);
	}

}

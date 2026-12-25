<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Support\DateFactory as IlluminateDate;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Date
 */
abstract class Date extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateDate $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateDate {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('date');
	}

}

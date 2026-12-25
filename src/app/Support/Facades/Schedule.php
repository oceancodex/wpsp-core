<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Console\Scheduling\Schedule as IlluminateSchedule;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Schedule
 */
abstract class Schedule extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateSchedule $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateSchedule {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateSchedule::class);
	}

}

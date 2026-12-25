<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Log\LogManager as IlluminateLog;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Log
 */
abstract class Log extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateLog $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateLog {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('log');
	}

}

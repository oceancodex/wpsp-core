<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Process\Factory as IlluminateProcess;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Process
 */
abstract class Process extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateProcess $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateProcess {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateProcess::class);
	}

}

<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Queue\QueueManager as IlluminateQueue;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Queue
 */
abstract class Queue extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateQueue $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateQueue {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('queue');
	}

}

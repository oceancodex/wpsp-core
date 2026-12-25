<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Events\Dispatcher as IlluminateEvent;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Event
 */
abstract class Event extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateEvent $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateEvent {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('events');
	}

}

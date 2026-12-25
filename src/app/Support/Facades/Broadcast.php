<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Broadcasting\Factory as IlluminateBroadcast;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Broadcast
 */
abstract class Broadcast extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateBroadcast $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateBroadcast {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateBroadcast::class);
	}

}

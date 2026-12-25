<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Notifications\Factory as IlluminateNotification;
use Illuminate\Notifications\ChannelManager;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Notification
 */
abstract class Notification extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateNotification $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateNotification {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(ChannelManager::class);
	}

}

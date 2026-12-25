<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Session\SessionManager as IlluminateSession;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Session
 */
abstract class Session extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateSession $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateSession {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('session');
	}

}

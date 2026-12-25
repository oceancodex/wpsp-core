<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Routing\Redirector as IlluminateRedirect;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Redirect
 */
abstract class Redirect extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateRedirect $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateRedirect {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('redirect');
	}

}

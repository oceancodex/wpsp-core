<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Cookie\CookieJar as IlluminateCookie;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Cookie
 */
abstract class Cookie extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateCookie $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateCookie {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('cookie');
	}

}

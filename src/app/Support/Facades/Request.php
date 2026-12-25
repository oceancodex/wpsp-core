<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Http\Request as RequestCore;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Request
 */
abstract class Request extends BaseInstances {

	use ForwardsToLaravel;

	private ?RequestCore $facade;

	/*
	 *
	 */

	public function getFacade(): ?RequestCore {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('request');
	}

}

<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Http\Client\Factory as IlluminateHttp;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Http
 */
abstract class Http extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateHttp $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateHttp {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateHttp::class);
	}

}

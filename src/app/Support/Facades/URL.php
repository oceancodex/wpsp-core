<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Routing\UrlGenerator as IlluminateUrl;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\URL
 */
abstract class URL extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateUrl $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateUrl {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('url');
	}

}

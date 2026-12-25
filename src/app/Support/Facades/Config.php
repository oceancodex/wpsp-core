<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Config\Repository as IlluminateConfig;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Config
 */
abstract class Config extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateConfig $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateConfig {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('config');
	}

}

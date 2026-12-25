<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Foundation\Cloud\CloudManager as IlluminateCloud;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Cloud
 */
abstract class Cloud extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateCloud $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateCloud {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateCloud::class);
	}

}

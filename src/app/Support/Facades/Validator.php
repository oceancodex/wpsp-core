<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Validation\Factory as IlluminateValidator;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Validator
 */
abstract class Validator extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateValidator $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateValidator {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('validator');
	}

}

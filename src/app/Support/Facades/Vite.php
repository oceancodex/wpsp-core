<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Foundation\Vite as IlluminateVite;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Vite
 */
abstract class Vite extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateVite $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateVite {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateVite::class);
	}

}

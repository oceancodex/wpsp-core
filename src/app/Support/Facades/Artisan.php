<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Console\Kernel as IlluminateArtisan;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Artisan
 */
abstract class Artisan extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateArtisan $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateArtisan {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateArtisan::class);
	}

}

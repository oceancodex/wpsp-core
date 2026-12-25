<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Foundation\Application;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\App
 */
abstract class App extends BaseInstances {

	use ForwardsToLaravel;

	private ?Application $facade;

	/*
	 *
	 */

	public function getFacade(): ?Application {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication();
	}

}

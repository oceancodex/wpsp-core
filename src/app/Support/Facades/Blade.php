<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\View\Compilers\BladeCompiler as IlluminateBlade;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Blade
 */
abstract class Blade extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateBlade $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateBlade {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('blade.compiler');
	}

}

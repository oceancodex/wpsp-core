<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Translation\Translator as IlluminateLang;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Lang
 */
abstract class Lang extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateLang $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateLang {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('translator');
	}

}

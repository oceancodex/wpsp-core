<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Log\Context\Repository as IlluminateContext;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Context
 */
abstract class Context extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateContext $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateContext {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateContext::class);
	}

}

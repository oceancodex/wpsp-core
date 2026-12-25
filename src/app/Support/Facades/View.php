<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\View\Factory as IlluminateView;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\View
 */
abstract class View extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateView $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateView {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('view');
	}

}

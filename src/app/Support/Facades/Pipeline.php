<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Pipeline\Pipeline as IlluminatePipeline;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Pipeline
 */
abstract class Pipeline extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminatePipeline $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminatePipeline {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('pipeline');
	}

}

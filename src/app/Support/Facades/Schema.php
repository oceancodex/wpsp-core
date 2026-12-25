<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Database\Schema\Builder as IlluminateSchema;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Schema
 */
abstract class Schema extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateSchema $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateSchema {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('db.schema');
	}

}

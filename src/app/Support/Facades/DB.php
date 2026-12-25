<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Database\DatabaseManager as IlluminateDB;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\DB
 */
abstract class DB extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateDB $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateDB {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('db');
	}

}

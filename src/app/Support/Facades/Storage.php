<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Filesystem\FilesystemManager as IlluminateStorage;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Storage
 */
abstract class Storage extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateStorage $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateStorage {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('filesystem');
	}

}

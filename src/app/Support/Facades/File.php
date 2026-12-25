<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Filesystem\Filesystem as IlluminateFile;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\File
 */
abstract class File extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateFile $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateFile {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('files');
	}

}

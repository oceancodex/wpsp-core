<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Hashing\HashManager as IlluminateHash;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Hash
 */
abstract class Hash extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateHash $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateHash {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('hash');
	}

}

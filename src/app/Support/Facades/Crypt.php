<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Encryption\Encrypter as IlluminateCrypt;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Crypt
 */
abstract class Crypt extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateCrypt $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateCrypt {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('encrypter');
	}

}

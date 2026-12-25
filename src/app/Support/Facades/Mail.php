<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Mail\Factory as IlluminateMail;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Mail
 */
abstract class Mail extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateMail $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateMail {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('mail.manager');
	}

}

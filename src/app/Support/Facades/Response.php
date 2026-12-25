<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Routing\ResponseFactory;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Response
 */
abstract class Response extends BaseInstances {

	use ForwardsToLaravel;

	private ?ResponseFactory $facade;

	/*
	 *
	 */

	public function getFacade(): ?ResponseFactory {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(\Illuminate\Contracts\Routing\ResponseFactory::class);
	}

}

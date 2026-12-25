<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Image\ImageManager as IlluminateImage;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Image
 */
abstract class Image extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateImage $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateImage {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('image');
	}

}

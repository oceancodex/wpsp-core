<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Foundation\MaintenanceModeManager as IlluminateMaintenanceMode;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\MaintenanceMode
 */
abstract class MaintenanceMode extends BaseInstances {

	use ForwardsToLaravel;

	private ?IlluminateMaintenanceMode $facade;

	/*
	 *
	 */

	public function getFacade(): ?IlluminateMaintenanceMode {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication(IlluminateMaintenanceMode::class);
	}

}

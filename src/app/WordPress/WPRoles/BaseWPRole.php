<?php

namespace WPSPCORE\App\WordPress\WPRoles;

use WPSPCORE\App\Traits\ObjectToArrayTrait;
use WPSPCORE\BaseInstances;

abstract class BaseWPRole extends BaseInstances {

	use ObjectToArrayTrait;

	public $role              = null;
	public $display_name      = null;
	public $capabilities      = [];

	public $callback_function = null;

	/*
	 *
	 */

	public function afterConstruct() {
		$this->overrideCallbackFunction($this->extraParams['callback_function'] ?? null);
		$this->overrideRole($this->extraParams['full_path'] ?? null);
	}

	/*
	 *
	 */

	private function overrideCallbackFunction($callback_function = null) {
		if ($callback_function && $this->callback_function === null) {
			$this->callback_function = $callback_function;
		}
	}

	private function overrideRole($role = null) {
		if ($role && !$this->role) {
			$this->role = $role;
		}
	}

	/*
	 *
	 */

	public function init($role = null) {
		$role = $this->role ?? $role;
		if ($role) {
			$exitsRole = get_role($role);

			if ($exitsRole) {
				$role = $exitsRole;
			}
			else {
				$role = add_role(
					$role,
					$this->display_name ?? $this->role
				);
			}

			if ($role) {
				// Nhận cả hai cách khai báo: ['read', 'edit_posts'] và cách của WordPress ['read' => true, 'edit_posts' => false].
				foreach ($this->capabilities as $key => $capability) {
					if (is_string($key) && (is_bool($capability) || is_numeric($capability))) {
						$grant = (bool)$capability;
						if (($role->capabilities[$key] ?? null) !== $grant) {
							$role->add_cap($key, $grant);
						}
					}
					elseif (!$role->has_cap($capability)) {
						$role->add_cap($capability);
					}
				}
				$role->add_cap('_role_bookmark_' . $this->funcs->_getAppShortName());
			}
		}
	}

}
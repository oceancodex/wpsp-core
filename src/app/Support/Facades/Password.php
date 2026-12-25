<?php

namespace WPSPCORE\App\Support\Facades;

use Illuminate\Contracts\Auth\PasswordBroker;
use WPSPCORE\App\Support\Facades\Concerns\ForwardsToLaravel;
use WPSPCORE\BaseInstances;

/**
 * @mixin \Illuminate\Support\Facades\Password
 */
abstract class Password extends BaseInstances {

	use ForwardsToLaravel;

	private $facade;

	/*
	 *
	 */

	const ResetLinkSent   = PasswordBroker::RESET_LINK_SENT;
	const PasswordReset   = PasswordBroker::PASSWORD_RESET;
	const InvalidUser     = PasswordBroker::INVALID_USER;
	const InvalidToken    = PasswordBroker::INVALID_TOKEN;
	const ResetThrottled  = PasswordBroker::RESET_THROTTLED;
	const RESET_LINK_SENT = PasswordBroker::RESET_LINK_SENT;
	const PASSWORD_RESET  = PasswordBroker::PASSWORD_RESET;
	const INVALID_USER    = PasswordBroker::INVALID_USER;
	const INVALID_TOKEN   = PasswordBroker::INVALID_TOKEN;
	const RESET_THROTTLED = PasswordBroker::RESET_THROTTLED;

	/*
	 *
	 */

	public function getFacade() {
		return $this->facade;
	}

	public function setFacade() {
		$this->facade = $this->funcs->_getApplication('auth.password');
	}

}

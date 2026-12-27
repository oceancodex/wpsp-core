<?php

namespace WPSPCORE;

use WPSPCORE\App\Traits\BaseInstancesTrait;

// Cho phép gán thuộc tính chưa khai báo ở mọi class con: PHP 8.2 trở lên báo Deprecated, PHP 9 sẽ là lỗi.
#[\AllowDynamicProperties]
abstract class BaseInstances {

	use BaseInstancesTrait;

	/*
	 *
	 */

	public function __construct($mainPath = null, $rootNamespace = null, $prefixEnv = null, $extraParams = []) {
		$this->baseInstanceConstruct($mainPath, $rootNamespace, $prefixEnv, $extraParams);
	}

	/*
	 *
	 */

	public function __set($name, $value) {
		@$this->{$name} = $value;
	}

	public function __get($name) {
		return $this->{$name} ?? null;
	}

}
<?php

namespace WPSPCORELITE\App\Config;

use Illuminate\Config\Repository;

/**
 * Bản LITE dùng hassankhan/config để có config như Laravel. Ở đây Laravel đã có sẵn, nên chỉ đọc cùng thư mục config.
 */
class Config extends Repository {

	public $funcs         = null;
	public $mainPath      = null;
	public $rootNamespace = null;
	public $prefixEnv     = null;

	public function __construct($mainPath = null, $rootNamespace = null, $prefixEnv = null, $extraParams = []) {
		$this->mainPath = $mainPath;
		if (method_exists($this, 'beforeInstanceConstruct')) {
			$this->beforeInstanceConstruct();
		}

		parent::__construct();
		$this->reload();
	}

	/** Nạp thêm 1 file config vào key chỉ định. */
	public function loadFile($file, $key = null) {
		$key     = $key ?: pathinfo($file, PATHINFO_FILENAME);
		$data    = (array)require $file;
		$current = $this->get($key);

		$this->set($key, is_array($current) ? array_replace_recursive($current, $data) : $data);

		return $this;
	}

	/** Thêm thư mục config. Thư mục thêm sau ghi đè giá trị trùng của thư mục trước. */
	public function addPath($path) {
		foreach (glob(rtrim($path, '/\\') . '/*.php') ?: [] as $file) {
			$this->loadFile($file);
		}

		return $this;
	}

	/** Lấy lại config hiện tại của Application (đã gồm giá trị mặc định của Laravel). */
	public function reload() {
		$config = $this->funcs?->_getApplication('config');

		if ($config instanceof Repository && $config !== $this) {
			$this->items = $config->all();
		}
		elseif ($this->mainPath) {
			$this->items = [];
			$this->addPath($this->mainPath . '/config');
		}

		return $this;
	}

}

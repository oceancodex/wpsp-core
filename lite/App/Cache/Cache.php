<?php

namespace WPSPCORELITE\App\Cache;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Container\Container;
use WPSPCORE\App\Cache\WordPressDrivers;

class Cache extends CacheManager {

	public $funcs         = null;
	public $mainPath      = null;
	public $rootNamespace = null;
	public $prefixEnv     = null;

	/**
	 * Container truyền vào Application. Cache::instance() (InstancesTrait) truyền vào mainPath, rootNamespace, prefixEnv.
	 */
	public function __construct($app = null, $rootNamespace = null, $prefixEnv = null, $extraParams = []) {
		if (!$app instanceof Container) {
			if (method_exists($this, 'beforeInstanceConstruct')) {
				$this->beforeInstanceConstruct();
			}
			$app = $this->funcs?->_getApplication() ?? \Illuminate\Container\Container::getInstance();
		}

		parent::__construct($app);

		WordPressDrivers::register($this);
	}

	/** Như của Laravel, thêm tags(). */
	protected function createFileDriver(array $config) {
		$store = new TaggableFileStore(
			$this->app['files'],
			$config['path'],
			$config['permission'] ?? null,
			$this->app['config']->get('cache.serializable_classes')
		);

		return $this->repository($store->setLockDirectory($config['lock_path'] ?? null), $config);
	}

}

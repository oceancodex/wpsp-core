<?php

namespace WPSPCORE\App\Cache;

use Illuminate\Cache\CacheManager;
use WPSPCORE\App\Cache\Stores\ObjectCacheStore;
use WPSPCORE\App\Cache\Stores\PhpFastCacheStore;
use WPSPCORE\App\Cache\Stores\RedisStore;
use WPSPCORE\App\Cache\Stores\TransientStore;

/**
 * Thêm driver cache của WordPress vào Cache của Laravel, cùng cấu hình với bản LITE:
 *
 *     // config/cache.php
 *     'stores' => [
 *         'transient'    => ['driver' => 'transient', 'network' => false],
 *         'object'       => ['driver' => 'object'],
 *         'phpfastcache' => ['driver' => 'phpfastcache', 'phpfastcache_driver' => 'Files'],   // cần phpfastcache/phpfastcache
 *     ],
 */
class WordPressDrivers {

	/** Driver phpfastcache lưu bằng file: mỗi plugin một thư mục riêng. */
	protected const PATH_DRIVERS = ['files', 'sqlite', 'leveldb'];

	/** Laravel gắn lại closure vào CacheManager, nên bên trong closure phải gọi WordPressDrivers:: thay vì static::. */
	public static function register(CacheManager $cache): void {
		$cache->extend('transient', fn($app, $config) => $cache->repository(
			new TransientStore(WordPressDrivers::prefix($app, $config), $config),
			$config
		));

		$cache->extend('object', fn($app, $config) => $cache->repository(
			new ObjectCacheStore(WordPressDrivers::prefix($app, $config), $config['group'] ?? null, $config['lock_group'] ?? null),
			$config
		));

		// Thay driver redis của Laravel: xóa cache chỉ xóa key của plugin này. $this là CacheManager.
		$cache->extend('redis', function($app, $config) {
			$connection = $config['connection'] ?? 'default';

			$store = new RedisStore(
				$app['redis'],
				$this->getPrefix($config),
				$connection,
				method_exists($this, 'getSerializableClasses') ? $this->getSerializableClasses($config) : null
			);

			return $this->repository($store->setLockConnection($config['lock_connection'] ?? $connection), $config);
		});

		$cache->extend('phpfastcache', fn($app, $config) => $cache->repository(
			WordPressDrivers::phpFastCacheStore(WordPressDrivers::prefix($app, $config), $config),
			$config
		));
	}

	/**
	 * Prefix của store → prefix chung → tên thư mục plugin, nên hai plugin không bao giờ dùng chung key.
	 */
	public static function prefix($app, array $config): string {
		foreach ([$config['prefix'] ?? null, $app['config']->get('cache.prefix')] as $prefix) {
			if (is_string($prefix) && trim($prefix) !== '') {
				return $prefix;
			}
		}

		return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(basename($app->basePath()))), '_') . '_';
	}

	public static function phpFastCacheStore(string $prefix, array $config): PhpFastCacheStore {
		if (!class_exists(\Phpfastcache\CacheManager::class)) {
			throw new \RuntimeException('Cache store [' . ($config['store'] ?? 'phpfastcache') . '] requires "composer require phpfastcache/phpfastcache".');
		}

		$driver     = (string)($config['phpfastcache_driver'] ?? 'Files');
		$pathDriver = in_array(strtolower($driver), static::PATH_DRIVERS, true);
		$pool       = $config['pool'] ?? null;

		if ($pool instanceof \Closure) {
			$pool = $pool($config);
		}

		if ($pool) {
			// Pool do plugin đưa vào có thể đang dùng chung → không được clear().
			$pathDriver = false;
		}
		else {
			$options = $config['options'] ?? [];

			if (is_array($options)) {
				if ($pathDriver) {
					$root = rtrim(($options['path'] ?? '') ?: WP_CONTENT_DIR . '/cache', '/\\');

					$options['path'] = $root . '/' . CachePrefix::base($prefix) . '/' . strtolower($driver);
					// Web và WP-CLI / cron dùng chung một thư mục.
					$options['securityKey'] ??= CachePrefix::base($prefix);
				}

				// phpfastcache giữ item trong bộ nhớ và không kiểm tra lại TTL, nên tiến trình chạy lâu đọc phải giá trị cũ.
				$options['useStaticItemCaching'] ??= false;

				$class   = '\\Phpfastcache\\Drivers\\' . ucfirst($driver) . '\\Config';
				$class   = class_exists($class) ? $class : \Phpfastcache\Config\ConfigurationOption::class;
				$options = new $class($options);
			}

			$pool = \Phpfastcache\CacheManager::getInstance($driver, $options, $config['instance_id'] ?? null);
		}

		return new PhpFastCacheStore(
			$pool,
			$prefix,
			$pathDriver ? PhpFastCacheStore::FLUSH_CLEAR : PhpFastCacheStore::FLUSH_NAMESPACE,
			(bool)($config['purge_on_flush'] ?? true)
		);
	}

}

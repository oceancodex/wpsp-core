<?php

namespace WPSPCORE;

/**
 * Ánh xạ tên class của bản LITE (WPSPCORELITE\...) sang class tương ứng của WPSPCORE / Laravel, theo thứ tự:
 *
 * 1. File riêng trong thư mục này: WPSPCORELITE\WPSP → lite/WPSP.php (class cần hành vi khác WPSPCORE).
 * 2. LARAVEL: class mà bản LITE tự viết lại để thay Illuminate → trả về đúng class của Laravel.
 * 3. Còn lại: cùng tên trong WPSPCORE, vd: WPSPCORELITE\App\WordPress\AdminPages\BaseAdminPage.
 */
final class LiteBridge {

	private const PREFIX = 'WPSPCORELITE\\';

	private const LARAVEL = [
		'App\Auth\Access\AuthorizationException'         => \Illuminate\Auth\Access\AuthorizationException::class,
		'App\Auth\Access\HandlesAuthorization'           => \Illuminate\Auth\Access\HandlesAuthorization::class,
		'App\Auth\Access\Response'                       => \Illuminate\Auth\Access\Response::class,
		'App\Auth\AuthManager'                           => \Illuminate\Auth\AuthManager::class,
		'App\Cache\CacheManager'                         => \Illuminate\Cache\CacheManager::class,
		'App\Cache\Concerns\Macroable'                   => \Illuminate\Support\Traits\Macroable::class,
		'App\Cache\Concerns\RetrievesMultipleKeys'       => \Illuminate\Cache\RetrievesMultipleKeys::class,
		'App\Cache\Contracts\Factory'                    => \Illuminate\Contracts\Cache\Factory::class,
		'App\Cache\Contracts\Lock'                       => \Illuminate\Contracts\Cache\Lock::class,
		'App\Cache\Contracts\LockProvider'               => \Illuminate\Contracts\Cache\LockProvider::class,
		'App\Cache\Contracts\Repository'                 => \Illuminate\Contracts\Cache\Repository::class,
		'App\Cache\Contracts\Store'                      => \Illuminate\Contracts\Cache\Store::class,
		'App\Cache\Events\Dispatcher'                    => \Illuminate\Events\Dispatcher::class,
		'App\Cache\Exceptions\InvalidArgumentException'  => \InvalidArgumentException::class,
		'App\Cache\Exceptions\LockTimeoutException'      => \Illuminate\Contracts\Cache\LockTimeoutException::class,
		'App\Cache\Locks\ArrayLock'                      => \Illuminate\Cache\ArrayLock::class,
		'App\Cache\Locks\CacheLock'                      => \Illuminate\Cache\CacheLock::class,
		'App\Cache\Locks\FileLock'                       => \Illuminate\Cache\FileLock::class,
		'App\Cache\Locks\Lock'                           => \Illuminate\Cache\Lock::class,
		'App\Cache\Locks\NoLock'                         => \Illuminate\Cache\NoLock::class,
		'App\Cache\Repository'                           => \Illuminate\Cache\Repository::class,
		'App\Cache\Stores\ArrayStore'                    => \Illuminate\Cache\ArrayStore::class,
		'App\Cache\Stores\FailoverStore'                 => \Illuminate\Cache\FailoverStore::class,
		'App\Cache\Stores\FileStore'                     => \Illuminate\Cache\FileStore::class,
		'App\Cache\Stores\MemoizedStore'                 => \Illuminate\Cache\MemoizedStore::class,
		'App\Cache\Stores\NullStore'                     => \Illuminate\Cache\NullStore::class,
		'App\Cache\Stores\TaggableStore'                 => \Illuminate\Cache\TaggableStore::class,
		'App\Cache\TagSet'                               => \Illuminate\Cache\TagSet::class,
		'App\Cache\TaggedCache'                          => \Illuminate\Cache\TaggedCache::class,
		'App\Commands'                                   => \Illuminate\Foundation\Console\Kernel::class,
		'App\Config\LoadConfiguration'                   => \Illuminate\Foundation\Bootstrap\LoadConfiguration::class,
		'App\Config\Repository'                          => \Illuminate\Config\Repository::class,
		'App\Console\Command'                            => \Illuminate\Console\Command::class,
		'App\Container'                                  => \Illuminate\Container\Container::class,
		'App\ContainerException'                         => \Illuminate\Contracts\Container\BindingResolutionException::class,
		'App\Database\ModelNotFoundException'            => \Illuminate\Database\Eloquent\ModelNotFoundException::class,
		'App\DefaultProviders'                           => \Illuminate\Support\DefaultProviders::class,
		'App\DeferrableProvider'                         => \Illuminate\Contracts\Support\DeferrableProvider::class,
		'App\Filesystem\FileNotFoundException'           => \Illuminate\Contracts\Filesystem\FileNotFoundException::class,
		'App\Filesystem\Filesystem'                      => \Illuminate\Filesystem\Filesystem::class,
		'App\Filesystem\LockTimeoutException'            => \Illuminate\Contracts\Filesystem\LockTimeoutException::class,
		'App\Filesystem\LockableFile'                    => \Illuminate\Filesystem\LockableFile::class,
		'App\Filesystem\Macroable'                       => \Illuminate\Support\Traits\Macroable::class,
		'App\Filesystem\SplFileInfo'                     => \Symfony\Component\Finder\SplFileInfo::class,
		'App\Http\Arr'                                   => \Illuminate\Support\Arr::class,
		'App\Http\Exceptions\ThrottleRequestsException'  => \Illuminate\Http\Exceptions\ThrottleRequestsException::class,
		'App\Http\FileBag'                               => \Symfony\Component\HttpFoundation\FileBag::class,
		'App\Http\FormRequest'                           => \Illuminate\Foundation\Http\FormRequest::class,
		'App\Http\HeaderBag'                             => \Symfony\Component\HttpFoundation\HeaderBag::class,
		'App\Http\IpUtils'                               => \Symfony\Component\HttpFoundation\IpUtils::class,
		'App\Http\Middleware\ThrottleRequests'           => \WPSPCORE\App\Http\Middleware\ThrottleRequests::class,
		'App\Http\ParameterBag'                          => \Symfony\Component\HttpFoundation\ParameterBag::class,
		'App\Http\Request'                               => \Illuminate\Http\Request::class,
		'App\Http\SuspiciousOperationException'          => \Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException::class,
		'App\Http\UploadedFile'                          => \Illuminate\Http\UploadedFile::class,
		'App\Http\Uri'                                   => \Illuminate\Support\Uri::class,
		'App\Http\UriQueryString'                        => \Illuminate\Support\UriQueryString::class,
		'App\ServiceProvider'                            => \Illuminate\Support\ServiceProvider::class,
		'App\Support\Facades\Facade'                     => \Illuminate\Support\Facades\Facade::class,
		'App\Support\MessageBag'                         => \Illuminate\Support\MessageBag::class,
		'App\Validation\ValidationException'             => \Illuminate\Validation\ValidationException::class,
		'App\Validation\Validator'                       => \Illuminate\Validation\Validator::class,
		'App\View\Factory'                               => \Illuminate\View\Factory::class,
		'App\View\View'                                  => \Illuminate\View\View::class,
	];

	/** Cả một namespace đi theo Laravel. */
	private const LARAVEL_NAMESPACES = [
		'App\Cache\Events\\'       => 'Illuminate\Cache\Events\\',
		'App\Cache\RateLimiting\\' => 'Illuminate\Cache\RateLimiting\\',
	];

	/**
	 * PHP không gọi autoload khi kiểm tra kiểu tham số, "catch" và "instanceof". Object của các class này do
	 * WPSPCORE / Laravel tạo ra, nên tên LITE phải có sẵn trước, nếu không sẽ gặp TypeError hoặc catch bị bỏ qua.
	 */
	private const EAGER = [
		'Funcs',
		'BaseInstances',
		'App\Auth\Access\AuthorizationException',
		'App\Auth\Access\Response',
		'App\Auth\AuthManager',
		'App\Cache\CacheManager',
		'App\Cache\Contracts\Lock',
		'App\Cache\Contracts\Repository',
		'App\Cache\Contracts\Store',
		'App\Cache\Exceptions\LockTimeoutException',
		'App\Cache\RateLimiting\Limit',
		'App\Cache\Repository',
		'App\Commands',
		'App\Config\Repository',
		'App\Container',
		'App\ContainerException',
		'App\Database\ModelNotFoundException',
		'App\Filesystem\FileNotFoundException',
		'App\Filesystem\Filesystem',
		'App\Http\Exceptions\ThrottleRequestsException',
		'App\Http\Request',
		'App\Http\UploadedFile',
		'App\Routes\RouteData',
		'App\Routes\RouteManager',
		'App\Routes\RouteMap',
		'App\Support\MessageBag',
		'App\Validation\ValidationException',
		'App\Validation\Validator',
		'App\View\Factory',
		'App\View\View',
	];

	/** Đã có class WPSPCORELITE\... nào được lấy từ đây chưa. */
	private static bool $active = false;

	/*
	 *
	 */

	public static function load(string $class): void {
		if (!str_starts_with($class, self::PREFIX)) {
			return;
		}

		if (!self::$active) {
			// Có core-lite thật (plugin LITE khác trên cùng website) → nhường cho nó, không trộn hai bản.
			if (self::coreLiteInstalled()) {
				return;
			}
			self::$active = true;
			self::activate();
		}

		self::resolve(substr($class, strlen(self::PREFIX)));
	}

	/** Plugin LITE có đang chạy trên WPSPCORE không. */
	public static function active(): bool {
		return self::$active;
	}

	/*
	 *
	 */

	private static function resolve(string $name): void {
		$lite = self::PREFIX . $name;

		if (class_exists($lite, false) || interface_exists($lite, false) || trait_exists($lite, false)) {
			return;
		}

		$file = __DIR__ . '/' . str_replace('\\', '/', $name) . '.php';
		if (is_file($file)) {
			require_once $file;
			return;
		}

		$target = self::LARAVEL[$name] ?? null;

		if (!$target) {
			$target = 'WPSPCORE\\' . $name;
			foreach (self::LARAVEL_NAMESPACES as $from => $to) {
				if (str_starts_with($name, $from)) {
					$target = $to . substr($name, strlen($from));
				}
			}
		}

		if (class_exists($target) || interface_exists($target) || trait_exists($target)) {
			class_alias($target, $lite);
		}
	}

	private static function activate(): void {
		foreach (self::EAGER as $name) {
			self::resolve($name);
		}

		// Tên class là toàn cục: plugin LITE nạp sau sẽ dùng chung các class ở đây. Nạp đủ ngay từ đầu để plugin đó chạy
		// trọn vẹn trên WPSPCORE, thay vì nửa WPSPCORE nửa core-lite.
		$packages = self::otherLitePackages();

		if ($packages) {
			// Composer của plugin nạp sau tự chen lên đầu hàng đợi → sau mỗi plugin, đưa cầu nối này lên lại đầu.
			add_action('plugin_loaded', static function() {
				spl_autoload_unregister([self::class, 'load']);
				spl_autoload_register([self::class, 'load'], true, true);
			});
		}

		foreach ($packages as $source) {
			foreach (['/WPSP.php', '/Funcs.php', '/BaseInstances.php'] as $file) {
				self::resolve(basename($file, '.php'));
			}

			$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source . '/app', \FilesystemIterator::SKIP_DOTS));
			foreach ($files as $file) {
				if ($file->getExtension() === 'php' && ctype_upper($file->getFilename()[0]) && !str_contains($file->getPathname(), 'Stubs')) {
					try {
						self::resolve(strtr(substr($file->getPathname(), strlen($source) + 1, -4), ['/' => '\\', 'app/' => 'App\\', 'app\\' => 'App\\']));
					}
					catch (\Error) {
						// Class cha chưa được WordPress nạp (WP_List_Table, WP_Customize_Control) → để lần dùng đầu tiên.
					}
				}
			}
		}
	}

	private static function coreLiteInstalled(): bool {
		return class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('oceancodex/wpsp-core-lite');
	}

	/** @return string[] Thư mục src của core-lite trong các plugin đang kích hoạt. */
	private static function otherLitePackages(): array {
		if (!function_exists('get_option') || !defined('WP_PLUGIN_DIR')) {
			return [];
		}

		$plugins = (array)get_option('active_plugins', []);
		if (is_multisite()) {
			$plugins = array_merge($plugins, array_keys((array)get_site_option('active_sitewide_plugins', [])));
		}

		$packages = [];
		foreach ($plugins as $plugin) {
			$source = WP_PLUGIN_DIR . '/' . dirname((string)$plugin) . '/vendor/oceancodex/wpsp-core-lite/src';
			if (is_dir($source . '/app')) {
				$packages[] = $source;
			}
		}

		return array_slice($packages, 0, 1);
	}

}

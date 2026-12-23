<?php

namespace WPSPCORELITE;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\View\Factory as ViewFactory;

/**
 * WPSPCORE cho plugin viết trên bản LITE: đầy đủ Laravel, và giữ các quy ước của LITE mà Laravel không có sẵn
 * (tự nạp app/Providers, chạy được khi không có .env và chỉ có vài file config...).
 */
abstract class WPSP extends \WPSPCORE\WPSP {

	protected function applicationClass(): string {
		return App\Application::class;
	}

	public function getCustomProviders() {
		return array_merge(
			$this->getConfig('providers'),
			$this->funcs->_getAllClassesInDir(
				$this->funcs->_getAppPath('/Providers'),
				$this->funcs->_getRootNamespace() . '\App\Providers'
			)
		);
	}

	public function bootstrap() {
		$app = $this->application;

		(new LoadEnvironmentVariables)->bootstrap($app);
		(new LoadConfiguration)->bootstrap($app);
		(new LiteConfiguration($app))->apply();
		(new RegisterFacades)->bootstrap($app);
		(new RegisterProviders)->bootstrap($app);

		$this->extendServices();

		// Provider đã khai báo trong bootstrap/providers.php không bị đăng ký lần thứ hai.
		foreach ($this->getCustomProviders() as $provider) {
			if (is_subclass_of($provider, ServiceProvider::class)) {
				$app->register($provider);
			}
		}
	}

	/** Class của plugin (config cache.class, cache.limiter_class, auth.gate_class) và các API chỉ có ở bản LITE. */
	protected function extendServices(): void {
		$app    = $this->application;
		$config = $app['config'];
		$class  = fn($key, $default) => is_a($config->get($key), $default, true) ? $config->get($key) : $default;

		$app->extend('cache', fn($cache, $app) => new ($class('cache.class', App\Cache\Cache::class))($app));

		$app->extend(RateLimiter::class, fn($limiter, $app) => new ($class('cache.limiter_class', App\Cache\RateLimiter::class))(
			$app['cache']->store($config->get('cache.limiter') ?: null)
		));

		$app->extend('validator', function($validator, $app) {
			$factory = new App\Validation\Factory($app['translator'], $app);
			$factory->setPresenceVerifier(new App\Validation\WordPressPresenceVerifier($app['db']));
			return $factory;
		});

		$app->extend(GateContract::class, fn($gate, $app) => new ($class('auth.gate_class', App\Auth\Access\Gate::class))(
			$app,
			fn() => call_user_func($app['auth']->userResolver())
		));

		foreach ([
			App\Cache\Cache::class         => 'cache',
			App\Cache\RateLimiter::class   => RateLimiter::class,
			App\Validation\Factory::class  => 'validator',
			App\Auth\Access\Gate::class    => GateContract::class,
			App\Application::class         => 'app',
			\WPSPCORE\Funcs::class         => 'funcs',
		] as $alias => $abstract) {
			$app->alias($abstract, $alias);
		}

		// Có cả login.php và login.blade.php → dùng login.php như bản LITE.
		$this->application->afterResolving('view.finder', fn($finder) => $finder->addExtension('php'));

		$this->registerMacros();
	}

	protected function registerMacros(): void {
		if (UploadedFile::hasMacro('isImage')) {
			return;
		}

		Request::macro('getContentType', function() {
			/** @var Request $this */
			$type = $this->headers->get('Content-Type');
			return $type === null ? null : strtolower(trim(explode(';', $type)[0]));
		});

		UploadedFile::macro('isImage', fn() => str_starts_with((string)$this->getMimeType(), 'image/'));
		UploadedFile::macro('exists', fn() => is_file($this->getPathname()));
		UploadedFile::macro('hash', fn($algo = 'md5') => $this->isFile() ? hash_file($algo, $this->getPathname()) : false);
		UploadedFile::macro('delete', fn() => is_file($this->getPathname()) && @unlink($this->getPathname()));
		UploadedFile::macro('rename', fn($name) => $this->move($this->getPath(), $name));
		UploadedFile::macro('copy', function($directory, $name = null) {
			$target = rtrim($directory, '/\\') . '/' . basename($name ?? $this->hashName());
			if (!wp_mkdir_p($directory) || !@copy($this->getPathname(), $target)) {
				throw new \RuntimeException(sprintf('Could not copy the file "%s" to "%s".', $this->getPathname(), $target));
			}
			return UploadedFile::createFromPath($target);
		});
		UploadedFile::macro('createFromPath', fn($path, $originalName = null, $mimeType = null) => new UploadedFile(
			$path, $originalName ?? basename($path), $mimeType, UPLOAD_ERR_OK, true
		));

		ViewFactory::macro('addPath', function($path) {
			$this->addLocation($path);
			return $this;
		});
		ViewFactory::macro('raw', function($html) {
			return $this->file(dirname(__DIR__) . '/src/resources/views/raw.php', ['html' => (string)$html]);
		});
	}

}

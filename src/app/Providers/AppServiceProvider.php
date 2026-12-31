<?php

namespace WPSPCORE\App\Providers;

use Illuminate\Auth\AuthManager;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\RateLimiter;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint as LaravelBlueprint;
use Illuminate\Foundation\Events\PublishingStubs;
use Illuminate\Foundation\Events\VendorTagPublished;
use Illuminate\Support\ServiceProvider;
use WPSPCORE\App\Auth\WordPressGuard;
use WPSPCORE\App\Cache\WordPressDrivers;
use WPSPCORE\App\Console\Commands\Extends\ModelMakeCommand;
use WPSPCORE\App\Database\Blueprint;
use WPSPCORE\App\Database\FactoryResolver;
use WPSPCORE\App\Database\PackageMigrations;
use WPSPCORE\App\Routes\MaintenanceSecret;
use WPSPCORE\App\Routes\PackageRoutes;
use WPSPCORE\App\Support\SiteContext;
use WPSPCORE\App\View\PhpEngine;

class AppServiceProvider extends ServiceProvider {

	/**
	 * Register any application services.
	 */
	public function register() {
		// Tên binding dùng chung với bản LITE.
		$this->app->alias(Gate::class, 'gate');
		$this->app->alias(RateLimiter::class, 'rate.limiter');
		$this->app->alias('validator', 'validation');
		$this->app->alias(Kernel::class, 'commands');

		// Driver "wordpress" cho guard, "transient" / "object" / "phpfastcache" cho cache.
		$this->callAfterResolving('auth', fn(AuthManager $auth) => $auth->extend(
			'wordpress',
			fn($app, $name, $config) => new WordPressGuard(
				$auth->createUserProvider($config['provider'] ?? null),
				$app['config']->get('auth.wp_user_model') ?? $app['funcs']->_getRootNamespace() . '\\App\\Models\\WPUsersModel'
			)
		));
		$this->callAfterResolving('cache', fn(CacheManager $cache) => WordPressDrivers::register($cache));

		// Multisite: cache và job theo từng site.
		$this->app->singleton(SiteContext::class);
		$this->app->make(SiteContext::class)->register();

		// View PHP thuần có $this->extends(), section(), yield()...
		$this->callAfterResolving('view.engine.resolver', fn($resolver) => $resolver->register('php', fn() => new PhpEngine()));

		// __() của WordPress che __() của Laravel: chuyển lời gọi trong Blade sang Translation::get().
		$this->callAfterResolving('blade.compiler', fn($blade) => $blade->prepareStringsForCompilationUsing(
			fn($value) => preg_replace('/(?<![\w\\\\>:$])__\s*\(/', '\\WPSPCORE\\App\\View\\Translation::get(', $value)
		));

		// Rút gọn tên index dài quá 64 ký tự.
		$this->app->bind(LaravelBlueprint::class, Blueprint::class);

		// Migration mà package chỉ khai báo khi chạy dòng lệnh.
		if (!$this->app->runningInConsole()) {
			$this->callAfterResolving('migrator', fn($migrator) => PackageMigrations::load($this->app, $migrator));
		}

		$this->useLivewireNamespace();
	}

	/**
	 * Livewire tìm và tạo component class trong "App\Livewire", namespace này không có trong plugin nên component
	 * vừa tạo bằng make:livewire không tìm thấy được. Chưa cấu hình riêng thì dùng "{Namespace của plugin}\App\Livewire".
	 */
	protected function useLivewireNamespace(): void {
		$config = $this->app['config'];

		if ($config->get('livewire.class_namespace') !== 'App\\Livewire') return;

		// getNamespace() đọc composer.json, bản phát hành có thể không còn tệp đó nên ưu tiên "funcs".
		$namespace = $this->app->bound('funcs')
			? $this->app['funcs']->_getRootNamespace() . '\\App\\'
			: $this->app->getNamespace();

		$config->set('livewire.class_namespace', $namespace . 'Livewire');
	}

	/**
	 * Bootstrap any application services.
	 */
	public function boot() {
		FactoryResolver::register();

		// stub:publish phải xuất stub model của WPSP (có ModelsTrait), không phải bản gốc của Laravel.
		$this->app['events']->listen(PublishingStubs::class, function(PublishingStubs $event) {
			foreach (['model.stub', 'model.pivot.stub', 'model.morph-pivot.stub'] as $stub) {
				$event->stubs = array_diff($event->stubs, [$stub]) + [ModelMakeCommand::STUBS_PATH . $stub => $stub];
			}
		});

		if ($this->app->runningInConsole()) {
			$this->renameAppNamespace();
			$this->rememberPackageMigrations();
		}

		// url(), redirect('/x'), URL::signedRoute()... lấy gốc theo file PHP đang chạy, nên trong wp-admin và AJAX
		// sẽ ra "/wp-admin/admin.php/x". Chế độ public/ (WPSP_ORIGINAL_START) không đi qua WordPress thì giữ nguyên.
		if (function_exists('home_url') && !defined('WPSP_ORIGINAL_START')) {
			$this->app->make(SiteContext::class)->useSiteUrl();

			// config:cache, route:cache và optimize dựng một Application mới thẳng từ bootstrap/app.php, không qua WPSP::start(),
			// nên ở đó chưa có "funcs" và cũng không cần nối route vào WordPress.
			if ($this->app->bound('funcs')) {
				(new PackageRoutes($this->app['funcs']))->init();
				(new MaintenanceSecret($this->app['funcs']))->init();
			}
		}

		// Plugin có thể thay "view" bằng engine khác (vd: BladeOne).
		// Chỉ khi bật debug: các component còn lại của trang lỗi do Laravel đăng ký, và chỉ có lúc đó.
		if ($this->app->hasDebugModeEnabled() && $this->app['view'] instanceof \Illuminate\View\Factory) {
			$this->app['view']->prependNamespace(
				'laravel-exceptions-renderer',
				__DIR__.'/../../resources/views/exceptions/renderer'
			);
		}
	}

	/** Ghi lại vị trí migration của package sau mỗi lệnh artisan, để request web cũng tìm thấy (xem PackageMigrations). */
	protected function rememberPackageMigrations(): void {
		$this->app['events']->listen(CommandFinished::class, function() {
			try {
				PackageMigrations::remember($this->app);
			}
			catch (\Throwable $e) {
				error_log('[WPSP] Package migrations: ' . $e->getMessage()); // Lệnh vừa chạy vẫn thành công.
			}
		});
	}

	/**
	 * Lệnh cài của package (fortify:install, telescope:install, vendor:publish...) xuất ra tệp PHP với namespace "App\"
	 * của Laravel. Plugin dùng namespace riêng (vd: WPSP\App\) nên các lớp đó không nạp được: đổi lại ngay sau khi xuất.
	 */
	protected function renameAppNamespace(): void {
		$rename = function(string $file) {
			$code = file_get_contents($file);
			// Trong mã PHP là App\Models, còn trong chuỗi (config/livewire.php, config/lighthouse.php...) có thể là 'App\\Models':
			// giữ đúng số dấu "\" của chỗ đó.
			$new  = preg_replace_callback(
				'/(?<![\w\\\\])(\\\\{0,2})App(\\\\{1,2})(?=[A-Z])/',
				fn($match) => $match[1] . str_replace('\\', $match[2], $this->app->getNamespace()),
				$code
			);

			if ($new !== null && $new !== $code) {
				file_put_contents($file, $new);
			}
		};

		$this->app['events']->listen(VendorTagPublished::class, function(VendorTagPublished $event) use ($rename) {
			foreach ($event->paths as $to) {
				foreach (is_dir($to) ? $this->app['files']->allFiles($to) : [$to] as $file) {
					if (is_file($file) && preg_match('/\.(php|stub)$/', (string)$file)) {
						$rename((string)$file);
					}
				}
			}
		});

		// Các lệnh cài ghi thêm provider vào bootstrap/providers.php sau khi đã xuất tệp.
		$this->app['events']->listen(CommandFinished::class, function() use ($rename) {
			if (is_file($providers = $this->app->getBootstrapProvidersPath())) {
				$rename($providers);
			}
		});
	}

}

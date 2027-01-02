<?php

namespace WPSPCORE;

use Fruitcake\LaravelDebugbar\CollectorProviders\EventsCollectorCollectorProvider;
use Illuminate\Auth\AuthManager;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\Bootstrap\RegisterProviders;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Exceptions\Renderer\Listener as ExceptionRendererListener;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Timebox;
use WPSPCORE\App\Auth\Access\CapabilityFallback;
use WPSPCORE\App\Exceptions\BootstrapCacheException;
use WPSPCORE\App\Http\Middleware\WPSPStartSession;
use WPSPCORE\App\Integrations\LaravelDebugbar\EventsCollectorProvider;
use WPSPCORE\App\Integrations\LaravelDebugbar\TimedDispatcher;
use WPSPCORE\App\Support\SharedEnv;
use WPSPCORE\App\Support\SharedState;
use WPSPCORE\App\Traits\StoragePathTrait;
use WPSPCORE\App\View\Directives\adminpagemetaboxes;
use WPSPCORE\App\View\PackageTranslations;

abstract class WPSP extends BaseInstances {

	use StoragePathTrait;

	/** @var null|Application|Container */
	public $application = null;
	public $response    = null;

	/**
	 * Custom middlewares.
	 */
	public $middlewares = [];

	/**
	 * Middleware có terminate() đã chạy ở route của WPSP trong request này.
	 *
	 * @var array<class-string, \Illuminate\Http\Request>
	 */
	private array $terminableMiddlewares = [];

	/** @var array{0: \Illuminate\Contracts\Http\Kernel, 1: \Illuminate\Http\Request, 2: \Symfony\Component\HttpFoundation\Response}|null */
	private ?array $handledByKernel = null;

	/**
	 * Cache user WordPress đã hydrate, key = "{modelClass}#{ID}".
	 * Dùng property thay vì static var để không dùng chung giữa các plugin.
	 */
	public array $wordPressUserCache = [];

	/**
	 * Trạng thái session lúc bắt đầu request (xem startSession() / shouldPersistSession()).
	 * ['had_cookie' => bool, 'existed' => bool, 'initial_id' => string, 'initial_hash' => string, 'token_seen' => bool]
	 */
	protected ?array $sessionState = null;

	/** Ngôn ngữ WordPress đã áp vào Laravel lần gần nhất, null = không theo WordPress (xem syncLocale()). */
	private ?string $wordpressLocale = null;

	/*
	 * Bootstrap
	 */

	public function setApplication($basePath, $handleRequest = true) {
		$this->buildApplication($basePath);

		$this->setPaths();
		$this->afterSetPaths();
		$this->bootstrap();
		$this->afterBoostrap();
		$this->bindings();
		$this->afterBindings();
		$this->extends();

		$this->application->boot();

		// Ghi nhớ các giá trị static (phân trang, lệnh Artisan...) của plugin này để khôi phục khi quay lại ngữ cảnh của nó.
		SharedState::remember($this->application);
		SharedEnv::booted();

		if ($handleRequest) {
			$this->handleRequest();
		}
	}

	public function setApplicationForConsole($basePath) {
		$this->buildApplication($basePath);

		$this->setPaths();
		$this->afterSetPaths();
		$this->bootstrapConsole();
		$this->afterBoostrapConsole();
		$this->bindingsConsole();
		$this->afterBindingsConsole();
		$this->extendsConsole();

		$this->application->boot();

		// Ghi nhớ các giá trị static (phân trang, lệnh Artisan...) của plugin này để khôi phục khi quay lại ngữ cảnh của nó.
		SharedState::remember($this->application);
		SharedEnv::booted();

		return $this->application;
	}

	public function buildApplication($basePath): void {
		// Không thừa hưởng giá trị static (vd: Paginator::useBootstrap(), lệnh Artisan của package) của plugin WPSP nạp trước.
		SharedState::booting();

		// Cũng không nhận biến trong .env của plugin WPSP nạp trước (vd: JWT_SECRET, OPENAI_API_KEY).
		SharedEnv::booting();

		// Plugin không bắt buộc có routes/original/.
		$routes = fn($file) => is_file($path = $this->funcs->_getRoutesPath('/original/' . $file)) ? $path : null;

		$this->application = Application::configure($basePath)
			->withRouting(
				web     : $routes('web.php'),
				api     : $routes('api.php'),
				commands: $routes('console.php'),
				health  : '/up',
			)
			->withMiddleware(function(Middleware $middleware) {})
			->withExceptions(function(Exceptions $exceptions) {})
			->withProviders($this->getConfig('providers'))
			->withCommands($this->getCustomCommands())
			->create();

		$this->loadBroadcastChannels($routes('channels.php'));
	}

	/**
	 * Nạp routes/original/channels.php (kênh private, presence) và route /broadcasting/auth.
	 *
	 * Không dùng withRouting(channels: ...): khi đó Laravel tạo kết nối broadcast ở MỌI request, nên chỉ cần thiếu khoá
	 * trong .env (vd: REVERB_APP_KEY) hoặc đã gỡ laravel/reverb là mọi trang đều Fatal error.
	 * Ở đây chỉ nạp khi có nơi thật sự dùng tới broadcast; lỗi thì ghi log, phần còn lại của plugin vẫn chạy.
	 */
	protected function loadBroadcastChannels(?string $channels): void {
		if (!$channels) {
			return;
		}

		$this->application->afterResolving(BroadcastManager::class, function() use ($channels) {
			try {
				require $channels;
			}
			catch (\Throwable $e) {
				report($e);
			}
		});

		// Route xác thực kênh: chỉ cần khi Laravel Echo gọi tới, hoặc khi chạy Artisan (route:list, route:cache).
		if ($this->application->runningInConsole() || str_contains($_SERVER['REQUEST_URI'] ?? '', 'broadcasting/')) {
			$this->application->booted(fn() => Broadcast::routes());
		}
	}

	/*
	 * Getters
	 */

	/**
	 * Gắn một app có sẵn vào plugin mà không khởi động lại WPSP.
	 * Dùng cho PHPUnit: Funcs::app(), facade và model của plugin sẽ chạy trên app của test.
	 */
	public function useApplication($application) {
		$this->application = $application;
		$application->instance('funcs', $this->funcs);

		return $this;
	}

	public function getApplication($abstract = null, $parameters = []) {
		return $abstract
			? $this->application->make($abstract, $parameters)
			: $this->application;
	}

	public function getCustomCommands() {
		return array_merge(
			$this->funcs->_getAllClassesInDir(
				__DIR__ . '/app/Console/Commands',
				'WPSPCORE\App\Console\Commands'
			),
			$this->funcs->_getAllClassesInDir(
				__DIR__ . '/app/Console/Commands/Extends',
				'WPSPCORE\App\Console\Commands\Extends'
			),
			$this->funcs->_getAllClassesInDir(
				$this->funcs->_getAppPath('/Widen/Commands'),
				$this->funcs->_getRootNamespace() . '\App\Widen\Commands'
			),
		);
	}

	public function getConfig($fileName = null) {
		return $fileName ? require __DIR__ . '/config/' . $fileName . '.php' : [];
	}

	/*
	 * Paths
	 */

	public function setPaths() {
		$this->application->useAppPath($this->mainPath . '/app');
		$this->application->useLangPath($this->mainPath . '/lang');
		$this->application->useConfigPath($this->mainPath . '/config');
		$this->application->usePublicPath($this->mainPath . '/public');
		$this->application->useStoragePath($this->storagePath());
		$this->application->useDatabasePath($this->mainPath . '/database');
		$this->application->useBootstrapPath($this->mainPath . '/bootstrap');
		$this->application->useEnvironmentPath($this->mainPath);
	}

	/*
	 * Bootstrap / Bindings
	 */

	public function bootstrap() {
		// Laravel luôn có sẵn "request" trước khi đăng ký provider. Thiếu nó, package nào dùng tới "url"
		// ngay trong register() (vd: nwidart/laravel-modules) sẽ làm sập cả site lẫn artisan.
		$this->application->instance('request', $this->request);

		// Provider của core cần biết namespace của plugin ngay trong register().
		if ($this->funcs) {
			$this->application->instance('funcs', $this->funcs);
		}

		// Cần config để biết có bật không, và phải xong trước khi provider của package chạy.
		$this->application->afterBootstrapping(LoadConfiguration::class, function($app) {
			// Git và nhiều công cụ deploy bỏ qua thư mục trống. Thiếu bootstrap/cache thì Laravel không khởi động được.
			foreach ([$app->getCachedPackagesPath(), $app->getCachedServicesPath()] as $file) {
				is_dir(dirname($file)) || @mkdir(dirname($file), 0755, true);
			}

			// Laravel vừa đổi múi giờ của PHP theo config('app.timezone'). WordPress và mọi plugin khác cần PHP luôn ở UTC,
			// nên trả lại UTC. config('app.timezone') vẫn dùng để hiển thị và để tính giờ chạy của lịch (Schedule).
			date_default_timezone_set('UTC');

			// .env không khai báo múi giờ: dùng múi giờ trong Cài đặt của WordPress. Phải lấy ở đây, không lấy trong config/app.php:
			// config:cache sẽ giữ giá trị cũ khi đổi Cài đặt, và Laravel báo lỗi với giá trị dạng "+07:00" (khi chọn "UTC+7").
			if ($app['config']->get('app.timezone_from_wordpress') && function_exists('wp_timezone_string')) {
				$timezone = wp_timezone_string();
				$app['config']->set('app.timezone', $timezone === '+00:00' ? 'UTC' : $timezone);
			}

			// Ngôn ngữ cũng lấy ở đây vì config:cache giữ giá trị lúc tạo cache. Ngôn ngữ của người dùng: xem syncLocale().
			if ($app['config']->get('app.locale_from_wordpress') && function_exists('get_locale') && function_exists('add_action')) {
				$app['config']->set('app.locale', $this->wordpressLocale = did_action('init') ? determine_locale() : get_locale());
				add_action('init', [$this, 'syncLocale'], 0);
				add_action('change_locale', [$this, 'syncLocale'], 0);
			}

			PackageTranslations::load($app);

			// Tab Events của Debugbar cần giờ bắt đầu của từng event. Phải thay trước khi các provider dùng tới "events".
			if (
				$app['config']->get('app.debug') === true
				&& $app['config']->get('app.debug_monitor') === true
				&& !$app->runningInConsole()
				&& class_exists(EventsCollectorCollectorProvider::class)
			) {
				$app->extend('events', fn($events) => TimedDispatcher::from($events));
				$app->bind(EventsCollectorCollectorProvider::class, EventsCollectorProvider::class);
			}
		});

		// Ghi nhớ biến nào đến từ .env của plugin này để plugin WPSP nạp sau không nhận nhầm.
		$env = $_ENV;
		$this->application->afterBootstrapping(LoadEnvironmentVariables::class, fn() => SharedEnv::loaded($env, (string)$this->prefixEnv));

		// bootstrapWith() đánh dấu "đã bootstrap" để Kernel không nạp lại config
		// (nạp lại sẽ làm mất config mặc định mà các package đã gộp vào).
		try {
			$this->application->bootstrapWith([
				LoadEnvironmentVariables::class,
				LoadConfiguration::class,
				RegisterFacades::class,
				RegisterProviders::class,
			]);
		}
		catch (\Exception $e) {
			// Illuminate\Foundation\PackageManifest và ProviderRepository ném \Exception thường, chỉ nhận ra được qua nội dung.
			if (!str_contains($e->getMessage(), 'directory must be present and writable')) {
				throw $e;
			}

			// Plugin dừng ở đây: bỏ những gì đã đăng ký và trả lại biến môi trường cho plugin WPSP khác.
			if (function_exists('remove_action')) {
				remove_action('init', [$this, 'syncLocale'], 0);
				remove_action('change_locale', [$this, 'syncLocale'], 0);
			}
			SharedEnv::booted();

			throw new BootstrapCacheException($e->getMessage(), 0, $e);
		}
	}

	/**
	 * Đổi ngôn ngữ của Laravel theo ngôn ngữ WordPress đang dùng.
	 *
	 * Từ hook "init" mới biết người dùng là ai (mỗi người có thể chọn ngôn ngữ riêng cho trang quản trị),
	 * và switch_to_locale() có thể đổi ngôn ngữ giữa chừng (vd: gửi mail theo ngôn ngữ của người nhận).
	 * Code của plugin đã tự gọi App::setLocale() thì giữ nguyên.
	 */
	public function syncLocale(): void {
		$locale = determine_locale();

		if ($locale !== $this->wordpressLocale && $this->application->getLocale() === $this->wordpressLocale) {
			$this->application->setLocale($this->wordpressLocale = $locale);
		}
	}

	public function bootstrapConsole() {
		$this->bootstrap();

		// Hai bước chỉ cần cho console, chạy đúng lúc Kernel được tạo.
		$this->application->afterResolving(ConsoleKernel::class, function($kernel, $app) {
			$app->bootstrapWith([
				HandleExceptions::class,
				SetRequestForConsole::class,
			]);
		});
	}

	/**
	 * Bindings dùng chung cho cả web & console.
	 */
	private function bindingsBase(): void {
		$this->application->instance('request', $this->request);

		$this->application->instance(
			'funcs',
			$this->funcs ??= new Funcs($this->mainPath, $this->rootNamespace, $this->prefixEnv, $this->extraParams)
		);

		$this->ensureRequestUserResolver($this->request, $this->application, true);

		$this->application->singleton('files', fn() => new Filesystem());

		$this->application->singleton(ProcessFactory::class);
		$this->application->alias(ProcessFactory::class, 'process');

		$this->application->singleton('filesystem', fn($app) => new FilesystemManager($app));
		$this->application->alias('filesystem', 'storage');
		$this->application->alias('filesystem', FilesystemManager::class);
	}

	public function bindings() {
		$this->bindingsBase();

		// Exception Renderer Listener — bắt query/log/dump cho trang lỗi.
		// Bind singleton TRƯỚC khi make để renderer và listener share cùng instance.
		$this->application->singleton(ExceptionRendererListener::class);
		$this->application->make(ExceptionRendererListener::class)
			->registerListeners($this->application->make('events'));
	}

	public function bindingsConsole() {
		$this->bindingsBase();
	}

	public function extends() {
		$this->overrideRememberCookieName();
		$this->registerUserResolverFallback();
		$this->configureGate();
	}

	public function extendsConsole() {
		$this->registerUserResolverFallback();
		$this->configureGate();
	}

	/*
	 * Hooks
	 */

	public function afterSetPaths() {}

	public function afterBoostrap() {}

	public function afterBoostrapConsole() {}

	public function afterBindings() {}

	public function afterBindingsConsole() {}

	/*
	 * Blade directives
	 */

	public function registerBladeDirectives() {
		$bladeCompiler = $this->application->make('blade.compiler');

		$directiveClasses = [
			adminpagemetaboxes::class,
		];

		foreach ($directiveClasses as $directiveClass) {
			(new $directiveClass(
				$this->mainPath,
				$this->rootNamespace,
				$this->prefixEnv,
				array_merge($this->extraParams, ['funcs' => $this->funcs])
			))->register($bladeCompiler);
		}
	}

	/*
	 * Request lifecycle
	 */

	public function handleRequest() {
		// Lồng 2 lớp để chạy sau mọi shutdown function khác (kể cả hook shutdown của WordPress).
		register_shutdown_function(fn() => register_shutdown_function([$this, 'terminateRequest']));

		$this->beforeHandleRequest();

		$this->startSession();

		// 1: Đẩy Cookie sớm về Client.
//		$this->sendSessionCookiesToClient();

		// 2: Bật Output Buffering để đánh chặn TẤT CẢ các lệnh die/exit (bao gồm cả wp_send_json)
		ob_start(function($buffer) {
			// Hàm này tự động chạy NGAY TRƯỚC KHI PHP kết thúc request (kể cả khi gọi die/exit).
			// Truyền output vào để biết trang có in CSRF token hay không (xem shouldPersistSession()).
			$this->saveSession(is_string($buffer) ? $buffer : null);
			return $buffer;
		});

		// Trước wp_ob_end_flush_all() (ưu tiên 1): plugin cache trang có bộ đệm nằm bên trong bộ đệm ở trên
		// phải biết trước khi nội dung được đẩy ra.
		if (function_exists('add_action')) {
			add_action('shutdown', [$this, 'preventPageCache'], 0, 0);
		}

		// 3: Dự phòng cho request thông thường kết thúc qua hook shutdown của WP.
//		if (function_exists('add_action')) {
//			add_action('shutdown', [$this, 'saveSession'], 1);
//		} else {
//			register_shutdown_function([$this, 'saveSession']);
//		}

		$this->applyMiddlewares();

		$this->beforeResponse();

		$this->shareErrorsToViews();

		$this->afterHandleRequest();
	}

	public function beforeHandleRequest() {}

	/**
	 * Bước terminate() của Laravel: chạy defer(), dispatchAfterResponse(), app()->terminating()...
	 * WPSP không đi qua HTTP Kernel nên phải tự gọi ở cuối request.
	 */
	public function terminateRequest() {
		if (function_exists('fastcgi_finish_request')) {
			fastcgi_finish_request(); // Trả trang trước, làm việc nền sau.
		}

		$this->withContext(function() {
			$app = $this->application;

			// Trang của WordPress không có object Response, middleware chỉ nhận được mã trạng thái thật.
			$response = new \Illuminate\Http\Response('', http_response_code() ?: 200);
			$steps    = [];

			foreach ($this->terminableMiddlewares as $class => $request) {
				$steps[] = fn() => $app->make($class)->terminate($request, $response);
			}

			if ($this->handledByKernel) {
				// Route của package: Kernel tự gọi Terminating, terminate() của từng middleware và app()->terminate().
				[$kernel, $request, $kernelResponse] = $this->handledByKernel;
				$steps[] = fn() => $kernel->terminate($request, $kernelResponse);
			}
			else {
				$steps[] = fn() => $app['events']->dispatch(new \Illuminate\Foundation\Events\Terminating);
				$steps[] = fn() => $app->make(\Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks::class)->terminate($this->request, $response);
				$steps[] = fn() => $app->terminate();
			}

			foreach ($steps as $step) {
				try {
					$step();
				}
				catch (\Throwable $e) {
					report($e);
				}
			}
		});
	}

	/** Ghi nhớ middleware của route WPSP để gọi terminate() ở cuối request. */
	public function rememberTerminable(object $middleware, $request): void {
		if (method_exists($middleware, 'terminate')) {
			$this->terminableMiddlewares[$middleware::class] = $request;
		}
	}

	/** Ghi nhớ request đã chạy qua HTTP Kernel của Laravel (xem PackageRoutes). */
	public function rememberKernelResponse($kernel, $request, $response): void {
		$this->handledByKernel = [$kernel, $request, $response];
	}

	/**
	 * Chạy callback trong đúng ngữ cảnh của plugin này rồi trả lại ngữ cảnh cũ.
	 * Dùng cho code nằm ngoài route (add_action viết tay...) khi có nhiều plugin WPSP cùng chạy:
	 * config(), app(), Facade, Job::dispatch(), Observer.
	 */
	public function withContext(callable $callback) {
		$previous = [Container::getInstance(), Facade::getFacadeApplication(), Model::getConnectionResolver(), Model::getEventDispatcher()];
		$this->useContext($this->application, $this->application, $this->application['db'], $this->application['events']);

		try {
			$result = $callback();

			// Job::dispatch() chỉ thật sự đẩy job khi object bị huỷ: huỷ ngay khi còn đúng ngữ cảnh.
			if ($result instanceof \Illuminate\Foundation\Bus\PendingDispatch) {
				$result = null;
			}

			return $result;
		}
		finally {
			$this->useContext(...$previous);
		}
	}

	private function useContext($container, $facadeApp, $resolver, $events): void {
		// Đổi các giá trị static dùng chung của Laravel (Blade Component, Paginator, lệnh Artisan...) sang plugin sắp chạy.
		SharedState::switch(Facade::getFacadeApplication(), $facadeApp);

		if (Facade::getFacadeApplication() !== $facadeApp) {
			Facade::clearResolvedInstances();
		}

		Container::setInstance($container);
		Facade::setFacadeApplication($facadeApp);
		$resolver ? Model::setConnectionResolver($resolver) : Model::unsetConnectionResolver();
		$events ? Model::setEventDispatcher($events) : Model::unsetEventDispatcher();
	}

	public function startSession() {
		if ($this->funcs->_isWPInternalRequest()) {
			return;
		}

		// Start session middleware.
		/** @var WPSPStartSession $middleware */
		$middleware = $this->application->make(WPSPStartSession::class);
		$middleware->handle($this->request, fn($request) => $request, ['funcs' => $this->funcs]);

		// Save flash data.
		if ($this->application->bound('session.store')) {
			/** @var \Illuminate\Session\Store $session */
			$session = $this->application['session.store'];

			if ($session->isStarted()) {
				// Gắn object Session Store vào Request hiện tại ngay lập tức
				$this->request->setLaravelSession($session);

				// Trạng thái ban đầu của session, dùng để quyết định có cần lưu session ở cuối request không.
				$this->sessionState = [
					'had_cookie'   => (bool)$middleware->hadSessionCookie,
					'existed'      => (bool)$middleware->sessionExisted,
					'initial_id'   => $session->getId(),
					'initial_hash' => $this->sessionPayloadHash($session),
					'token_seen'   => false,
					'memory_only'  => $middleware->memoryOnly,
				];
			}
		}
	}

	public function sendSessionCookiesToClient() {
		$session = $this->resolveStartedSession();
		if (!$session) {
			return;
		}

		$this->emitCookies($this->buildSessionCookies($session));
	}

	/**
	 * Lưu session và gửi cookie ở cuối request.
	 *
	 * @param string|null $output Output của request (từ output buffer) — dùng để phát hiện CSRF token đã được in ra.
	 */
	public function saveSession($output = null) {
		$session = $this->resolveStartedSession();
		if (!$session) {
			return;
		}

		// 1. Đồng bộ lại Session từ Request (đề phòng trường hợp Session ID đã bị thay đổi bởi Auth::logout hoặc Auth::login)
		if ($this->request->hasSession()) {
			$session = $this->request->session();
		}

		// Không đọc được nơi lưu session (xem WPSPStartSession): giữ nguyên cookie session đang có ở trình duyệt.
		if (!empty($this->sessionState['memory_only'])) {
			$this->emitCookies($this->buildQueuedCookies());
			(fn() => $this->started = false)->call($session);

			return;
		}

		// 2. Lazy session: khách chưa có session và request không dùng tới session
		//    → không ghi database, không gửi Set-Cookie (page cache / CDN cache được trang).
		if (!$this->shouldPersistSession($session, $output)) {
			$cookies = $this->buildQueuedCookies();

			// Cookie session cũ trỏ tới session không còn tồn tại (hết hạn / bị xoá) → xoá cookie ở trình duyệt,
			// để các request sau của khách này cũng không mang cookie (cache được).
			if (!empty($this->sessionState['had_cookie']) && empty($this->sessionState['existed'])) {
				$cookies = array_merge($cookies, $this->buildExpiredSessionCookies($session));
			}

			$this->emitCookies($cookies);

			// Đánh dấu đã xử lý xong (giống Store::save()), tránh xử lý lại ở lần gọi output buffer kế tiếp.
			(fn() => $this->started = false)->call($session);

			return;
		}

		$this->preventPageCache($output);

		// 3. Persist dữ liệu session xuống database
		try {
			$session->save();
		}
		catch (\Throwable $e) {
			// Nội dung trang đã có: không để lỗi lưu session làm hỏng trang.
			error_log('[' . $this->funcs->_getMainBaseName() . '] Session: ' . ($e->getPrevious() ?? $e)->getMessage());
			$this->emitCookies($this->buildQueuedCookies());

			return;
		}

		// 4. Ghi Cookie mới nhất (bao gồm cả Session ID mới sau khi logout/login) ra client
		$this->emitCookies($this->buildSessionCookies($session));
	}

	/**
	 * Có cần lưu session + gửi cookie session cho request này không.
	 *
	 * Tắt bằng config('session.lazy') = false để quay lại hành vi cũ (luôn lưu, luôn gửi cookie).
	 *
	 * Lưu khi một trong các điều kiện sau đúng:
	 * 1. Session đã tồn tại trên server từ trước (client gửi cookie hợp lệ, có dữ liệu)
	 *    → giữ hành vi chuẩn của Laravel: cập nhật last_activity, aging flash data...
	 * 2. Session ID đổi trong request (Auth::login / logout / regenerate).
	 * 3. Dữ liệu session thay đổi (put, flash, withErrors, withInput, đăng nhập...).
	 * 4. Output có chứa CSRF token (@csrf, csrf_token(), meta csrf-token...): form gửi lên ở
	 *    request sau cần session chứa đúng token đó.
	 */
	protected function shouldPersistSession(\Illuminate\Session\Store $session, $output = null): bool {
		return !filter_var($this->funcs->_config('session.lazy', true), FILTER_VALIDATE_BOOLEAN)
			|| $this->hasVisitorData($session, $output);
	}

	/**
	 * Trang chứa dữ liệu riêng của một khách (CSRF token, đăng nhập, flash...): báo plugin cache trang và CDN không lưu lại.
	 * Nếu không, khách sau sẽ nhận trang của khách trước: thấy tên, email của người khác, và gửi form bị lỗi 419.
	 */
	public function preventPageCache($output = null): void {
		$session = $this->resolveStartedSession();

		if (!$session || !empty($this->sessionState['memory_only'])) {
			return;
		}

		if (!$this->hasVisitorData($session, $output ?? (ob_get_contents() ?: null))) {
			return;
		}

		// Hằng số chung mà WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed Cache... cùng tuân theo.
		defined('DONOTCACHEPAGE') || define('DONOTCACHEPAGE', true);

		// Trang tự đặt Cache-Control thì giữ nguyên.
		if (!headers_sent() && !preg_grep('/^cache-control:/i', headers_list())) {
			nocache_headers();
		}
	}

	/**
	 * Request này có dùng tới session của khách không, xem các điều kiện ở shouldPersistSession().
	 */
	protected function hasVisitorData(\Illuminate\Session\Store $session, $output = null): bool {
		$state = $this->sessionState;
		if (!$state) {
			return true;
		}

		if ($state['existed']) {
			return true;
		}

		if ($session->getId() !== $state['initial_id']) {
			return true;
		}

		if ($this->sessionPayloadHash($session) !== $state['initial_hash']) {
			return true;
		}

		$token = $session->token();
		if (!$state['token_seen'] && is_string($output) && $token && str_contains($output, $token)) {
			$this->sessionState['token_seen'] = true;
		}

		return (bool)$this->sessionState['token_seen'];
	}

	/**
	 * Hash dữ liệu "có ý nghĩa" của session: bỏ _token (luôn được tạo mới cho khách),
	 * _previous và _flash rỗng (không phải dữ liệu do code ghi).
	 */
	protected function sessionPayloadHash(\Illuminate\Session\Store $session): string {
		$data = $session->all();

		unset($data['_token'], $data['_previous']);

		if (isset($data['_flash']) && empty($data['_flash']['new']) && empty($data['_flash']['old'])) {
			unset($data['_flash']);
		}

		try {
			return md5(serialize($data));
		}
		catch (\Throwable $e) {
			// Dữ liệu không serialize được (Closure...) → coi như đã thay đổi để chắc chắn được lưu.
			return 'unserializable:' . spl_object_id($session) . ':' . microtime(true);
		}
	}

	public function applyMiddlewares() {
		foreach ($this->middlewares as $middleware) {
			$middleware = $this->application->make($middleware);
			$middleware->handle($this->request, fn($request) => $request);
			$this->rememberTerminable($middleware, $this->request);
		}
	}

	public function beforeResponse() {}

	public function shareErrorsToViews() {
		if ($this->application->bound('view') && $this->application->bound('session.store') && method_exists($this->application['view'], 'share')) {
			$errors = $this->application['session.store']->get('errors', new \Illuminate\Support\ViewErrorBag());
			$this->application['view']->share('errors', $errors);
		}
	}

	public function afterHandleRequest() {}

	/*
	 * Session cookie helpers
	 */

	/**
	 * Trả về session store nếu đã thực sự start, ngược lại null.
	 */
	private function resolveStartedSession(): ?\Illuminate\Session\Store {
		if ($this->funcs->_isWPInternalRequest() || !$this->application->bound('session.store')) {
			return null;
		}

		/** @var \Illuminate\Session\Store $session */
		$session = $this->application['session.store'];

		return $session->isStarted() ? $session : null;
	}

	/**
	 * Dựng cả Auth cookie (đã mã hóa), XSRF cookie, và tự động vét các cookie hàng đợi từ CookieJar.
	 */
	private function buildSessionCookies(\Illuminate\Session\Store $session): array {
		$sessionConfig = $this->application['session']->getSessionConfig();

		[
			'lifetime'  => $lifetime,
			'path'      => $path,
			'domain'    => $domain,
			'secure'    => $secure,
			'same_site' => $sameSite,
		] = $this->sessionCookieOptions();

		$cookies = [];

		if (($sessionConfig['driver'] ?? '') !== 'array') {
			/** @var Encrypter $encrypter */
			$encrypter = $this->application->make(Encrypter::class);

			// ==========================================
			// Mã hóa Auth Session Cookie
			// ==========================================
			$sessionName = $session->getName();

			// Thêm tiền tố định danh Cookie nhằm tránh việc tráo đổi giá trị giữa các cookie khác nhau
			$sessionPrefix = CookieValuePrefix::create($sessionName, $encrypter->getKey());

			// Tiến hành mã hóa (không dùng serialize)
			$encryptedSessionId = $encrypter->encrypt(
				$sessionPrefix . $session->getId(),
				false
			);

			$cookies[] = (string)cookie(
				$sessionName,
				$encryptedSessionId, // Gửi chuỗi đã mã hóa.
				$lifetime, $path, $domain, $secure, true, false, $sameSite
			);

			// 2. XSRF cookie (httpOnly = false để JS đọc được).
			$xsrfName   = $sessionName . '-XSRF-TOKEN';
			$xsrfPrefix = CookieValuePrefix::create($xsrfName, $encrypter->getKey());
			$xsrfToken  = $encrypter->encrypt(
				$xsrfPrefix . $session->token(),
				EncryptCookies::serialized('XSRF-TOKEN')
			);

			$cookies[] = (string)cookie(
				$xsrfName,
				$xsrfToken,
				$lifetime, $path, $domain, $secure, false, false, $sameSite
			);
		}

		// 3. Tự động kiểm tra và quét qua CookieJar để lôi các cookie khác trong hàng đợi ra (ví dụ: Remember Me)
		return array_merge($cookies, $this->buildQueuedCookies());
	}

	/**
	 * Các tuỳ chọn cookie session lấy từ config('session').
	 *
	 * @return array{lifetime: int, path: string, domain: ?string, secure: bool, same_site: ?string}
	 */
	private function sessionCookieOptions(): array {
		$sessionConfig = $this->application['session']->getSessionConfig();
		$configSession = (array)$this->funcs->_config('session', []);

		return [
			'lifetime'  => (int)($sessionConfig['lifetime'] ?? 120),
			'path'      => $configSession['path'] ?? '/',
			'domain'    => $configSession['domain'] ?? null,
			// Không khai báo: theo website như Laravel. Gắn Secure trên HTTP thì trình duyệt bỏ cookie, mất session.
			'secure'    => (bool)($configSession['secure'] ?? is_ssl()),
			'same_site' => $sessionConfig['same_site'] ?? 'Lax',
		];
	}

	/**
	 * Vét các cookie trong hàng đợi của CookieJar (ví dụ: Remember Me) thành header Set-Cookie.
	 * Luôn gửi kể cả khi không lưu session: cookie hàng đợi là do code chủ động tạo.
	 */
	private function buildQueuedCookies(): array {
		if (!$this->application->bound('cookie')) {
			return [];
		}

		[
			'path'      => $path,
			'domain'    => $domain,
			'secure'    => $secure,
			'same_site' => $sameSite,
		] = $this->sessionCookieOptions();

		/** @var \Illuminate\Cookie\CookieJar $cookieJar */
		$cookieJar = $this->application['cookie'];
		$cookies   = [];

		foreach ($cookieJar->getQueuedCookies() as $queuedCookie) {
			// Đổi timestamp hết hạn sang số phút (hàm cookie() nhận tham số $minutes)
			$minutes = $queuedCookie->getExpiresTime() ? ($queuedCookie->getExpiresTime() - time()) / 60 : 0;

			$cookies[] = (string)cookie(
				$queuedCookie->getName(),
				$queuedCookie->getValue(),
				$minutes,
				$queuedCookie->getPath() ?: $path,
				$queuedCookie->getDomain() ?: $domain,
				$queuedCookie->isSecure() || $secure,
				$queuedCookie->isHttpOnly(),
				$queuedCookie->isRaw(),
				$queuedCookie->getSameSite() ?: $sameSite
			);
		}

		// Dọn dẹp sạch hàng đợi sau khi đã lấy, tránh đẩy trùng lặp ở các hook kề sau.
		$cookieJar->flushQueuedCookies();

		return $cookies;
	}

	/**
	 * Cookie xoá session cookie + XSRF cookie ở trình duyệt (hết hạn trong quá khứ).
	 */
	private function buildExpiredSessionCookies(\Illuminate\Session\Store $session): array {
		[
			'path'      => $path,
			'domain'    => $domain,
			'secure'    => $secure,
			'same_site' => $sameSite,
		] = $this->sessionCookieOptions();

		$sessionName = $session->getName();

		return [
			(string)cookie($sessionName, '', -2628000, $path, $domain, $secure, true, false, $sameSite),
			(string)cookie($sessionName . '-XSRF-TOKEN', '', -2628000, $path, $domain, $secure, false, false, $sameSite),
		];
	}

	/**
	 * Ghi các cookie header ra client, chỉ khi headers chưa gửi.
	 *
	 * @param string[] $cookies
	 */
	private function emitCookies(array $cookies): void {
		if (headers_sent()) {
			return;
		}
		foreach ($cookies as $cookie) {
			@header('Set-Cookie: ' . $cookie, false);
		}
	}

	/*
	 * Auth
	 */

	/**
	 * Override SessionGuard để đổi remember_web_* → wpsp_remember_web_*.
	 */
	private function overrideRememberCookieName() {
		$this->application->afterResolving('auth', function(AuthManager $auth) {
			$auth->extend('session', function($app, $name, $config) use ($auth) {
				$provider = $auth->createUserProvider($config['provider']);

				$guard = new \WPSPCORE\App\Auth\SessionGuard(
					$name,
					$provider,
					$app['session.store'],
					$app['request'],
					$app->make(Timebox::class),
					$app['config']->get('hashing.rehash_on_login', true),
					$app['config']->get('auth.timebox_duration', 200000),
					$app['funcs'],
					$app['config']->get('app.key')
				);

				$guard->setCookieJar($app['cookie']);
				$guard->setDispatcher($app['events']);
				$guard->setRequest($app->refresh('request', $guard, 'setRequest'));

				if (isset($config['remember'])) {
					$guard->setRememberDuration($config['remember']);
				}

				return $guard;
			});
		});
	}

	/**
	 * User resolver dùng chung cho Gate và Request:
	 *   1. User của guard Laravel: khi session đã start, khi guard đã có sẵn user (Auth::setUser(), onceUsingId()...
	 *      trong job / console), hoặc khi guard không dùng session (token, sanctum...).
	 *   2. Fallback: user WordPress đang đăng nhập (wp_get_current_user).
	 *
	 * Auth::user() / Auth::check() KHÔNG bị ảnh hưởng.
	 */
	private function registerUserResolverFallback(): void {
		$configure = function(AuthManager $auth) {
			$auth->resolveUsersUsing(function($guard = null) use ($auth) {
				$app  = $this->application;
				$name = $guard ?? $auth->getDefaultDriver();

				// Guard "wordpress" không dùng session của Laravel, trả về \WP_User.
				if ($app['config']->get("auth.guards.{$name}.driver") === 'wordpress') {
					return $auth->guard($name)->user();
				}

				$instance = $auth->guard($name);

				// Session chưa start thì không gọi user() của SessionGuard: chưa có dữ liệu session để đọc.
				$canResolve = !($instance instanceof \Illuminate\Auth\SessionGuard)
					|| $instance->hasUser()
					|| ($app->bound('session.store') && $app['session.store']->isStarted());

				if ($canResolve && ($user = $instance->user())) {
					return $user;
				}

				// Chỉ fallback cho guard mặc định, không fallback khi gọi guard cụ thể như 'api'.
				if ($guard !== null && $guard !== $auth->getDefaultDriver()) {
					return null;
				}

				return $this->resolveWordPressUser();
			});
		};

		if ($this->application->resolved('auth')) {
			$configure($this->application['auth']);
		}
		else {
			$this->application->afterResolving('auth', $configure);
		}
	}

	/**
	 * Gate: Policy khai báo trong config('auth.policies') và fallback sang capability của WordPress.
	 */
	private function configureGate(): void {
		$configure = function($gate) {
			foreach ((array)$this->application['config']->get('auth.policies', []) as $class => $policy) {
				$gate->policy($class, $policy);
			}
			CapabilityFallback::register($gate, $this->application);
		};

		$this->application->resolved(Gate::class)
			? $configure($this->application[Gate::class])
			: $this->application->afterResolving(Gate::class, $configure);
	}

	/**
	 * Chuyển WP_User hiện tại thành Eloquent model (không query lại DB).
	 */
	private function resolveWordPressUser() {
		// wp_get_current_user() nằm trong pluggable.php, chưa có trước plugins_loaded.
		if (!function_exists('wp_get_current_user')) {
			return null;
		}

		$wpUser = wp_get_current_user();
		if (!$wpUser instanceof \WP_User || !$wpUser->exists()) {
			return null;
		}

		$modelClass = $this->application['config']->get('auth.wp_user_model')
			?? $this->funcs->_getRootNamespace() . '\\App\\Models\\WPUsersModel';

		if (!class_exists($modelClass)) {
			return null;
		}

		$key = $modelClass . '#' . $wpUser->ID;

		return $this->wordPressUserCache[$key] ??= (new $modelClass)->newFromBuilder((array)$wpUser->data);
	}

}
<?php

namespace WPSPCORE\App\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use WPSPCORE\App\Cache\WordPressDrivers;

/**
 * Multisite: cache, URL và job trong hàng đợi đi theo site đang chạy. Website thường: không làm gì.
 *
 * - URL: url(), route() theo site hiện tại, kể cả sau switch_to_blog().
 * - Cache: mỗi site con một prefix ("site2-...") hoặc một thư mục ("...-site2"). Site chính giữ nguyên key cũ.
 *   Store "transient" và "object" không cần: WordPress đã tách theo site. Tắt bằng config "cache.per_site" => false.
 * - Session, giới hạn số lần thử, chế độ bảo trì và cache quyền của spatie/laravel-permission vẫn dùng chung cả mạng,
 *   giống các bảng users, roles, permissions.
 * - Job được chạy ở đúng site đã tạo ra nó.
 */
class SiteContext {

	/** Các driver mà mọi site cùng ghi vào một nơi, chỉ phân biệt nhau bằng prefix. */
	protected const PREFIX_DRIVERS = ['apc', 'database', 'dynamodb', 'memcached', 'phpfastcache', 'redis'];

	/** Tên của store dùng chung: "network_{tên store}". */
	protected const NETWORK_STORE = 'network_';

	protected static bool $addsSiteToPayload = false;

	/** Mỗi job đang chạy: đã chuyển site hay chưa. Job "sync" có thể chạy lồng trong job khác. */
	protected array $switched = [];

	public function __construct(protected Application $app) {}

	/** Gọi trong register() của provider: phải xong trước khi có package dùng tới cache. */
	public function register(): void {
		if (!$this->isMultisite()) {
			return;
		}

		if ($this->config('cache.per_site', true)) {
			$this->keepNetworkStores();
			$this->useSiteCache();

			add_action('switch_blog', fn() => $this->useSiteCache());
			$this->app['events']->listen('cache:cleared', fn($store = null) => $this->clearOtherSites($store));
		}

		$this->app->extend('url', fn($url) => SiteUrlGenerator::from($url));
		$this->bindJobsToSite();
	}

	/**
	 * url(), route(), config('app.url')... theo site của request hoặc của job, kể cả khi đã chạy config:cache ở site khác.
	 *
	 * Sau switch_to_blog(): url(), route() tự đổi theo (xem SiteUrlGenerator), còn config('app.url') giữ nguyên.
	 */
	public function useSiteUrl(): void {
		$url       = home_url();
		$generator = $this->app['url'];

		$generator instanceof SiteUrlGenerator ? $generator->useSiteRoot($url) : $generator->forceRootUrl($url);

		if (!$this->isMultisite()) {
			return;
		}

		$oldHost = parse_url((string)$this->config('app.url'), PHP_URL_HOST);
		$host    = parse_url($url, PHP_URL_HOST);
		$port    = parse_url($url, PHP_URL_PORT);
		$config  = ['app.url' => $url];

		// Tên miền đặt riêng bằng MAIL_EHLO_DOMAIN thì giữ nguyên.
		if ($this->config('mail.mailers.smtp.local_domain') === $oldHost) {
			$config['mail.mailers.smtp.local_domain'] = $host;
		}

		if (is_array($stateful = $this->config('sanctum.stateful'))) {
			$config['sanctum.stateful'] = array_values(array_unique([...$stateful, $host . ($port ? ':' . $port : '')]));
		}

		$this->app['config']->set($config);
	}

	/*
	 * Cache
	 */

	/** Đổi các store sang site đang chạy. Không truy vấn cơ sở dữ liệu, vì có plugin gọi switch_to_blog() hàng trăm lần. */
	public function useSiteCache(): void {
		$id   = get_current_blog_id();
		$main = get_main_site_id(get_main_network_id());

		foreach ($this->originalStores() as $name => $store) {
			$driver = $store['driver'] ?? null;

			if ($id !== $main && in_array($driver, static::PREFIX_DRIVERS, true)) {
				// Đặt ID ở đầu: xoá cache của site chính là xoá mọi key bắt đầu bằng "{prefix}", không được trúng site con.
				$store['prefix'] = "site$id-" . WordPressDrivers::prefix($this->app, $store);
			}
			elseif ($id !== $main && $driver === 'file') {
				foreach (['path', 'lock_path'] as $key) {
					if (!empty($store[$key])) {
						$store[$key] = rtrim($store[$key], '/\\') . "-site$id";
					}
				}
			}
			elseif ($driver !== 'file' && !in_array($driver, static::PREFIX_DRIVERS, true)) {
				continue;
			}

			if ($this->config("cache.stores.$name") == $store) {
				continue;
			}

			$this->app['config']->set("cache.stores.$name", $store);

			// Store đã tạo còn giữ prefix của site trước.
			if ($this->app->resolved('cache')) {
				$this->app['cache']->forgetDriver($name);
				$this->app->forgetInstance('cache.store');
			}
		}
	}

	/**
	 * Cấu hình gốc của các store. Lưu trong config vì config:cache ghi lại cả những giá trị đã đổi ở trên.
	 */
	protected function originalStores(): array {
		if (!is_array($stores = $this->config('cache.site_stores'))) {
			$stores = (array)$this->config('cache.stores');
			$this->app['config']->set('cache.site_stores', $stores);
		}

		return $stores;
	}

	/** Dữ liệu gắn với bảng dùng chung cả mạng thì cache cũng phải dùng chung. */
	protected function keepNetworkStores(): void {
		$default = $this->config('cache.default');
		$config  = ['cache.limiter' => $this->networkStore($this->config('cache.limiter') ?: $default)];

		if (in_array($driver = $this->config('session.driver'), static::PREFIX_DRIVERS, true) && $driver !== 'database') {
			$config['session.store'] = $this->networkStore($this->config('session.store') ?: $driver);
		}

		if ($this->config('app.maintenance.driver') === 'cache') {
			$config['app.maintenance.store'] = $this->networkStore($this->config('app.maintenance.store') ?: $default);
		}

		if ($store = $this->config('permission.cache.store')) {
			$config['permission.cache.store'] = $this->networkStore($store === 'default' ? $default : $store);
		}

		$this->app['config']->set($config);
	}

	protected function networkStore(?string $name): ?string {
		$store = $this->originalStores()[$name] ?? null;

		if ($store === null || str_starts_with($name, static::NETWORK_STORE)) {
			return $name;
		}

		if (($store['driver'] ?? null) === 'transient') {
			$store['network'] = true;
		}
		elseif (($store['driver'] ?? null) === 'failover') {
			$store['stores'] = array_map(fn($child) => $this->networkStore($child), $store['stores'] ?? []);
		}

		$this->app['config']->set('cache.stores.' . static::NETWORK_STORE . $name, $store);

		return static::NETWORK_STORE . $name;
	}

	/** "php artisan cache:clear" chạy ở site chính nhưng phải xoá cache của mọi site. */
	protected function clearOtherSites(?string $store): void {
		$current = get_current_blog_id();

		foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $id) {
			if ((int)$id === $current) {
				continue;
			}

			switch_to_blog($id);

			try {
				$this->app['cache']->store($store ?: null)->flush();
			}
			finally {
				restore_current_blog();
			}
		}
	}

	/*
	 * Hàng đợi
	 */

	protected function bindJobsToSite(): void {
		// Danh sách callback này là static: nhiều plugin WPSP dùng chung một bản Laravel thì chỉ cần thêm một lần.
		if (!static::$addsSiteToPayload) {
			static::$addsSiteToPayload = true;
			Queue::createPayloadUsing(static fn() => ['wp_blog_id' => get_current_blog_id()]);
		}

		$this->app['events']->listen(JobProcessing::class, fn(JobProcessing $event) => $this->enterSite($event));
		$this->app['events']->listen(JobAttempted::class, fn() => $this->leaveSite());
	}

	protected function enterSite(JobProcessing $event): void {
		// Job được tạo trước khi có tính năng này thì không có ID: chạy ở site hiện tại như cũ.
		$id     = (int)($event->job->payload()['wp_blog_id'] ?? 0);
		$switch = $id > 0 && $id !== get_current_blog_id();

		if ($switch && !get_site($id)) {
			$this->switched[] = false;
			throw new \RuntimeException("The site [$id] that queued this job no longer exists.");
		}

		if ($switch) {
			switch_to_blog($id);
			$this->useSiteUrl();
		}

		$this->switched[] = $switch;
	}

	/** Chạy sau mọi job, kể cả job bị lỗi. */
	protected function leaveSite(): void {
		if (array_pop($this->switched)) {
			restore_current_blog();
			$this->useSiteUrl();
		}
	}

	/*
	 *
	 */

	protected function config(string $key, $default = null) {
		return $this->app['config']->get($key, $default);
	}

	protected function isMultisite(): bool {
		return function_exists('is_multisite') && is_multisite();
	}

}

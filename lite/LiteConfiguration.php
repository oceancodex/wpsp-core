<?php

namespace WPSPCORELITE;

use Illuminate\Contracts\Foundation\Application;

/**
 * Giá trị mặc định cho plugin LITE khi chạy trên Laravel. Plugin LITE thường không có .env và chỉ có vài file config,
 * trong khi mặc định của Laravel cần APP_KEY, SQLite, bảng "sessions", bảng "jobs"...
 *
 * Plugin thêm file config nào (vd: config/session.php) thì file đó được dùng nguyên vẹn.
 */
class LiteConfiguration {

	public function __construct(protected Application $app) {}

	public function apply(): void {
		$config = $this->app['config'];

		$this->ensureDirectories();

		if (!$config->get('app.key')) {
			$config->set('app.key', $this->appKey());
		}

		if (!$this->has('session')) {
			$config->set([
				'session.driver' => 'file',
				'session.files'  => $this->app->storagePath('framework/sessions'),
				'session.cookie' => $this->slug() . '_session',
				'session.secure' => function_exists('is_ssl') && is_ssl(),
			]);
		}

		if (!$this->has('queue')) {
			$config->set('queue.default', 'sync');
		}

		if (!$this->has('database') && defined('DB_NAME')) {
			$config->set(['database.default' => 'wordpress', 'database.connections.wordpress' => $this->wordPressConnection()]);
		}

		$this->auth();
		$this->cache();
	}

	/*
	 *
	 */

	/** Bản LITE đăng nhập bằng tài khoản WordPress. Plugin tự khai báo "guards" thì theo plugin. */
	protected function auth(): void {
		$raw = $this->has('auth') ? (array)require $this->app->configPath('auth.php') : [];

		if (empty($raw['guards'])) {
			$this->app['config']->set(['auth.guards.wordpress' => ['driver' => 'wordpress'], 'auth.defaults.guard' => 'wordpress']);
		}
	}

	protected function cache(): void {
		$config = $this->app['config'];

		if (!$this->has('cache')) {
			$config->set(['cache.default' => 'transient', 'cache.stores.transient' => ['driver' => 'transient']]);
		}

		// Mỗi plugin một prefix.
		if (!$config->get('cache.prefix')) {
			$config->set('cache.prefix', $this->slug() . '_');
		}

		// Bản LITE không bắt buộc "path" cho driver "file".
		foreach ((array)$config->get('cache.stores') as $name => $store) {
			if (($store['driver'] ?? null) === 'file') {
				$path = empty($store['path']) || !$this->has('cache') || str_starts_with($store['path'], $this->app->storagePath())
					? $this->app->storagePath('framework/cache/data')
					: rtrim($store['path'], '/\\') . '/' . $this->slug() . '/data';
				$config->set("cache.stores.$name.path", $path);
			}
		}
	}

	/** Cùng database, cùng prefix với WordPress. */
	protected function wordPressConnection(): array {
		global $wpdb;

		$host = $wpdb instanceof \wpdb ? $wpdb->parse_db_host(DB_HOST) : false;
		[$host, $port, $socket] = $host ?: [DB_HOST, null, null];

		return [
			'driver'         => 'mysql',
			'host'           => $host ?: 'localhost',
			'port'           => $port ?: 3306,
			'unix_socket'    => (string)$socket,
			'database'       => DB_NAME,
			'username'       => DB_USER,
			'password'       => DB_PASSWORD,
			'charset'        => (defined('DB_CHARSET') ? DB_CHARSET : '') ?: 'utf8mb4',
			'collation'      => (defined('DB_COLLATE') ? DB_COLLATE : '') ?: null,
			'prefix'         => $wpdb->prefix ?? $GLOBALS['table_prefix'] ?? 'wp_',
			'prefix_indexes' => true,
			'strict'         => false,
			'engine'         => null,
		];
	}

	/**
	 * Khoá mã hoá cố định cho từng plugin, suy ra từ khoá bí mật trong wp-config.php.
	 * Website không khai báo khoá riêng → tạo ngẫu nhiên một lần và lưu lại.
	 */
	protected function appKey(): string {
		$secret = (defined('AUTH_KEY') ? AUTH_KEY : '') . (defined('AUTH_SALT') ? AUTH_SALT : '');

		if (strlen($secret) < 32 || str_contains($secret, 'put your unique phrase here')) {
			$option = $this->slug() . '_app_key';
			$secret = function_exists('get_option') ? (string)get_option($option) : '';

			if ($secret === '') {
				$secret = bin2hex(random_bytes(32));
				function_exists('add_option') && add_option($option, $secret);
			}
		}

		return 'base64:' . base64_encode(hash_hmac('sha256', 'wpsp-app-key|' . $this->slug(), $secret, true));
	}

	protected function ensureDirectories(): void {
		foreach ([
			$this->app->bootstrapPath('cache'),
			$this->app->storagePath('framework/cache/data'),
			$this->app->storagePath('framework/sessions'),
			$this->app->storagePath('framework/views'),
			$this->app->storagePath('logs'),
		] as $directory) {
			is_dir($directory) || @mkdir($directory, 0755, true);
		}
	}

	protected function has(string $file): bool {
		return is_file($this->app->configPath($file . '.php'));
	}

	/** Tên thư mục plugin: "wpsp-lite" → "wpsp_lite". */
	protected function slug(): string {
		return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(basename($this->app->basePath()))), '_');
	}

}

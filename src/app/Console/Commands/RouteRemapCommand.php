<?php

namespace WPSPCORE\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class RouteRemapCommand extends Command {

	use CommandsTrait;

	/**
	 * Tên & tham số lệnh Artisan.
	 *
	 * @var string
	 */
	protected $signature = 'route:remap 
		{--ide= : Choose IDE to auto-reload. Supported: phpstorm} 
		{--ignore-active-plugin : Ignore active plugin check.}';

	/**
	 * Mô tả của command.
	 *
	 * @var string
	 */
	protected $description = 'Remap WordPress routes and generate .wpsp-routes.json for IDE / plugin sync.';

	/**
	 * Thực thi command.
	 */
	public function handle(): int {
		/**
		 * ---
		 * Funcs.
		 * ---
		 */
		$app         = $this->laravel;
		$this->funcs = $app['funcs'] ?? null;

		// Nếu không có "Funcs", hãy thoát.
		if (!$this->funcs) {
			$this->error('Unable to resolve application funcs. Application not booted?');
			return 1;
		}

		/**
		 * Bỏ qua việc active plugin hay không.
		 */
		$ignoreActivePlugin = $this->option('ignore-active-plugin') ?? false;

		/**
		 * Nếu bỏ qua việc active plugin, bắt đầu logic remap.
		 */
		if ($ignoreActivePlugin) {
			// Chuẩn bị các thông tin kết nối database.
			$wpConfig = $this->funcs->_getWPConfig();
			$host     = $wpConfig['DB_HOST'] ?? $this->funcs->_env('DB_HOST', true) ?? null;
			$port     = $wpConfig['DB_PORT'] ?? $this->funcs->_env('DB_PORT', true) ?? null;
			$socket   = $wpConfig['DB_SOCKET'] ?? $this->funcs->_env('DB_SOCKET', true) ?? null;
			$database = $wpConfig['DB_NAME'] ?? $this->funcs->_env('DB_DATABASE', true) ?? null;
			$user     = $wpConfig['DB_USER'] ?? $this->funcs->_env('DB_USERNAME', true) ?? null;
			$password = $wpConfig['DB_PASSWORD'] ?? $this->funcs->_env('DB_PASSWORD', true) ?? null;

			if (!$host) {
				$this->error('WP Config not found or database connection information in .env file is not configured.');
				return 1;
			}

			try {
				// Thử explode host để xem có chứa port hay socket không.
				$hostAndPortOrSocket = explode(':', $host);
				$host = $hostAndPortOrSocket[0];

				// Nếu host chứa post hoặc socket, xử lý.
				if (isset($hostAndPortOrSocket[1]) && $portOrSocket = $hostAndPortOrSocket[1]) {
					// Nếu là số, ghi đè port.
					if (is_numeric($portOrSocket)) {
						$port = $portOrSocket;
					}
					// Nếu không, ghi đè socket.
					else {
						$socket = $portOrSocket;
					}
				}

				$test = @mysqli_connect($host, $user, $password, $database, $port, $socket);

				if (!$test) {
					$this->error('Unable to connect to database. Check wp-config.php or .env.');
					return 1;
				}
			}
			catch (\Throwable $e) {
				$this->error('Database server not found: ' . $e->getMessage());
				return 1;
			}

			$routeMap = $this->funcs->_getRouteMap()->getMap() ?? [];

			if (empty($routeMap)) {
//				$this->error('No routes found! Ensure the database server is running.');
//				return 0;

				$prepareMap = [];
			}
			else {
				$pluginDirName = $this->funcs->_getPluginDirName();

				$prepareMap = [
					'scope'  => $pluginDirName,
					'routes' => $routeMap,
				];
			}

			$json = json_encode($prepareMap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
//			File::put($app->basePath('.wpsp-routes.json'), $json);
			File::put($this->funcs->_getMainPath('.wpsp-routes.json'), $json);

			// IDE auto-reload
			$ide = strtolower($this->option('ide') ?? '');
			if ($ide === 'phpstorm') {
				$this->info('IDE: Auto reload triggered for PHPStorm');
//				$psScript = $this->funcs->_getMainPath('/bin/phpstorm-reload.ps1');
				$psScript = __DIR__ . '/Powershell/phpstorm-auto-reload.ps1';
				exec('pwsh ' . escapeshellarg($psScript));
			}

			$this->info('Remap routes successfully!');
			return 0;
		}

		// Nếu không có flag ignore-active-plugin, thử active plugin trước.
		$pluginActivated = $this->maybeActivePlugin($this->funcs->_getMainBaseName() . '/main.php');

		if ($pluginActivated === true) {
			passthru(
				escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->funcs->_getMainPath('artisan'))
				. ' route:remap --ignore-active-plugin'
				. ($this->option('ide') ? ' --ide=' . escapeshellarg(strtolower($this->option('ide') ?? '')) : '')
				. ' 2>&1',
				$exitCode
			);

			return $exitCode;
		}
		elseif ($pluginActivated === 'activated') {
			// Gọi lại chính nó nhưng bỏ qua plugin check
			return $this->call('route:remap', ['--ignore-active-plugin' => true, '--ide' => strtolower($this->option('ide') ?? '')]);
		}

		return 1; // Không kích hoạt được plugin.
	}

	/*
	 *
	 */

	protected function maybeActivePlugin($plugin) {
		$this->funcs = $this->laravel['funcs'] ?? null;

		if (!$this->funcs) return false;

		try {
			$pluginName = dirname($plugin);
			$pluginSlug = $plugin;

			if ($this->isPluginActiveFast($this->funcs->_getMainBaseName() . '/main.php')) {
				return 'activated';
			}

			if (!function_exists('is_plugin_active')) {
				$this->error('WordPress could not be loaded. Check that:');
				$this->line('  - The plugin is in wp-content/plugins of a WordPress site. If its folder is a symlink, run artisan by its path inside wp-content/plugins.');
				$this->line('  - The database connection in wp-config.php or .env is correct.');
				return false;
			}

			$this->warn('Loading WordPress...');

			if (is_plugin_active($pluginSlug)) {
				return 'activated';
			}

			$this->warn("Activating plugin \"{$pluginName}\" ...");
			$res = activate_plugin($pluginSlug);

			if (is_wp_error($res)) {
				$this->error("Unable to activate the plugin: {$pluginName} - {$res->get_error_message()}");
				return false;
			}

			if (!is_plugin_active($pluginSlug)) {
				$this->warn("Successfully activated, but the plugin remains in an inactive state: {$pluginName}");
				return false;
			}

			$this->info("Plugin \"{$pluginName}\" has been successfully activated!");
			return true;
		}
		catch (\Throwable $e) {
			$this->error("Error while activating plugin {$plugin}: " . $e->getMessage());
			return false;
		}
	}

	protected function isPluginActiveFast($plugin) {
		if (!$this->funcs) return false;

		try {
			$wpConfig = $this->funcs->_getWPConfig();
			$prefix   = $wpConfig['table_prefix'] ?? 'wp_';
			$host     = $wpConfig['DB_HOST'] ?? '';
			$port     = $wpConfig['DB_PORT'] ?? null;
			$user     = $wpConfig['DB_USER'] ?? null;
			$password = $wpConfig['DB_PASSWORD'] ?? null;
			$database = $wpConfig['DB_NAME'] ?? null;
			$socket   = $wpConfig['DB_SOCKET'] ?? null;

			// Thử explode host để xem có chứa port hay socket không.
			$hostAndPortOrSocket = explode(':', $host);

			// Nếu host chứa post hoặc socket, xử lý.
			if (isset($hostAndPortOrSocket[1]) && $portOrSocket = $hostAndPortOrSocket[1]) {
				// Nếu là số, ghi đè port.
				if (is_numeric($portOrSocket)) {
					$port = $portOrSocket;
				}
				// Nếu không, ghi đè socket.
				else {
					$socket = $portOrSocket;
				}
			}

			$mysqli = @new \mysqli($host, $user, $password, $database, $port, $socket);

			if ($mysqli->connect_error) return false;

			$result = $mysqli->query("SELECT option_value FROM {$prefix}options WHERE option_name='active_plugins' LIMIT 1");
			if (!$result) return false;

			$row    = $result->fetch_assoc();
			$active = @unserialize($row['option_value']);
			return is_array($active) && in_array($plugin, $active, true);
		}
		catch (\Throwable $e) {
			$this->error('Error: ' . $e->getMessage() . ' (isPluginActiveFast)');
			return false;
		}
	}

}
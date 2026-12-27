<?php

namespace WPSPCORE\App\Database;

use Illuminate\Contracts\Console\Kernel as ArtisanKernel;
use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use WPSPCORE\App\Traits\BaseInstancesTrait;
use WPSPCORE\BaseInstances;

/**
 * Migration checker tương thích với Application nội bộ (đa plugin).
 * Tương thích PHP 7.4
 */
class Migration extends BaseInstances {

	use BaseInstancesTrait;

	protected $migrationTable = 'migrations';
	protected $migrationPath;

	/*
	 *
	 */

	public function afterConstruct() {
		$this->migrationPath = $this->funcs->_getMigrationPath();

		// Set lại Container và Facades.
//		Container::setInstance($app);
//		Facade::setFacadeApplication($app);
	}

	/*
	 *
	 */

	/**
	 * Tự chạy migration khi kích hoạt plugin, và ở lần tải trang đầu tiên sau khi plugin lên phiên bản mới
	 * (WordPress không gọi hook kích hoạt lúc cập nhật).
	 *
	 * Phải gọi trực tiếp khi nạp plugin (bootstrap/plugin.php), không đặt trong hook "init": lúc kích hoạt, WordPress
	 * nạp plugin sau khi "init" đã chạy xong. Tắt bằng config "database.auto_migrate".
	 */
	public function autoMigrate(): void {
		if (!function_exists('add_action') || !filter_var($this->funcs->_config('database.auto_migrate', false), FILTER_VALIDATE_BOOLEAN)) {
			return;
		}

		register_activation_hook($this->funcs->_getMainFilePath(), fn() => $this->migrateForVersion(true));

		add_action('init', fn() => $this->migrateForVersion(), 0);
		add_action('admin_notices', [$this, 'autoMigrateNotice']);
		add_action('network_admin_notices', [$this, 'autoMigrateNotice']);
	}

	/** Option ghi phiên bản plugin đã migrate xong. Các bảng dùng chung cho cả mạng multisite nên option cũng vậy. */
	public function stateOption(): string {
		return $this->funcs->_getAppShortName() . '_db_state';
	}

	protected function migrateForVersion(bool $force = false): void {
		global $wpdb;

		$state   = (array)get_site_option($this->stateOption(), []);
		$version = get_file_data($this->funcs->_getMainFilePath(), ['version' => 'Version'])['version'];

		if (!$force) {
			if (($state['error'] ?? '') !== '') {
				// Vừa lỗi: chờ 5 phút rồi mới thử lại, để không chạy migration ở mọi lượt tải trang.
				if (($state['at'] ?? 0) > time() - 5 * MINUTE_IN_SECONDS) return;
			}
			elseif (($state['version'] ?? null) === $version) {
				return;
			}
		}

		// Nhiều khách vào cùng lúc: một request chạy, các request khác chờ. migrate() tự bỏ qua khi không còn gì để chạy.
		// CSDL không hỗ trợ GET_LOCK (SQLite) trả về null thì vẫn chạy.
		$lock     = substr(DB_NAME . '.' . $this->stateOption(), -64);
		$suppress = $wpdb->suppress_errors();
		$locked   = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock));
		$wpdb->suppress_errors($suppress);

		if ($locked === '0') return;

		try {
			$result = $this->funcs->_withContext(fn() => $this->migrate());

			if (!$result['success']) {
				error_log('[' . $this->funcs->_getMainBaseName() . '] Migration: ' . $result['message']);
			}

			update_site_option($this->stateOption(), [
				'version' => $result['success'] ? $version : ($state['version'] ?? null),
				'error'   => $result['success'] ? '' : mb_substr($result['message'], 0, 1000),
				'at'      => time(),
			]);
		}
		finally {
			if ($locked) $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
		}
	}

	public function autoMigrateNotice(): void {
		$error = ((array)get_site_option($this->stateOption(), []))['error'] ?? '';

		if ($error === '' || !current_user_can('activate_plugins')) return;

		echo '<div class="notice notice-error"><p>' . sprintf(
			esc_html($this->funcs->_trans('Plugin "%s" could not update its database tables. It will try again in a few minutes. Error: %s', [], true)),
			'<strong>' . esc_html($this->funcs->_getPluginData()['Name']) . '</strong>',
			'<code>' . esc_html($error) . '</code>'
		) . '</p></div>';
	}

	/*
	 *
	 */

	/**
	 * So sánh migration file và DB
	 */
	public function diff() {
		return [
			'missing_tables'   => $this->getMissingTables(),
			'missing_versions' => $this->getMissingMigrationVersions(),
		];
	}

	/**
	 * Tạo bảng migration nếu thiếu
	 */
	public function repair() {
		$app    = $this->funcs->_getApplication();
		$schema = $app['db']->connection()->getSchemaBuilder();
		$result = [];

		if (!$schema->hasTable($this->migrationTable)) {
			$schema->create($this->migrationTable, function($table) {
				$table->increments('id');
				$table->string('migration')->unique();
				$table->integer('batch')->default(0);
			});
			$result[] = 'Created table: ' . $this->migrationTable;
		}

		return $result;
	}

	/**
	 * Chạy migrate()
	 */
	public function migrate($seed = false) {
		try {
			$app     = $this->funcs->_getApplication();
			$artisan = $app->make(ArtisanKernel::class);
			$missing = $this->getMissingMigrationVersions();

			if (empty($missing)) {
				return ['success' => true, 'data' => null, 'message' => 'Database is now in latest version.'];
			}

			$params = [
				'--path'     => $this->migrationPaths(),
				'--realpath' => true,
				'--force'    => true,
			];

			if ($seed) {
				$params['--seed'] = true;
			}

			$artisan->call('migrate', $params);

			return ['success' => true, 'data' => null, 'message' => 'Migrate database' . ($seed ? ' and seeding data ' : '') . 'successfully!'];
		}
		catch (\Throwable $e) {
			return ['success' => false, 'data' => null, 'message' => $e->getMessage()];
		}
	}

	/**
	 * Nơi chứa migration: thư mục của plugin (kèm mọi thư mục con) và của các package cài thêm.
	 */
	protected function migrationPaths(): array {
		$paths = $this->funcs->_getApplication('migrator')->paths();

		if (is_dir($this->migrationPath)) {
			$paths[] = $this->migrationPath;
			foreach (Finder::create()->directories()->in($this->migrationPath) as $dir) {
				$paths[] = $dir->getRealPath();
			}
		}

		return $paths;
	}

	/**
	 * Tên đầy đủ (có tiền tố) của các bảng do migration tạo ra, của plugin và của package, kể cả bảng "migrations".
	 *
	 * Chạy up() ở chế độ "pretend": Laravel chỉ ghi lại câu SQL, không gửi tới CSDL. Nhờ vậy lấy được đúng tên bảng
	 * mà không cần khai báo tay mỗi lần thêm migration.
	 */
	public function createdTables(): array {
		$app      = $this->funcs->_getApplication();
		$db       = $app['db'];
		$migrator = $app['migrator'];

		// Migration có thể ghi vào nhiều connection: "pretend" tất cả để không câu nào chạy thật.
		$connections = [];
		foreach (array_keys((array)$app['config']['database.connections']) as $name) {
			try {
				$connections[$name] = $db->connection($name);
			}
			catch (\Throwable $e) {} // Driver chưa cài (vd: mongodb).
		}

		$tables = [$db->connection()->getTablePrefix() . ($app['config']['database.migrations.table'] ?? 'migrations')];

		foreach ($migrator->getMigrationFiles($this->migrationPaths()) as $file) {
			$previous = $db->getDefaultConnection();

			$run = function() use ($migrator, $db, $file) {
				try {
					$migration = (fn() => $this->resolvePath($file))->call($migrator);
					$db->setDefaultConnection($migration->getConnection() ?: $db->getDefaultConnection());
					$migration->up();
				}
				catch (\Throwable $e) {} // Giữ các câu SQL đã ghi được trước khi lỗi.
			};

			foreach ($connections as $connection) {
				$run = function() use ($run, $connection, &$tables) {
					foreach ($connection->pretend($run) as $query) {
						// Chỉ lấy bảng nằm trong CSDL của WordPress.
						if (
							$connection->getDatabaseName() === DB_NAME
							&& preg_match('/^\s*create table (?:if not exists )?`?(\w+)`?/i', $query['query'], $matches)
						) {
							$tables[] = $matches[1];
						}
					}
				};
			}

			try {
				$run();
			}
			finally {
				$db->setDefaultConnection($previous);
			}
		}

		return $tables;
	}

	/**
	 * Xóa toàn bộ bản ghi migration
	 */
	public function deleteAllMigrations() {
		$app    = $this->funcs->_getApplication();
		$schema = $app['db']->connection()->getSchemaBuilder();
		$db     = $app['db'];

		if ($schema->hasTable($this->migrationTable)) {
			$db->table($this->migrationTable)->truncate();
			return ['success' => true, 'data' => null, 'message' => 'Deleted all migrations successfully!'];
		}

		return ['success' => false, 'data' => null, 'message' => 'Missing table: ' . $this->migrationTable];
	}

	/**
	 * Lấy danh sách bảng được định nghĩa trong file migration
	 */
	public function getDefinedDatabaseTables($database = null) {
		$fs      = new Filesystem();
		$defined = [];

		if (!$fs->isDirectory($this->migrationPath)) {
			return $defined;
		}

		$files = $fs->allFiles($this->migrationPath);

		foreach ($files as $file) {
			$content = $fs->get($file->getPathname());
			if (@preg_match_all('/(?:->|::)create\s*\(\s*[\'"]([^\'"]+)[\'"]/i', $content, $matches)) {
				foreach ($matches[1] as $table) {
					$defined[] = $table;
				}
			}
		}

		return array_values(array_unique($defined));

		/**
		 * V2:\
		 * Lấy danh sách bảng được tạo bởi ứng dụng hiện tại\
		 * bằng cách sử dụng "information_schema.tables"
		 */

//		$app     	= $this->funcs->_getApplication();
//		$db      	= $app->make('db');
//		$connection = $db->connection($database ?? $this->funcs->_config('database.default'));
//		$dbName 	= $connection->getDatabaseName();
//		$prefix     = $connection->getTablePrefix();
//
//		if (empty($prefix)) {
//			// No prefix configured for connection. Aborting to protect WordPress tables.
//			return [];
//		}
//
//		// Lấy danh sách bảng từ "information_schema.tables".
//		$tables = $connection->select("
//			SELECT table_name
//			FROM information_schema.tables
//			WHERE table_schema = ?
//			  AND table_name LIKE ?
//		", [$dbName, $prefix.'%']);
//
//		// Tạo danh sách tên bảng không có prefix.
//		$tableNames = array_map(function ($t) use ($prefix) {
//			return str_starts_with($t->table_name, $prefix)
//				? substr($t->table_name, strlen($prefix))
//				: $t->table_name;
//		}, $tables);
//
//		return $tableNames;

		/**
		 * V3. Sử dụng getTableListing().
		 */
//		$app     	= $this->funcs->_getApplication();
//		$db      	= $app->make('db');
//		$connection = $db->connection($database ?? $this->funcs->_config('database.default'));
//		$dbName 	= $connection->getDatabaseName();
//		$prefix     = $connection->getTablePrefix();
//		$tables 	= $connection->getSchemaBuilder()->getTableListing();
//		return $tables;
	}

	/**
	 * Kiểm tra toàn bộ DB version
	 */
	public function checkDatabaseVersion() {
		$result = $this->checkDatabaseVersionNewest();
		if ($result['result']) {
			$result = $this->checkMigrationFolderNotEmpty();
		}
		if ($result['result']) {
			$result = $this->checkAllDatabaseTableExists();
		}
		return $result;
	}

	/**
	 * Database đã ở version mới nhất chưa?
	 */
	public function checkDatabaseVersionNewest() {
		$app    = $this->funcs->_getApplication();
		$schema = $app->bound('db') ? $app['db']->connection()->getSchemaBuilder() : null;

		if (!$schema?->hasTable($this->migrationTable)) {
			return [
				'result' => false,
				'type'   => 'check_database_version_newest',
				'reason' => 'Missing table: ' . $this->migrationTable,
			];
		}

		$missing = $this->getMissingMigrationVersions(true);

		return [
			'result'           => empty($missing),
			'type'             => 'check_database_version_newest',
			'missing_versions' => $missing,
		];
	}

	/**
	 * Thư mục migrations có file không
	 */
	public function checkMigrationFolderNotEmpty() {
		$fs    = new Filesystem();
		$count = 0;

		if ($fs->isDirectory($this->migrationPath)) {
			$count = count($fs->files($this->migrationPath));
		}

		return [
			'result' => $count > 0,
			'type'   => 'check_migration_folder_not_empty',
			'count'  => $count,
		];
	}

	/**
	 * DB có đầy đủ bảng không
	 */
	public function checkAllDatabaseTableExists() {
		$app    = $this->funcs->_getApplication();
		$schema = $app['db']->connection()->getSchemaBuilder();

		$definedTables = $this->getDefinedDatabaseTables();
		$missing       = [];

		foreach ($definedTables as $table) {
			if (!$schema->hasTable($table)) {
				$missing[] = $table;
			}
		}

		return [
			'result'         => empty($missing),
			'type'           => 'check_all_database_table_exists',
			'missing_tables' => $missing,
		];
	}

	/**
	 * Xóa bảng.
	 */
	public function dropDatabaseTable($tableName) {
		// PHP 8.1+
		$app           = $this->funcs->_getApplication('db');
		$schemaBuilder = $app->connection()->getSchemaBuilder();
		$schemaBuilder->withoutForeignKeyConstraints(function() use ($tableName, $schemaBuilder) {
			$schemaBuilder->dropIfExists($tableName);
		});
		return $tableName;
	}

	/**
	 * Xóa toàn bộ bảng.
	 */
	public function dropAllDatabaseTables($extraDropDatabaseTables = [], $output = null) {
		$app                   = $this->funcs->_getApplication();
//		$schema                = $app['db']->connection()->getSchemaBuilder();
		$tz                    = function_exists('wp_timezone') ? wp_timezone() : new \DateTimeZone('Asia/Ho_Chi_Minh');
		$dt                    = new \DateTime('now', $tz);
		$timestamp             = '[' . $dt->format('Y-m-d H:i:s') . ']';
		$definedDatabaseTables = $this->getDefinedDatabaseTables();
//		$currentDatabaseTables = $schema->getTableListing();
//		$definedDatabaseTables = array_merge($definedDatabaseTables, $currentDatabaseTables);
		$definedDatabaseTables = array_merge($definedDatabaseTables, ['migrations']);
		// Bảng của package cũng phải xoá: bản ghi "migrations" mất rồi thì lần migrate sau sẽ tạo lại chúng.
		$prefix                = $app['db']->connection()->getTablePrefix();
		$definedDatabaseTables = array_merge($definedDatabaseTables, array_map(
			fn($table) => substr($table, strlen($prefix)),
			array_filter($this->createdTables(), fn($table) => str_starts_with($table, $prefix))
		));
		$definedDatabaseTables = array_merge($definedDatabaseTables, $extraDropDatabaseTables);
		$definedDatabaseTables = array_unique($definedDatabaseTables);

		foreach ($definedDatabaseTables as $definedDatabaseTable) {
			$tableDropped = $this->dropDatabaseTable($definedDatabaseTable);
			if ($output) {
				$output->writeln($timestamp . ' <fg=green>[✓] Dropped table: ' . $tableDropped . '</>');
			}
		}
		return [
			'success' => true,
			'data'    => $definedDatabaseTables,
			'message' => 'Drop all database tables successfully!',
		];
	}

	/**
	 * Danh sách bảng chưa tồn tại
	 */
	protected function getMissingTables() {
		$app    = $this->funcs->_getApplication();
		$schema = $app['db']->connection()->getSchemaBuilder();

		$defined = $this->getDefinedDatabaseTables();
		$missing = [];

		foreach ($defined as $table) {
			if (!$schema->hasTable($table)) {
				$missing[] = $table;
			}
		}

		return $missing;
	}

	/**
	 * Lấy danh sách file migration chưa có trong DB
	 */
	protected function getMissingMigrationVersions($hasMigrationsTable = false) {
		$app    = $this->funcs->_getApplication();
		$schema = $app['db']->connection()->getSchemaBuilder();
		$db     = $app['db'];
		$files  = array_keys($app['migrator']->getMigrationFiles($this->migrationPaths()));

		if (!$hasMigrationsTable && !$schema->hasTable($this->migrationTable)) {
			$executed = [];
		}
		else {
			$executed = $db->table($this->migrationTable)->pluck('migration')->toArray();
		}

		return array_diff($files, $executed);
	}

}
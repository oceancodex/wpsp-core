<?php

namespace WPSPCORE\App\WordPress\Deactivation;

use WPSPCORE\App\Cache\CachePrefix;
use WPSPCORE\App\Database\OptionModel;
use WPSPCORE\BaseInstances;

/**
 * Hộp thoại hiện ra khi quản trị viên bấm "Ngừng kích hoạt" ở trang Plugin:
 *
 * - Chọn hoặc viết lý do ngừng kích hoạt.
 * - Chọn giữ hay xoá dữ liệu của plugin (mặc định: giữ).
 *
 * Lựa chọn được lưu trong option "{short_name}_deactivation". KHÔNG xoá gì lúc ngừng kích hoạt, vì nhiều người
 * chỉ tắt tạm để kiểm tra lỗi. Dữ liệu chỉ bị xoá khi plugin bị XOÁ khỏi trang Plugin (xem uninstall.php).
 *
 * Danh sách dữ liệu cần xoá được lập sẵn tại đây, lúc plugin còn chạy: khi gỡ cài đặt, WordPress chỉ gọi
 * uninstall.php chứ không nạp plugin. Danh sách ghi tên chính xác thay vì xoá theo tiền tố, vì tiền tố
 * "wpsp_" cũng khớp với dữ liệu của plugin khác như "wpsp_lite_...".
 *
 * Ngừng kích hoạt hàng loạt hoặc bằng WP-CLI không hiện hộp thoại → dữ liệu được giữ.
 */
abstract class BaseDeactivation extends BaseInstances {

	/** false: tắt hộp thoại, nút "Ngừng kích hoạt" hoạt động như bình thường. */
	public $enabled = true;

	/** View của hộp thoại. */
	public $view = 'deactivation.modal';

	/*
	 *
	 */

	/**
	 * Phải gọi trực tiếp khi nạp plugin, không đặt trong hook "init":
	 * lúc kích hoạt, WordPress nạp plugin sau khi "init" đã chạy xong.
	 */
	public function init() {
		if (!$this->enabled || !function_exists('add_action')) {
			return;
		}

		register_activation_hook($this->funcs->_getMainFilePath(), [$this, 'resetChoice']);

		if (is_admin()) {
			add_action('wp_ajax_' . $this->name(), [$this, 'save']);
			add_action('admin_footer-plugins.php', [$this, 'render']);
		}
	}

	/** Tên dùng chung cho option, action AJAX, nonce và id của hộp thoại. */
	public function name(): string {
		return $this->funcs->_getAppShortName() . '_deactivation';
	}

	/*
	 * Phần plugin có thể ghi đè.
	 */

	/** Các lý do cho sẵn: [mã => nhãn]. */
	public function reasons(): array {
		return [];
	}

	/** Tên các option sẽ xoá. */
	public function options(): array {
		return array_merge($this->optionModels(), $this->widgetOptions(), [
			$this->funcs->_getAppShortName() . '_custom_roles',     // RoleManager.
			'external_updates-' . $this->funcs->_getTextDomain(),   // Kiểm tra bản cập nhật.
		]);
	}

	/** Option dùng chung cho cả mạng multisite (update_site_option()). Website thường: giống option bình thường. */
	public function networkOptions(): array {
		$prefix = $this->funcs->_getAppShortName();

		return [$prefix . '_db_state', $prefix . '_app_key']; // Migration::autoMigrate(), Funcs::_siteAppKey().
	}

	/** Tên đầy đủ (có tiền tố) của các bảng sẽ xoá. */
	public function tables(): array {
		return $this->migrationTables();
	}

	/** Các meta_key trong bảng usermeta sẽ xoá. */
	public function userMeta(): array {
		$prefix = $this->funcs->_getAppShortName();

		return [$prefix . '_api_token', $prefix . '_email_verified'];
	}

	/** Lý do vừa được lưu. Ghi đè để gửi về máy chủ của bạn; mặc định không gửi đi đâu. */
	public function saved(array $record): void {}

	/*
	 *
	 */

	/** In hộp thoại ở chân trang Plugin. */
	public function render(): void {
		if (!$this->canDeactivate()) {
			return;
		}

		$this->inContext(function() {
			echo $this->funcs->_view($this->view, [
				'id'       => $this->name(),
				'basename' => $this->basename(),
				'title'    => $this->funcs->_getPluginData()['Name'],
				'reasons'  => $this->reasons(),
				'action'   => $this->name(),
				'nonce'    => wp_create_nonce($this->name()),
				'ajaxUrl'  => admin_url('admin-ajax.php'),
			])->render();
		});
	}

	/** AJAX: lưu lý do và lựa chọn dữ liệu, trước khi trình duyệt chuyển tới link ngừng kích hoạt. */
	public function save(): void {
		if (!check_ajax_referer($this->name(), '_nonce', false) || !$this->canDeactivate()) {
			wp_send_json_error(null, 403);
		}

		$reason = sanitize_key(wp_unslash($_POST['reason'] ?? ''));
		$delete = ($_POST['delete_data'] ?? '') === '1';

		$record = [
			'reason'      => array_key_exists($reason, $this->reasons()) ? $reason : '',
			'note'        => mb_substr(sanitize_textarea_field(wp_unslash($_POST['note'] ?? '')), 0, 1000),
			'user_id'     => get_current_user_id(),
			'at'          => time(),
			'delete_data' => $delete,
			'data'        => $delete ? $this->inContext(fn() => $this->collectData()) : [],
		];

		update_option($this->name(), $record, false);

		$this->saved($record);
		do_action($this->name() . '_saved', $record);

		wp_send_json_success();
	}

	/** Kích hoạt lại: bỏ lựa chọn "xoá dữ liệu" của lần trước để không xoá nhầm về sau. */
	public function resetChoice(): void {
		$record = get_option($this->name());

		if (is_array($record) && !empty($record['delete_data'])) {
			update_option($this->name(), array_merge($record, ['delete_data' => false, 'data' => []]), false);
		}
	}

	/*
	 *
	 */

	/** Danh sách dữ liệu để uninstall.php xoá. */
	protected function collectData(): array {
		$clean       = fn(array $names) => array_values(array_unique(array_filter($names, fn($name) => is_string($name) && $name !== '')));
		$cachePrefix = $this->cachePrefix();

		return [
			'options'         => $clean($this->options()),
			'network_options' => $clean($this->networkOptions()),
			'tables'          => $clean($this->tables()),
			'user_meta'       => $clean($this->userMeta()),
			// Khoá transient có dạng "{prefix}.{key}": dấu "." giúp không khớp nhầm plugin có tên dài hơn.
			'transients'      => $clean([CachePrefix::keyPrefix($cachePrefix)]),
			// wp-content/cache/{tên}.
			'cache_dirs'      => $cachePrefix === '' ? [] : [CachePrefix::base($cachePrefix)],
			// wp-content/uploads/{tên}.
			'storage_dirs'    => $this->storageDirs(),
		];
	}

	/** Thư mục storage nằm trong uploads (xem WPSP::storagePath()). Storage trong plugin tự mất khi xoá plugin. */
	protected function storageDirs(): array {
		$uploads = defined('UPLOADS') && !is_multisite() ? ABSPATH . UPLOADS : WP_CONTENT_DIR . '/uploads';
		$storage = $this->funcs->_getStoragePath();

		return dirname($storage) === $this->funcs->_normalizePath(rtrim($uploads, '/\\')) ? [basename($storage)] : [];
	}

	/** Prefix mà cache của plugin đang dùng thật. */
	protected function cachePrefix(): string {
		return (string)$this->funcs->_config('cache.prefix');
	}

	/** Option của các OptionModel trong app/Models. */
	protected function optionModels(): array {
		$classes = $this->funcs->_getAllClassesInDir(
			$this->funcs->_getAppPath('Models'),
			$this->funcs->_getRootNamespace() . '\App\Models'
		);

		return array_map(
			fn($class) => $class::optionName(),
			array_filter($classes, fn($class) => is_subclass_of($class, OptionModel::class) && !(new \ReflectionClass($class))->isAbstract())
		);
	}

	/** Option "widget_{id_base}" của các widget do plugin này đăng ký. */
	protected function widgetOptions(): array {
		global $wp_widget_factory;

		$namespace = $this->funcs->_getRootNamespace() . '\\';
		$widgets   = array_filter($wp_widget_factory->widgets ?? [], fn($widget) => str_starts_with(get_class($widget), $namespace));

		return array_values(array_map(fn($widget) => $widget->option_name, $widgets));
	}

	/**
	 * Các bảng do migration tạo ra (của plugin và của package cài thêm), kể cả bảng "migrations".
	 *
	 * Chạy up() ở chế độ "pretend": Laravel chỉ ghi lại câu SQL, không gửi tới CSDL. Nhờ vậy lấy được đúng tên bảng
	 * mà không cần khai báo tay mỗi lần thêm migration.
	 */
	protected function migrationTables(): array {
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

		foreach ($migrator->getMigrationFiles(array_merge($migrator->paths(), [$app->databasePath('migrations')])) as $file) {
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

	protected function basename(): string {
		return plugin_basename($this->funcs->_getMainFilePath());
	}

	protected function canDeactivate(): bool {
		return current_user_can('deactivate_plugin', $this->basename());
	}

	/** Chạy trong đúng ngữ cảnh của plugin này khi có nhiều plugin WPSP cùng bật. */
	protected function inContext(callable $callback) {
		return $this->funcs->_withContext($callback);
	}

}

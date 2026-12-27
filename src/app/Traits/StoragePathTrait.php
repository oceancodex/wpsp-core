<?php

namespace WPSPCORE\App\Traits;

/**
 * Nơi lưu tệp tải lên, log, session... của plugin.
 *
 * Mặc định là thư mục storage/ trong plugin. WordPress xoá cả thư mục plugin mỗi lần cập nhật, nên plugin phát hành cho
 * người khác dùng cần ghi đè storagePath() bằng uploadsStoragePath() (xem WPSP.php của plugin).
 */
trait StoragePathTrait {

	private ?string $uploadsStoragePath = null;

	public function storagePath() {
		return $this->mainPath . '/storage';
	}

	/**
	 * wp-content/uploads/{$name}, tự tạo ở lần đầu. Dùng chung cho cả mạng multisite, giống các bảng của plugin.
	 * Không tạo được (thư mục chỉ đọc...) thì dùng storage/ của plugin.
	 */
	protected function uploadsStoragePath(string $name): string {
		return $this->uploadsStoragePath ??= $this->prepareUploadsStorage($name) ?? $this->mainPath . '/storage';
	}

	private function prepareUploadsStorage(string $name): ?string {
		if (!$uploads = $this->uploadsBasePath()) {
			return null;
		}

		$path = $uploads . '/' . $name;

		// Tệp này được ghi sau cùng: có nó nghĩa là thư mục đã được tạo đầy đủ.
		if (is_file($path . '/index.php')) {
			return $path;
		}

		foreach (['app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/testing', 'logs'] as $directory) {
			if (!is_dir("$path/$directory") && !@mkdir("$path/$directory", 0755, true) && !is_dir("$path/$directory")) {
				return null;
			}
		}

		if (@file_put_contents($path . '/.htaccess', $this->storageHtaccess()) === false) {
			return null;
		}

		$this->copyStorageFiles($this->mainPath . '/storage/app', $path . '/app');

		return @file_put_contents($path . '/index.php', "<?php\n// Silence is golden.\n") === false ? null : $path;
	}

	private function uploadsBasePath(): ?string {
		if (defined('WP_CONTENT_DIR')) {
			return defined('UPLOADS') && !is_multisite()
				? rtrim(ABSPATH . UPLOADS, '/\\')
				: WP_CONTENT_DIR . '/uploads';
		}

		// Không có WordPress (public/index.php, PHPUnit): suy ra từ vị trí của plugin.
		$plugins = dirname($this->mainPath);

		return basename($plugins) === 'plugins' ? dirname($plugins) . '/uploads' : null;
	}

	/** Chỉ app/public/ được mở từ trình duyệt. Nginx không đọc tệp này: xem mục "Protect private files" trong README. */
	private function storageHtaccess(): string {
		return <<<'HTACCESS'
			<IfModule mod_rewrite.c>
				RewriteEngine On
				RewriteRule \.(php\d?|phtml|phar|pht|phps|shtml|cgi|pl|py)(\.|$) - [F,NC,L]
				RewriteRule ^app/public/ - [L]
				RewriteRule ^ - [F,L]
			</IfModule>
			<IfModule !mod_rewrite.c>
				<IfModule mod_authz_core.c>
					Require all denied
				</IfModule>
				<IfModule !mod_authz_core.c>
					Deny from all
				</IfModule>
			</IfModule>

			HTACCESS;
	}

	/** Plugin đang chạy được đổi chỗ lưu: mang theo tệp đã tải lên, không ghi đè tệp đã có. */
	private function copyStorageFiles(string $from, string $to): void {
		foreach (is_dir($from) ? array_diff(scandir($from), ['.', '..', '.gitkeep', '.gitignore']) : [] as $name) {
			if (is_dir("$from/$name")) {
				is_dir("$to/$name") || @mkdir("$to/$name", 0755, true);
				$this->copyStorageFiles("$from/$name", "$to/$name");
			}
			elseif (!file_exists("$to/$name")) {
				@copy("$from/$name", "$to/$name");
			}
		}
	}

}
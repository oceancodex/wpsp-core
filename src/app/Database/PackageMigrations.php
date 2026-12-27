<?php

namespace WPSPCORE\App\Database;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Migrations\Migrator;

/**
 * Nhiều package (bavix/laravel-wallet, spatie/laravel-settings...) chỉ khai báo migration khi chạy bằng dòng lệnh.
 * Trên website của khách, plugin migrate trong một request web (xem Migration::autoMigrate()) nên không thấy các migration
 * đó: bảng của package không được tạo, và lúc gỡ cài đặt cũng không biết để xoá.
 *
 * Vì vậy mỗi khi một lệnh artisan chạy xong, lớp này ghi lại vị trí các migration của package. Request web đọc lại từ tệp đó.
 * Tệp phải được gửi kèm khi phát hành plugin (scoper.inc.php đã giữ lại).
 */
class PackageMigrations {

	public static function path(Application $app): string {
		return $app->bootstrapPath('cache/package-migrations.php');
	}

	/** Dòng lệnh: ghi lại danh sách, chỉ khi có thay đổi. */
	public static function remember(Application $app): void {
		$paths = array_filter(array_map(fn($path) => static::relativePath($app, $path), $app['migrator']->paths()));
		$paths = array_values(array_unique($paths));
		sort($paths);

		$file = static::path($app);

		if (!$paths) {
			if (is_file($file)) @unlink($file);
			return;
		}

		$content = "<?php\n\n// Tự sinh khi chạy lệnh artisan, đừng sửa tay. Hãy gửi kèm tệp này khi phát hành plugin.\nreturn " . var_export($paths, true) . ";\n";

		if ((!is_file($file) || file_get_contents($file) !== $content) && is_writable(dirname($file))) {
			$app['files']->replace($file, $content);
		}
	}

	/** Request web: khai báo lại các thư mục đã ghi. */
	public static function load(Application $app, Migrator $migrator): void {
		if (!is_file($file = static::path($app))) return;

		foreach ((array)require $file as $path) {
			// Package chỉ dùng khi lập trình (require-dev) không có trong bản phát hành.
			if (file_exists($path = $app->basePath($path))) {
				$migrator->path($path);
			}
		}
	}

	/** Đường dẫn tính từ thư mục plugin, vì plugin nằm ở chỗ khác trên website của khách. */
	protected static function relativePath(Application $app, string $path): ?string {
		$normalize = fn($path) => str_replace('\\', '/', (string)realpath($path));

		$path = $normalize($path);
		$base = $normalize($app->basePath());

		if ($path === '') return null;
		if (str_starts_with($path, $base . '/')) return substr($path, strlen($base) + 1);

		// Package được Composer cài bằng liên kết (repository kiểu "path"): đổi về vị trí của nó trong vendor.
		foreach (glob($base . '/vendor/*/*', GLOB_ONLYDIR) ?: [] as $package) {
			$real = $normalize($package);
			if ($real !== '' && str_starts_with($path, $real . '/')) {
				return substr($package, strlen($base) + 1) . substr($path, strlen($real));
			}
		}

		return null;
	}

}
<?php

namespace WPSPCORE\App\View;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\PackageManifest;

/**
 * Package Laravel gọi __('...', ['tên' => 'giá trị']), nhưng trong WordPress hàm chạy thật là __() của WordPress:
 * nó coi mảng là text domain → TypeError, và không đọc tệp dịch của Laravel.
 *
 * Code trong một namespace gọi __() thì PHP tìm hàm trong namespace đó trước, không có mới dùng hàm toàn cục.
 * Lớp này quét vendor và khai báo thêm __() trong từng namespace của package có gọi nó.
 * __() của WordPress, của theme và của plugin khác giữ nguyên.
 *
 * Mặc định tắt, bật bằng config('app.package_translations').
 * Không xử lý được code gọi thẳng \__() và code không có namespace.
 */
class PackageTranslations {

	/**
	 * Phải gọi trước khi code của package chạy: PHP nhớ hàm đã tìm được ở mỗi chỗ gọi.
	 */
	public static function load(Application $app): void {
		if (!$app['config']->get('app.package_translations')) return;

		$file = static::path($app);

		// Chưa có tệp, hoặc Composer vừa cài / cập nhật / gỡ package → quét lại.
		if (!is_file($file) || @filemtime($file) < @filemtime(static::installedPath($app))) {
			try {
				static::build($app);
			}
			catch (\Throwable $e) {
				// Thiếu bản dịch của package không được làm sập site.
				error_log('[WPSP] Package translations: ' . $e->getMessage());
			}
		}

		if (is_file($file)) {
			require_once $file;
		}
	}

	/**
	 * Quét vendor, ghi lại tệp khai báo và trả về danh sách namespace đã khai báo.
	 */
	public static function build(Application $app): array {
		$file = static::path($app);

		// Kiểm tra trước khi quét, để thư mục không ghi được thì không phải quét lại ở mỗi request.
		if (!is_writable(dirname($file))) {
			throw new \RuntimeException('The ' . dirname($file) . ' directory must be present and writable.');
		}

		$namespaces = static::scan($app);
		$content    = "<?php\n\n// Tự sinh, đừng sửa tay. Tạo lại: php artisan package:translations\n";

		foreach ($namespaces as $namespace) {
			$content .= "\nnamespace $namespace {\n"
				. "\tif (!function_exists(__NAMESPACE__ . '\\__')) {\n"
				. "\t\tfunction __(\$key = null, \$replace = [], \$locale = null) {\n"
				. "\t\t\treturn \\" . Translation::class . "::get(\$key, \$replace, \$locale);\n"
				. "\t\t}\n"
				. "\t}\n"
				. "}\n";
		}

		// Ghi ra tệp tạm rồi đổi tên, để request khác không đọc phải tệp đang ghi dở.
		$temp = $file . '.' . uniqid('', true) . '.tmp';
		file_put_contents($temp, $content);

		if (!@rename($temp, $file)) {
			@unlink($temp); // Windows: request khác đang giữ tệp, tức là nó vừa ghi xong cùng nội dung.
		}

		if (function_exists('opcache_invalidate')) {
			@opcache_invalidate($file, true);
		}

		return $namespaces;
	}

	/*
	 *
	 */

	protected static function path(Application $app): string {
		return $app->bootstrapPath('cache/translations.php');
	}

	protected static function installedPath(Application $app): string {
		return $app->make(PackageManifest::class)->vendorPath . '/composer/installed.json';
	}

	/**
	 * Các namespace có gọi __() trong những package dùng Laravel.
	 */
	protected static function scan(Application $app): array {
		$installedPath = static::installedPath($app);

		if (!is_file($installedPath)) return [];

		$installed = json_decode(file_get_contents($installedPath), true);
		$found     = [];

		foreach (static::laravelPackages($installed['packages'] ?? $installed) as $package) {
			$root = realpath(dirname($installedPath) . '/' . ($package['install-path'] ?? '../' . $package['name']));

			// Bỏ qua chính wpsp-core: __() ở đây là của WordPress.
			if (!$root || str_starts_with(__DIR__, $root . DIRECTORY_SEPARATOR)) continue;

			foreach (static::phpFiles($root, $package['autoload'] ?? []) as $file) {
				$code = file_get_contents($file);

				if (preg_match('/(?<![\w\\\\>:$])__\s*\(/', $code)) {
					$found += static::namespacesCalling($code);
				}
			}
		}

		ksort($found);

		return array_keys($found);
	}

	/**
	 * laravel/framework, các package cần Laravel, và các package cần những package đó (vd: các phần của Filament).
	 */
	protected static function laravelPackages(array $packages): array {
		$laravel = ['laravel/framework' => true];

		do {
			$count = count($laravel);

			foreach ($packages as $package) {
				foreach (array_keys($package['require'] ?? []) as $require) {
					if (isset($laravel[$require]) || str_starts_with($require, 'illuminate/')) {
						$laravel[$package['name']] = true;
					}
				}
			}
		} while (count($laravel) > $count);

		return array_filter($packages, fn($package) => isset($laravel[$package['name']]));
	}

	/**
	 * Tệp PHP mà package khai báo trong "autoload". View Blade đã được chuyển __() lúc biên dịch (xem AppServiceProvider).
	 */
	protected static function phpFiles(string $root, array $autoload): \Generator {
		$paths = [];

		foreach (['psr-4', 'psr-0', 'classmap', 'files'] as $type) {
			$declared = $autoload[$type] ?? [];

			array_walk_recursive($declared, function($path) use (&$paths, $root) {
				$paths[] = realpath($root . '/' . $path);
			});
		}

		foreach (array_unique(array_filter($paths)) as $path) {
			if (is_file($path)) {
				yield $path;
				continue;
			}

			$files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
				fn($file) => $file->isDir()
					? !in_array($file->getFilename(), ['tests', 'vendor', 'node_modules'], true)
					: str_ends_with($file->getFilename(), '.php') && !str_ends_with($file->getFilename(), '.blade.php')
			));

			foreach ($files as $file) {
				yield $file->getPathname();
			}
		}
	}

	/**
	 * Đọc theo token để không nhầm với chuỗi, chú thích, $this->__(), Lop::__() hoặc \__().
	 *
	 * @return array<string, true>
	 */
	protected static function namespacesCalling(string $code): array {
		$tokens    = array_values(array_filter(\PhpToken::tokenize($code), fn($token) => !$token->isIgnorable()));
		$namespace = '';
		$found     = [];

		foreach ($tokens as $i => $token) {
			$next = $tokens[$i + 1] ?? null;

			if ($token->is(T_NAMESPACE)) {
				$namespace = $next?->is([T_STRING, T_NAME_QUALIFIED]) ? $next->text : '';
			}
			elseif (
				$namespace !== ''
				&& $token->is(T_STRING)
				&& $token->text === '__'
				&& $next?->text === '('
				&& !$tokens[$i - 1]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW])
			) {
				$found[$namespace] = true;
			}
		}

		return $found;
	}

}

<?php

namespace WPSPCORE\App\Support;

/**
 * Giữ cho biến trong .env của plugin WPSP này không lọt vào config của plugin WPSP khác.
 *
 * Biến môi trường (env(), getenv(), $_ENV, $_SERVER) là của chung cả tiến trình PHP. Biến có tiền tố của plugin (vd: WPSP_APP_NAME)
 * không trùng ai, nhưng biến của package thì không có tiền tố (JWT_SECRET, OPENAI_API_KEY, TELESCOPE_ENABLED...):
 *
 * - Plugin nạp sau thấy cả biến chỉ khai báo trong .env của plugin nạp trước.
 * - Plugin đóng gói bằng PHP-Scoper có Dotenv riêng, coi biến của plugin nạp trước là biến của máy chủ nên không ghi đè
 *   → dùng nhầm JWT_SECRET của plugin kia.
 * - Tiến trình con (queue:listen, Concurrency, lịch chạy nền) nhận biến từ tiến trình cha, cũng coi là biến của máy chủ.
 *
 * Vì vậy: ẩn các biến đó trong lúc plugin khởi động (đọc .env, config, provider), xong thì trả lại những biến plugin này
 * không khai báo, để env() của plugin nạp trước vẫn đọc được. Biến do máy chủ đặt thì không bao giờ bị đụng tới.
 *
 * Hai plugin cùng khai báo một biến: config của mỗi plugin luôn đúng, còn env() gọi sau khi khởi động trả về giá trị của
 * plugin nạp sau cùng. Vì vậy hãy đọc các biến này qua config(), như Laravel khuyên.
 *
 * Được gọi ở WPSP::buildApplication(), WPSP::bootstrap() và WPSP::setApplication*().
 */
class SharedEnv {

	/**
	 * Tên các biến mà các plugin WPSP đã nạp từ .env, dạng "TÊN:mã,TÊN:mã". Mã để biết giá trị có bị nơi khác đổi hay chưa.
	 * Phải là biến môi trường, không phải static: plugin đóng gói (class riêng) và tiến trình con cũng cần đọc được.
	 */
	private const REGISTRY = 'WPSP_SHARED_ENV';

	/** Các biến đang ẩn: tên => [giá trị trong $_ENV, $_SERVER, getenv()]. */
	private static array $hidden = [];

	/**
	 * Trước khi một plugin khởi động: ẩn các biến lấy từ .env của các plugin WPSP khác.
	 */
	public static function booting(): void {
		self::booted(); // Plugin trước lỗi giữa chừng thì chưa kịp trả lại.

		foreach (self::registry() as $name => $checksum) {
			$value = self::read($name);

			if ($value !== null && self::checksum($value) === $checksum) {
				self::$hidden[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
				self::write($name, null, null, false);
			}
		}
	}

	/**
	 * Vừa đọc xong .env của plugin: ghi nhớ các biến mới có.
	 *
	 * @param array  $before $_ENV trước khi đọc .env.
	 * @param string $prefix Tiền tố của plugin. Biến có tiền tố không trùng plugin nào nên không cần ghi nhớ.
	 */
	public static function loaded(array $before, string $prefix): void {
		$registry = self::registry();

		foreach (array_diff_key($_ENV, $before) as $name => $value) {
			if (is_string($value) && ($prefix === '' || !str_starts_with($name, $prefix))) {
				$registry[$name] = self::checksum($value);
			}
		}

		if ($registry) {
			$list = implode(',', array_map(fn($name, $checksum) => "$name:$checksum", array_keys($registry), $registry));
			self::write(self::REGISTRY, $list, $list, $list);
		}
	}

	/**
	 * Plugin đã khởi động xong: trả lại các biến đã ẩn mà plugin này không khai báo.
	 */
	public static function booted(): void {
		foreach (self::$hidden as $name => $values) {
			if (self::read($name) === null) {
				self::write($name, ...$values);
			}
		}

		self::$hidden = [];
	}

	/*
	 *
	 */

	/** @return array<string, string> Tên biến => mã. */
	private static function registry(): array {
		$registry = [];

		foreach (array_filter(explode(',', self::read(self::REGISTRY) ?? '')) as $item) {
			[$name, $checksum] = explode(':', $item) + [1 => ''];
			$registry[$name] = $checksum;
		}

		return $registry;
	}

	private static function checksum(string $value): string {
		return hash('crc32b', $value);
	}

	private static function read(string $name): ?string {
		$value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

		return is_string($value) ? $value : null;
	}

	private static function write(string $name, ?string $env, ?string $server, string|false $process): void {
		$_ENV[$name]    = $env;
		$_SERVER[$name] = $server;

		if ($env === null) {
			unset($_ENV[$name]);
		}
		if ($server === null) {
			unset($_SERVER[$name]);
		}

		// Nhiều hosting tắt putenv(). Khi đó Dotenv cũng không dùng tới nó.
		if (function_exists('putenv')) {
			putenv($process === false ? $name : "$name=$process");
		}
	}

}

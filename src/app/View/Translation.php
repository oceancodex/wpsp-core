<?php

namespace WPSPCORE\App\View;

class Translation {

	/**
	 * __() trong Blade: ưu tiên bản dịch của Laravel, không có thì dùng WordPress.
	 */
	public static function get($key = null, $replace = [], $locale = null) {
		// Kiểu WordPress: __('Tools', 'text-domain').
		if (is_string($replace)) {
			return \__($key, $replace);
		}

		if ($key === null) {
			return null;
		}

		$line = trans($key, $replace, $locale);

		return ($line === $key && !$replace) ? \__($key) : $line;
	}

}

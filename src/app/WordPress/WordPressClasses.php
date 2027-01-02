<?php

namespace WPSPCORE\App\WordPress;

class WordPressClasses {

	/** Các lớp của WordPress mà thành phần của plugin kế thừa. */
	protected const CLASSES = ['WP_List_Table', 'WP_Widget', 'Walker_Nav_Menu', 'WP_Customize_Control'];

	/**
	 * Dùng khi chạy không có WordPress: thay các lớp trên bằng lớp rỗng, chỉ khi có nơi cần tới.
	 */
	public static function register(): void {
		spl_autoload_register([static::class, 'load']);
	}

	public static function load(string $class): void {
		if (!defined('ABSPATH') && in_array($class, static::CLASSES, true)) {
			class_alias(get_class(new class {}), $class);
		}
	}

}

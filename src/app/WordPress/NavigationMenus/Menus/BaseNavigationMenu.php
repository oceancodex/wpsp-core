<?php

namespace WPSPCORE\App\WordPress\NavigationMenus\Menus;

use WPSPCORE\App\Traits\ObjectToArrayTrait;
use WPSPCORE\BaseInstances;

/**
 * @method static static instance
 */
abstract class BaseNavigationMenu extends BaseInstances {

	use ObjectToArrayTrait;

	public  $args 				  = null;

	// null = không khai báo → dùng giá trị mặc định của wp_nav_menu().
	public  $menu                 = null;
	public  $menu_class           = null;
	public  $menu_id              = '';            // The "id" attribute of the <ul> element.
	public  $container            = null;          // false hoặc '' = không có thẻ bao ngoài.
	public  $container_class      = '';
	public  $container_id         = '';
	public  $container_aria_label = '';
	public  $fallback_cb          = false;         // If the menu doesn’t exist, a callback function will fire.
	public  $before               = '';
	public  $after                = '';
	public  $link_before          = '';
	public  $link_after           = '';
	public  $echo                 = true;
	public  $depth                = 0;
	public  $walker               = null;
	public  $theme_location       = '';
	public  $items_wrap           = null;
	public  $item_spacing         = null;          // 'preserve' or 'discard'

	/*
	 *
	 */

	public function afterConstruct() {
		$this->args = new NavigationMenuData($this);
	}

	/**
	 * Ở class base con, sau khi custom properties thì cần chạy prepareArguments()\
	 * trong hàm afterBaseInstanceConstruct() vì hàm này chạy sau customProperties().
	 */
	public function afterBaseInstanceConstruct() {
		$this->prepareArguments();
	}

	/*
	 *
	 */

	public function renderNavMenu() {
		$args = array_filter($this->args->toArray(), fn($value) => $value !== null);

		// Có menu theo "menu", hoặc có menu được gán cho "theme_location".
		if (wp_get_nav_menu_object($args['menu']) || (!empty($args['theme_location']) && has_nav_menu($args['theme_location']))) {
			return wp_nav_menu($args);
		}

		// Gọi thẳng fallback thay vì để wp_nav_menu() gọi: khi không có "theme_location",
		// wp_nav_menu() sẽ lấy đại một menu bất kỳ đang có mục.
		if (!empty($args['fallback_cb']) && is_callable($args['fallback_cb'])) {
			return call_user_func($args['fallback_cb'], $args);
		}

		return false;
	}

	/*
	 *
	 */

	protected function prepareArguments() {
		foreach ($this->toArray() as $key => $value) {
			// "items_wrap" rỗng thì wp_nav_menu() không in ra mục nào.
			if ($value === null || ($key === 'items_wrap' && $value === '')) {
				continue;
			}

			if (property_exists($this->args, $key)) {
				$this->args->{$key} = $value;
			}
		}

		// Default menu name. basename() chỉ tách được "\" trên Windows.
		$this->args->menu = $this->args->menu ?: strtolower(basename(str_replace('\\', '/', static::class)));
	}

}
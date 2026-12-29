<?php

namespace WPSPCORE\App\WordPress\ThemeTemplates;

use WPSPCORE\BaseInstances;

abstract class BaseThemeTemplates extends BaseInstances {

	public $name              = null;
	public $label             = null;
	public $path              = null;
	public $post_types        = [];

	public $callback_function = null;

	/** Tên các template của WPSP, xem readOldTemplateValue(). */
	private static array $names = [];

	/*
	 *
	 */

	public function afterConstruct() {
		$this->overrideCallbackFunction($this->extraParams['callback_function'] ?? null);
		$this->overrideName($this->extraParams['full_path']);
		$this->templateInclude();
		$this->supportOldTemplateValue();
	}

	/*
	 *
	 */

	private function overrideCallbackFunction($callback_function = null) {
		if ($callback_function && $this->callback_function === null) {
			$this->callback_function = $callback_function;
		}
	}

	private function overrideName($name = null) {
		if ($name && !$this->name) {
			$this->name = $name;
		}
	}

	/*
	 *
	 */

	public function init($name = null) {
		$name = $this->name ?? $name;
		if ($name) {
			if (is_array($this->post_types)) {
				if (!empty($this->post_types)) {
					foreach ($this->post_types as $post_type) {
						$this->addThemeTemplate($name, $post_type);
					}
				}
				else {
					$this->addThemeTemplate($name);
				}
			}
			elseif (is_string($this->post_types) && $postType = $this->post_types) {
				$this->addThemeTemplate($name, $postType);
			}
		}
	}

	/*
	 *
	 */

	/**
	 * Thêm theme template vào danh sách template có sẵn của WordPress
	 *
	 * Method này sử dụng filter của WordPress để đăng ký một template tùy chỉnh
	 * vào danh sách các template có sẵn. Template sẽ xuất hiện trong dropdown
	 * "Template" khi chỉnh sửa post/page trong WordPress admin.
	 *
	 * @param string      $name     Tên của template (tên file hoặc tên tùy chỉnh)
	 * @param string|null $postType Loại post type cần áp dụng template (page, post, custom post type...). Null nếu áp dụng cho tất cả.
	 */
	public function addThemeTemplate($name, $postType = null) {
		if ($postType) {
			$postType = $postType . '_';
		}

		add_filter('theme_' . $postType . 'templates', function($templates) use ($name) {
			// Chỉ lưu tên, không lưu $this->path: giá trị này hiện công khai ở REST API, và đường dẫn đổi khi website chuyển máy chủ.
			$templates[$name . '.php'] = $this->label ?? $this->funcs->_config('app.short_name') . ' - Custom template';
			return $templates;
		}, $this->extraParams['priority'] ?? 10);
	}

	/*
	 *
	 */

	/**
	 * Sử dụng filter `template_include` để hiển thị giao diện post/page\
	 * theo theme template được chọn. Tại sao phải vậy?\
	 * Theme template được sử dụng trong theme với cấu trúc:\
	 * .../wp-content/themes/my-theme/{template_name}.php\
	 * Nhưng đây là môi trường plugin, vậy nên cần phải sử dụng hook để "ép" giao diện\
	 * hiển thị cho post/page theo template đuợc chọn.
	 */
	private function templateInclude() {
		if ($this->mainPath) {
			add_filter('template_include', function($template) {
				// Trang tìm kiếm, chuyên mục, blog...: global $post là bài đầu tiên của danh sách, không phải trang đang mở.
				if (!is_singular() || is_embed()) {
					return $template;
				}

				$seletedTemplateName = get_post_meta(get_queried_object_id(), '_wp_page_template', true);

				if ($seletedTemplateName && ($seletedTemplateName == $this->name || $seletedTemplateName == $this->name . '.php')) {
					$filePath = $this->path ?: $this->funcs->_getResourcesPath('/views/theme-templates/' . $seletedTemplateName);
					if (file_exists($filePath)) {
						return $filePath;
					}
					elseif ($this->funcs->_config('app.debug')) {
						echo '<pre style="background:white;z-index:9999;position:relative;color:red;">'; print_r('Template file not found: ' . $filePath); echo '</pre>';
					}
				}

				return $template;
			}, 9999999999);
		}
	}

	/*
	 *
	 */

	/**
	 * Bản trước lưu "{tên}|{đường dẫn tuyệt đối}" cho template có $path. Đọc giá trị đó như "{tên}.php", để trang đã chọn
	 * template từ trước vẫn hiển thị đúng và đường dẫn trên máy chủ không còn hiện ở REST API.
	 */
	private function supportOldTemplateValue() {
		if (!self::$names) {
			add_filter('get_post_metadata', [self::class, 'readOldTemplateValue'], 10, 3);
		}

		self::$names[$this->name] = true;
	}

	public static function readOldTemplateValue($value, $postId, $key) {
		if ($key !== '_wp_page_template' || $value !== null) {
			return $value;
		}

		$meta = wp_cache_get($postId, 'post_meta') ?: (update_meta_cache('post', [$postId])[$postId] ?? []);
		$name = strstr((string)($meta['_wp_page_template'][0] ?? ''), '|', true);

		return $name !== false && isset(self::$names[$name]) ? [$name . '.php'] : null;
	}

}
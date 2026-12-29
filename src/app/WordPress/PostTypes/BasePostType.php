<?php

namespace WPSPCORE\App\WordPress\PostTypes;

use WPSPCORE\App\Traits\ObjectToArrayTrait;
use WPSPCORE\BaseInstances;

/**
 * @property $labels
 * @see https://developer.wordpress.org/reference/functions/register_post_type/
 * @see https://developer.wordpress.org/reference/functions/get_post_type_labels/
 * @note WordPress sẽ loại bỏ các metabox nếu metabox đó không có tiêu đề.
 */
abstract class BasePostType extends BaseInstances {

	use ObjectToArrayTrait;

	public $post_type         				= null;
	public $args              				= [];

	/** Labels. */
	public $name                            = null;
	public $singular_name                   = null;
	public $add_new                         = null;
	public $add_new_item                    = null;
	public $edit_item                       = null;
	public $new_item                        = null;
	public $view_item                       = null;
	public $view_items                      = null;
	public $search_items                    = null;
	public $not_found                       = null;
	public $not_found_in_trash              = null;
	public $parent_item_colon               = null;
	public $all_items                       = null;
	public $archives                        = null;
	public $attributes                      = null;
	public $insert_into_item                = null;
	public $uploaded_to_this_item           = null;
	public $featured_image                  = null;
	public $set_featured_image              = null;
	public $remove_featured_image           = null;
	public $use_featured_image              = null;
	public $menu_name                       = null;
	public $filter_items_list               = null;
	public $filter_by_date                  = null;
	public $items_list_navigation           = null;
	public $items_list                      = null;
	public $item_published                  = null;
	public $item_published_privately        = null;
	public $item_reverted_to_draft          = null;
	public $item_trashed                    = null;
	public $item_scheduled                  = null;
	public $item_updated                    = null;
	public $item_link                       = null;
	public $item_link_description           = null;

	/** Arguments. */
	public $label                           = null;
//	public $labels                          = [];		// Phải comment dòng này, nếu không toàn bộ labels sẽ mất, labels sẽ được tạo ra từ class con.
	public $description                     = null;
	public $public                          = true;
	public $hierarchical                    = false;
	public $exclude_from_search             = false;
	public $publicly_queryable              = true;
	public $show_ui                         = true;
	public $show_in_menu                    = true;
	public $show_in_nav_menus               = true;
	public $show_in_admin_bar               = true;
	public $show_in_rest                    = true;
	public $rest_base                       = null;
	public $rest_namespace                  = null;
	public $rest_controller_class           = null;
	public $autosave_rest_controller_class  = null;
	public $revisions_rest_controller_class = null;
	public $late_route_registration         = true;
	public $menu_position                   = null;
	public $menu_icon                       = null;
	public $capability_type                 = 'post';
	public $capabilities                    = [];
	public $map_meta_cap                    = true;
	public $supports                        = ['title', 'editor', 'excerpt'];
	public $register_meta_box_cb            = null;
	public $taxonomies                      = [];
	public $has_archive                     = false;
	public $rewrite                         = true;		// ['slug' => $this->post_type ?? null, 'with_front' => true, 'feeds' => true, 'pages' => true, 'ep_mask' => 0]
	public $can_export                      = true;
	public $delete_with_user                = false;
	public $template                        = [];
	public $template_lock                   = false;

	public $query_var                       = true;     // true: ?<post_type>=slug, 'ten': ?ten=slug, false: tắt. Warning: This attribute can affect article viewing beyond the frontend.
	public $_builtin                        = false;	// FOR INTERNAL USE ONLY!
	public $_edit_link                      = null;     // FOR INTERNAL USE ONLY! Warning: This attribute may affect post editing.

	/** Kết quả của lần chép trước, xem prepareArguments(). */
	private $preparedArgs       = null;
	private $preparedLabels     = [];
	private $preparedProperties = [];

	public $callback_function 				= null;

	/*
	 *
	 */

	public function afterConstruct() {
		$this->overrideCallbackFunction($this->extraParams['callback_function'] ?? null);
		$this->overridePostType($this->extraParams['full_path'] ?? null);

		// Init args.
		$this->args = new PostTypeData($this);

		$this->prepareArguments();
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

	public function init($postType = null) {
		$postType = $this->post_type ?? $postType;
		if ($postType) {
			// Bỏ các label null để WordPress dùng label mặc định.
			$this->args->labels = array_filter(
				(array) $this->args->labels,
				fn($v) => $v !== null
			);

			register_post_type($postType, $this->args);
		}
	}

	/*
	 *
	 */

	private function overrideCallbackFunction($callback_function = null) {
		if ($callback_function && $this->callback_function === null) {
			$this->callback_function = $callback_function;
		}
	}

	private function overridePostType($postType = null) {
		if ($postType && !$this->post_type) {
			$this->post_type = $postType;
		}
	}

	/*
	 *
	 */

	/**
	 * Chép các thuộc tính của class vào $this->args. Chạy hai lần: trước và sau customProperties().
	 */
	private function prepareArguments() {
		// $this->args = ['public' => false]: chỉ gồm những gì cần đổi, chép vào $args ban đầu.
		if (is_array($this->args)) {
			$given      = $this->args;
			$this->args = $this->preparedArgs;
			foreach ($given as $key => $value) {
				$this->args->{$key} = $value;
			}
		}

		// $this->args->labels = ['name' => '...']: các label khác giữ như đã khai báo ở class.
		$this->args->labels = (array)$this->args->labels + $this->preparedLabels;

		$properties = array_diff_key($this->toArray(), ['args' => 1, 'preparedArgs' => 1, 'preparedLabels' => 1, 'preparedProperties' => 1]);

		foreach ($properties as $key => $value) {
			// Lần chạy sau customProperties() chỉ chép thuộc tính vừa đổi, để giữ những gì đã gán thẳng vào $this->args.
			if (array_key_exists($key, $this->preparedProperties) && $this->preparedProperties[$key] === $value) {
				continue;
			}

			if (property_exists($this->args, $key)) {
				$this->args->{$key} = $value;
			}
			if (array_key_exists($key, $this->args->labels)) {
				$this->args->labels[$key] = $value;
			}
		}

		$this->preparedArgs       = $this->args;
		$this->preparedLabels     = $this->args->labels;
		$this->preparedProperties = $properties;
	}

}
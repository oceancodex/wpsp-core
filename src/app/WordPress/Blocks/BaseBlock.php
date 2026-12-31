<?php

namespace WPSPCORE\App\WordPress\Blocks;

use Illuminate\Support\Facades\File;
use WPSPCORE\BaseInstances;

abstract class BaseBlock extends BaseInstances {

	public  $name      = null;
	public  $blockPath = null;
	public  $args      = [];

	private $path      = null;

	/*
	 *
	 */

	public function afterConstruct() {
		$this->overrideName($this->extraParams['full_path']);
		$this->path = $this->extraParams['path'];
	}

	/*
	 *
	 */

	private function overrideName($name = null) {
		if ($name && !$this->name) {
			$this->name = $name;
		}
	}

	/*
	 *
	 */

	public function init($name = null) {
		$requestPath = $this->request->getRequestUri();
		$name = $this->name ?? $name;

		if ($name) {
			$blockPath = $this->blockPath ?? $this->funcs->_getResourcesPath('/views/blocks/build/' . $name);

			if (File::exists($blockPath)) {
				if (method_exists($this, 'render')) {
					$this->args['render_callback'] = function($attributes, $content, $block) use ($requestPath) {
						return $this->autoResolveAndCall(
							$this->path,
							$this->name,
							$requestPath,
							$this,
							'render',
							[
								'attributes' => $attributes,
								'content' => $content,
								'block' => $block
							]
						);
					};
				}

				register_block_type($blockPath, $this->args);
			}
			elseif ($this->funcs->_isWPDebug() && is_admin() && current_user_can('manage_options')) {
				// Thư mục build không nằm trong git → nhắc dev build, thay vì block âm thầm biến mất.
				// Kèm tên plugin, vì nhiều plugin WPSP có thể cùng thiếu một block trùng tên.
				add_action('admin_notices', function() use ($name) {
					echo '<div class="notice notice-warning"><p><strong>' . esc_html($this->funcs->_getPluginData()['Name']) . ':</strong> ' . sprintf(
						esc_html($this->funcs->_trans('Block %1$s has not been built. Run %2$s in the plugin folder.', [], true)),
						'<code>' . esc_html($name) . '</code>',
						'<code>npm run blocks-build</code>'
					) . '</p></div>';
				});
			}
		}
	}

}
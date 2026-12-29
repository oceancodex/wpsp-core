<?php

namespace WPSPCORE\App\WordPress\DashboardWidgets;

use WPSPCORE\BaseInstances;

abstract class BaseDashboardWidget extends BaseInstances {

	public $widget_id     = null;
	public $widget_name   = null;
	public $callback_args = null;
	public $context       = 'normal';
	public $priority      = 'core';

	public $callback_function = null;

	/*
	 *
	 */

	public function afterConstruct() {
		$this->overrideCallbackFunction($this->extraParams['callback_function'] ?? null);
		$this->overrideWidgetId($this->extraParams['full_path'] ?? null);
	}

	/*
	 *
	 */

	private function overrideCallbackFunction($callback_function = null) {
		if ($callback_function && $this->callback_function === null) {
			$this->callback_function = $callback_function;
		}
	}

	private function overrideWidgetId($widget_id = null) {
		if ($widget_id && !$this->widget_id) {
			$this->widget_id = $widget_id;
		}
	}

	/*
	 *
	 */

	public function init($widget_id = null) {
		$widget_id   = $this->widget_id ?? $widget_id;
		$requestPath = $this->request->getRequestUri();

		add_action('wp_dashboard_setup', function() use ($widget_id, $requestPath) {
			wp_add_dashboard_widget(
				$widget_id,
				$this->widget_name ?? $widget_id,
				function($post, $callback_args) use ($widget_id, $requestPath) {
					return $this->autoResolveAndCall($widget_id, $this->extraParams['full_path'], $requestPath, $this, $this->callback_function, ['post' => $post, 'callback_args' => $callback_args]);
				},
				// Không có method control_callback() → null, để WordPress không hiện nút "Configure" dẫn tới form trống.
				method_exists($this, 'control_callback') ? function($post, $callback_args) use ($widget_id, $requestPath) {
					return $this->autoResolveAndCall($widget_id, $this->extraParams['full_path'], $requestPath, $this, 'control_callback', ['post' => $post, 'callback_args' => $callback_args]);
				} : null,
				$this->callback_args,
				$this->context,
				$this->priority
			);
		}, $this->extraParams['priority'] ?? 10, $this->extraParams['accepted_args'] ?? 1);
	}

}
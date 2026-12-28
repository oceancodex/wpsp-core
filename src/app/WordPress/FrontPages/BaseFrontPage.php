<?php

namespace WPSPCORE\App\WordPress\FrontPages;

use WPSPCORE\App\Traits\InstanceMiddlewareTrait;
use WPSPCORE\BaseInstances;

abstract class BaseFrontPage extends BaseInstances {

	use InstanceMiddlewareTrait;

	public $path                     = null;
	public $fullPath                 = null;

	public $callback_function        = null;

	/*
	 *
	 */

	public function afterConstruct() {
		$this->overrideCallbackFunction($this->extraParams['callback_function'] ?? null);
		$this->overrideFullPath($this->extraParams['full_path'] ?? null);
		$this->overridePath($this->extraParams['path'] ?? null);
	}

	/*
	 *
	 */

	private function overrideCallbackFunction($callback_function = null) {
		if ($callback_function && $this->callback_function === null) {
			$this->callback_function = $callback_function;
		}
	}

	private function overridePath($path = null) {
		if ($path && !$this->path) {
			$this->path = $path;
		}
		elseif ($this->path) {
			$this->fullPath = $this->path;
		}
	}

	private function overrideFullPath($fullPath = null) {
		if ($fullPath && !$this->fullPath) {
			$this->fullPath = $fullPath;
		}
	}

	/*
	 *
	 */

	public function init($path = null, $fullPath = null) {
		$path     = $this->path ?? $path;
		$fullPath = $this->fullPath ?? $fullPath;

		$path = (string)$path;
		$path = ($path !== '' && !str_starts_with($path, '/') && !str_starts_with($path, '\/')) ? '/' . $path : $path; // str_starts_with(haystack, needle)
		$fullPath = (string)$fullPath;
		$fullPath = ($fullPath !== '' && !str_starts_with($fullPath, '/') && !str_starts_with($fullPath, '\/')) ? '/' . $fullPath : $fullPath; // str_starts_with(haystack, needle)

		/**
		 * Chuẩn hóa regex path
		 * - luôn có ^ ở đầu
		 * - luôn có $ ở cuối
		 */
		$regexPrefix = '^';
		$regexSuffix = '$';
		$regexPath   = $this->funcs->_regexPath($fullPath);
		$regexPath   = !str_starts_with($regexPath, $regexPrefix) ? $regexPrefix . $regexPath : $regexPath;
		$regexPath   = !str_ends_with($regexPath, $regexSuffix) ? $regexPath . $regexSuffix : $regexPath;

		$fullPathEx = !str_starts_with($fullPath, $regexPrefix) ? $regexPrefix . $fullPath : $fullPath;
		$fullPathEx = !str_ends_with($fullPathEx, $regexSuffix) ? $fullPathEx . $regexSuffix : $fullPathEx;

		if ($path && $fullPath) {
			// WordPress nằm trong thư mục con: bỏ thư mục đó trước khi so với route, nếu không route luôn 404.
			$requestPath = $this->funcs->_stripHomePath($this->request->getRequestUri());

			// Access URL that match rewrite rule.
			if (!is_admin()) {
				/**
				 * URL này không phải bài viết / trang của WordPress nên WP::main() sẽ trả 404
				 * trước khi tới action 'wp'. Báo cho WordPress biết URL đã có route xử lý.
				 */
				add_filter('pre_handle_404', function($preempt, $wpQuery) use ($regexPath, $fullPathEx, $requestPath) {
					// URL trùng nội dung thật của WordPress → để WordPress xử lý như cũ.
					if (!$this->matchRequestPath($requestPath, $regexPath, $fullPathEx) || (!$wpQuery->is_404() && !empty($wpQuery->posts))) {
						return $preempt;
					}

					global $wp;
					unset($wp->query_vars['error']); // send_headers() gửi 404 dựa vào biến này.
					$wpQuery->is_404 = false;

					return true;
				}, 10, 2);

				// Cần phải hook vào 'wp' để có thể truy cập được global $post.
				add_action('wp', function() use ($path, $fullPath, $regexPath, $fullPathEx, $requestPath) {
					if (!$this->matchRequestPath($requestPath, $regexPath, $fullPathEx)) return;

					$callback = $this->prepareCallbackFunction($this->callback_function, $path, $fullPath);
					$this->sendReturnedResponse($this->resolveAndCall($callback));
				}, $this->extraParams['priority'] ?? 10, $this->extraParams['accepted_args'] ?? 1);
			}
		}
	}

	/**
	 * Route có khớp URL hiện tại không. Thử cả URI đầy đủ (route có khai báo query string)
	 * và riêng phần đường dẫn (bỏ query string như ?utm_source=..., bỏ dấu "/" cuối).
	 */
	private function matchRequestPath(string $requestPath, string $regexPath, string $fullPathEx): bool {
		$pathOnly = rtrim(explode('?', $requestPath, 2)[0], '/') ?: '/';

		foreach (array_unique([$requestPath, $pathOnly]) as $subject) {
			foreach ([$regexPath, $fullPathEx] as $regex) {
				if ($this->funcs->_pregMatch('/' . $regex . '/iu', $subject)) {
					return true;
				}
			}
		}

		return false;
	}

}
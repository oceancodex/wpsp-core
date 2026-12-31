<?php

namespace WPSPCORE\App\Routes;

use Illuminate\Foundation\Http\MaintenanceModeBypassCookie;

/**
 * "php artisan down --secret=xyz": mở https://domain.com/xyz để xem plugin trong lúc bảo trì.
 * Địa chỉ này không thuộc route nào nên WordPress sẽ trả 404, phải xử lý trước.
 */
class MaintenanceSecret {

	public function __construct(protected $funcs) {}

	public function init(): void {
		add_action('init', [$this, 'dispatch'], 0);
	}

	public function dispatch(): void {
		if (is_admin()) return;

		$this->funcs->_withContext(function() {
			$mode = $this->funcs->_getApplication()->maintenanceMode();

			if (!$mode->active()) return;

			$secret = $mode->data()['secret'] ?? null;

			if (!is_string($secret) || $secret === '' || !hash_equals($secret, $this->path())) return;

			$response = redirect()->to(home_url('/'))->withCookie(MaintenanceModeBypassCookie::create($secret));
			$response->headers->set('Cache-Control', 'no-store, private');
			$response->send(false);

			exit;
		});
	}

	/** Đường dẫn tính từ trang chủ, vì website có thể nằm trong thư mục con. */
	protected function path(): string {
		$path = fn(string $url) => trim(rawurldecode((string)parse_url($url, PHP_URL_PATH)), '/');
		$home = $path(home_url('/'));
		$path = $path('http://localhost/' . ltrim($_SERVER['REQUEST_URI'] ?? '', '/'));

		return $home !== '' && str_starts_with($path, $home . '/') ? substr($path, strlen($home) + 1) : $path;
	}

}

<?php

namespace WPSPCORE\App\Routes;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Route do package Laravel tự đăng ký (Livewire, MCP, Telescope...) nằm trong Router của Laravel,
 * WordPress không biết tới nên trả 404. Lớp này chuyển các request khớp config('app.package_routes')
 * sang HTTP Kernel của Laravel. Mẫu nào không có route thật (package chưa cài) thì WordPress xử lý như bình thường.
 *
 * Mỗi mục trong danh sách là:
 * - 'livewire*'                       ai cũng truy cập được, quyền do package tự kiểm tra.
 * - 'telescope*' => 'manage_options'  chỉ user WordPress có quyền này; sau đó package vẫn tự kiểm tra thêm quyền của nó.
 */
class PackageRoutes {

	public function __construct(protected $funcs) {}

	public function init(): void {
		$this->bridgeLivewire();

		// Sau khi mọi plugin đã đăng ký xong route và rewrite.
		add_action('init', [$this, 'dispatch'], 9999);
	}

	public function dispatch(): void {
		$patterns = $this->patterns();

		if (!$patterns || is_admin()) return;

		$this->funcs->_withContext(function() use ($patterns) {
			$app     = $this->funcs->_getApplication();
			$request = $app['request'];
			$matched = array_filter($patterns, fn($pattern) => $request->is($pattern), ARRAY_FILTER_USE_KEY);

			if (!$matched) return;

			// Không có route thật thì để WordPress xử lý tiếp như bình thường.
			try {
				$app['router']->getRoutes()->match($request);
			}
			catch (NotFoundHttpException|MethodNotAllowedHttpException) {
				return;
			}

			// Nhiều mẫu cùng khớp thì phải có đủ quyền của tất cả.
			foreach (array_filter($matched) as $capability) {
				if (!current_user_can($capability)) {
					$this->deny($request);
				}
			}

			$kernel   = $app->make(Kernel::class);
			$response = $kernel->handle($request);

			// terminate() của middleware cần đúng request và response này, xem WPSP::terminateRequest().
			$this->funcs->_getWPSP()->rememberKernelResponse($kernel, $request, $response);

			$response->send();

			exit; // Session được lưu và terminate() được gọi khi kết thúc request, xem WPSP::handleRequest().
		});
	}

	/** @return array<string, string|null> [mẫu URL => quyền WordPress cần có] */
	protected function patterns(): array {
		$patterns = [];

		foreach ((array)$this->funcs->_config('app.package_routes', []) as $key => $value) {
			if (is_string($key)) {
				if ($value !== false) $patterns[$key] = $value; // false: tắt mẫu này.
			}
			elseif (is_string($value) && $value !== '') {
				$patterns[$value] ??= null;
			}
		}

		return $patterns;
	}

	/** Chưa đăng nhập: chuyển tới trang đăng nhập của WordPress. Đã đăng nhập mà thiếu quyền: báo lỗi 403. */
	protected function deny($request): never {
		if (!is_user_logged_in() && $request->isMethod('GET') && !$request->expectsJson()) {
			auth_redirect();
		}

		wp_die(\__('Sorry, you are not allowed to access this page.'), 403);
		exit;
	}

	/**
	 * Livewire ghi route của trang vào component, rồi tìm lại route đó trong Router của Laravel ở lần cập nhật sau.
	 * Trang của WPSP không có trong Router đó → 404. Ghi "không có route" cho các trang này.
	 */
	protected function bridgeLivewire(): void {
		if (!function_exists('Livewire\on')) return;

		\Livewire\on('dehydrate', function($component, $context) {
			if (request()->route() instanceof Route) return; // Trang chạy bằng route của Laravel.

			$context->addMemo('path', '__wp');
			$context->addMemo('route', null);
		});
	}

}

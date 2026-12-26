<?php

namespace WPSPCORE\App\Routes;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Route do package Laravel tự đăng ký (Livewire, MCP, Telescope...) nằm trong Router của Laravel,
 * WordPress không biết tới nên trả 404. Lớp này chuyển các request khớp config('app.package_routes')
 * sang HTTP Kernel của Laravel. Mặc định danh sách rỗng: không mở thêm địa chỉ nào.
 */
class PackageRoutes {

	public function __construct(protected $funcs) {}

	public function init(): void {
		$this->bridgeLivewire();

		// Sau khi mọi plugin đã đăng ký xong route và rewrite.
		add_action('init', [$this, 'dispatch'], 9999);
	}

	public function dispatch(): void {
		$patterns = array_filter((array)$this->funcs->_config('app.package_routes', []));

		if (!$patterns || is_admin()) return;

		$this->funcs->_withContext(function() use ($patterns) {
			$app     = $this->funcs->_getApplication();
			$request = $app['request'];

			if (!$request->is(...$patterns)) return;

			// Không có route thật thì để WordPress xử lý tiếp như bình thường.
			try {
				$app['router']->getRoutes()->match($request);
			}
			catch (NotFoundHttpException|MethodNotAllowedHttpException) {
				return;
			}

			$app->make(Kernel::class)->handle($request)->send();

			exit; // Session được lưu và terminate() được gọi khi kết thúc request, xem WPSP::handleRequest().
		});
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

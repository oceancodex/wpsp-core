<?php

namespace WPSPCORE\App\View;

use Illuminate\Contracts\View\Engine;

/**
 * Engine cho view PHP thuần (.php). Thay engine "php" mặc định của Laravel để trong file view dùng được
 * $this->extends(), section(), yield(), push(), include()... giống view của bản LITE (xem PhpTemplate).
 */
class PhpEngine implements Engine {

	public function get($path, array $data = []) {
		return (new PhpTemplate($path, $data))->render();
	}

}

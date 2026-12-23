<?php

/**
 * Cho phép plugin viết trên WPSP LITE chạy trên WPSPCORE mà không sửa code:
 * chỉ cần đổi "oceancodex/wpsp-core-lite" thành "oceancodex/wpsp-core" trong composer.json.
 *
 * Autoloader này nằm CUỐI hàng đợi và chỉ trả lời cho "WPSPCORELITE\...", nên không ảnh hưởng plugin dùng thẳng WPSPCORE.
 */
if (!class_exists(\WPSPCORE\LiteBridge::class, false)) {
	require_once __DIR__ . '/LiteBridge.php';

	spl_autoload_register([\WPSPCORE\LiteBridge::class, 'load']);
}

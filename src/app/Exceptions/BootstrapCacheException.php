<?php

namespace WPSPCORE\App\Exceptions;

/**
 * Laravel không ghi được vào bootstrap/cache nên plugin không thể khởi động.
 * bootstrap/plugin.php bắt exception này để chỉ plugin ngừng chạy, website vẫn hoạt động.
 */
class BootstrapCacheException extends \RuntimeException {}

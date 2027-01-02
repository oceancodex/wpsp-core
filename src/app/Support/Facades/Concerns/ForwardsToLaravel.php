<?php

namespace WPSPCORE\App\Support\Facades\Concerns;

use Illuminate\Support\Facades\Facade;
use WPSPCORE\App\Support\Facades\Artisan;
use WPSPCORE\App\Support\Facades\Queue;

/**
 * Phần gọi hàm dùng chung cho mọi facade của WPSP:
 * - Hàm "_ten" khai báo trong facade của WPSP được ưu tiên.
 * - Hàm static của facade Laravel (fake, assert..., route, dispatchChain, shouldReceive...) chạy qua chính facade đó,
 *   trên app của plugin này.
 * - Còn lại gọi thẳng vào service trong container.
 */
trait ForwardsToLaravel {

	/** Hàm của lớp Facade gốc được phép gọi qua facade của WPSP. */
	private static array $baseFacadeMethods = ['spy', 'partialmock', 'shouldreceive', 'expects', 'swap', 'isfake', 'getfacaderoot'];

	/** App đã dùng để lấy service. */
	private $facadeApp = null;

	/*
	 *
	 */

	public function __call($method, $arguments) {
		return static::__callStatic($method, $arguments);
	}

	public static function __callStatic($method, $arguments) {
		// Class con của plugin khai báo wpspInstance(). Không có = gọi nhầm class của core, bỏ qua thì hàm này tự gọi lại mãi.
		if ($method === 'wpspInstance') {
			throw new \RuntimeException('Use the ' . substr(strrchr('\\' . self::class, '\\'), 1) . ' facade of your plugin (App\Widen\Support\Facades) instead of [' . static::class . '].');
		}

		$instance = static::wpspInstance();

		$underlineMethod = '_' . $method;
		if (method_exists($instance, $underlineMethod)) {
			return $instance->$underlineMethod(...$arguments);
		}

		if (self::isLaravelFacadeMethod($method)) {
			return $instance->callLaravelFacade($method, $arguments);
		}

		$instance->syncFacade();

		$call = fn() => $instance->getFacade()?->$method(...$arguments);

		return self::needsPluginContext($method) ? $instance->callInPluginContext($call) : $call();
	}

	/*
	 *
	 */

	/** Facade cùng tên của Laravel, vd: WPSPCORE\...\Queue => Illuminate\Support\Facades\Queue. */
	private static function laravelFacade(): ?string {
		static $class = null;
		$class ??= 'Illuminate\\Support\\Facades\\' . substr(strrchr('\\' . self::class, '\\'), 1);
		return class_exists($class) ? $class : null;
	}

	private static function isLaravelFacadeMethod($method): bool {
		$facade = self::laravelFacade();
		if (!$facade || !method_exists($facade, $method)) {
			return false;
		}

		$reflection = new \ReflectionMethod($facade, $method);
		if (!$reflection->isPublic() || !$reflection->isStatic()) {
			return false;
		}

		return $reflection->getDeclaringClass()->getName() !== Facade::class
			|| in_array(strtolower($method), self::$baseFacadeMethods, true);
	}

	/**
	 * Artisan và Queue đọc danh sách static của Laravel (lệnh, dữ liệu kèm job), danh sách này đổi theo plugin đang chạy
	 * (xem SharedState). Gọi ngoài route, vd trong hook của WordPress, thì phải chuyển về plugin này trước,
	 * nếu không sẽ nhận nhầm danh sách của plugin khác.
	 */
	private static function needsPluginContext($method): bool {
		// Artisan::queue() trả về PendingDispatch để gọi tiếp ->onQueue(), withContext() sẽ làm mất object này.
		return self::class === Queue::class || (self::class === Artisan::class && strtolower($method) !== 'queue');
	}

	private function callInPluginContext(callable $call) {
		$app = $this->funcs->_getApplication();

		return !$app || Facade::getFacadeApplication() === $app ? $call() : $this->funcs->_getWPSP()->withContext($call);
	}

	private function callLaravelFacade($method, array $arguments) {
		$app = $this->funcs->_getApplication();
		if (!$app) {
			return null;
		}

		$facade = self::laravelFacade();
		$call   = function() use ($facade, $method, $arguments) {
			// Lấy service trước để facade nhận ra bản fake() đang có, không bọc fake chồng lên nhau.
			$facade::getFacadeRoot();
			return $facade::$method(...$arguments);
		};

		try {
			return $this->callInPluginContext($call);
		}
		finally {
			$this->facadeApp = null; // Service có thể vừa bị thay bằng bản fake/mock.
			$this->syncFacade();
		}
	}

	/** Lấy lại service khi app thay đổi (mỗi test một app) hoặc service trong container vừa bị thay. */
	private function syncFacade(): void {
		$app = $this->funcs->_getApplication();
		if (!$app) {
			return;
		}

		if ($this->facadeApp !== $app || self::isSharedService($app)) {
			$this->facadeApp = $app;
			$this->setFacade();
		}
	}

	private static function isSharedService($app): bool {
		static $accessor = null;

		if ($accessor === null) {
			$facade   = self::laravelFacade();
			$accessor = $facade ? (fn() => $facade::getFacadeAccessor())->bindTo(null, $facade)() : false;
		}

		return is_string($accessor) && $app->isShared($app->getAlias($accessor));
	}

}

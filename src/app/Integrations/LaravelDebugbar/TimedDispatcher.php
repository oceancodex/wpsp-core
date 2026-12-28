<?php

namespace WPSPCORE\App\Integrations\LaravelDebugbar;

use Illuminate\Events\Dispatcher;

/**
 * Dispatcher của Laravel, có thêm giờ bắt đầu của event đang chạy.
 *
 * Debugbar nghe event bằng listen('*'), Laravel gọi listener này sau các listener riêng của event,
 * nên lúc đó không còn biết event bắt đầu khi nào. Chỉ dùng khi bật Debugbar, xem WPSP::bootstrap().
 */
class TimedDispatcher extends Dispatcher {

	/** Giờ bắt đầu của các event đang chạy, event lồng nhau thì event trong cùng nằm cuối. */
	protected array $startTimes = [];

	/** Tạo từ dispatcher có sẵn, giữ nguyên các listener đã đăng ký. */
	public static function from(Dispatcher $dispatcher): static {
		$timed = new static();

		foreach (get_object_vars($dispatcher) as $name => $value) {
			$timed->$name = $value;
		}

		return $timed;
	}

	/** Giờ bắt đầu của event đang chạy, null khi không có event nào. */
	public function currentStartTime(): ?float {
		return $this->startTimes ? end($this->startTimes) : null;
	}

	protected function invokeListeners($event, $payload, $halt = false) {
		$this->startTimes[] = microtime(true);

		try {
			return parent::invokeListeners($event, $payload, $halt);
		}
		finally {
			array_pop($this->startTimes);
		}
	}

}

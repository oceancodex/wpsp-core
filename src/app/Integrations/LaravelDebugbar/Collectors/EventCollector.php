<?php

namespace WPSPCORE\App\Integrations\LaravelDebugbar\Collectors;

use Fruitcake\LaravelDebugbar\DataCollector\EventCollector as BaseEventCollector;
use WPSPCORE\App\Integrations\LaravelDebugbar\TimedDispatcher;

/**
 * Package ghi giờ bắt đầu bằng giờ kết thúc nên tab Events luôn hiện 0μs. Ở đây dùng giờ bắt đầu thật của event.
 *
 * Con số là thời gian chạy các listener của event, gồm cả event lồng bên trong.
 */
class EventCollector extends BaseEventCollector {

	public ?TimedDispatcher $dispatcher = null;

	public function addMeasure(string $label, ?float $start = null, ?float $end = null, array $params = [], ?string $collector = null, ?string $group = null): void {
		parent::addMeasure($label, $this->dispatcher?->currentStartTime() ?? $start, $end, $params, $collector, $group);
	}

}

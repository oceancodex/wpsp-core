<?php

namespace WPSPCORE\App\Integrations\LaravelDebugbar;

use Fruitcake\LaravelDebugbar\CollectorProviders\EventsCollectorCollectorProvider;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use WPSPCORE\App\Integrations\LaravelDebugbar\Collectors\EventCollector;

/**
 * Giống provider của package, chỉ thay EventCollector bằng bản đo được thời gian.
 */
class EventsCollectorProvider extends EventsCollectorCollectorProvider {

	public function __invoke(Request $request, Dispatcher $events, array $options): void {
		$startTime = $request->server('REQUEST_TIME_FLOAT');

		$collector             = new EventCollector($startTime ? (float)$startTime : null);
		$collector->dispatcher = $events instanceof TimedDispatcher ? $events : null;
		$collector->setCollectValues((bool)($options['data'] ?? false));
		$collector->setCollectListeners((bool)($options['listeners'] ?? false));
		$collector->setExcludedEvents((array)($options['excluded'] ?? []));

		$this->addCollector($collector);

		$events->listen('*', function($event, $data = []) use ($collector): void {
			if ($this->debugbar->isEnabled()) {
				$collector->onWildcardEvent($event, $data);
			}
		});
	}

}

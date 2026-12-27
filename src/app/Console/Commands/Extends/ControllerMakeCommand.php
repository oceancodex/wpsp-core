<?php

namespace WPSPCORE\App\Console\Commands\Extends;

/**
 * Laravel ghi cứng "App\Http\Requests" khi tạo controller kèm FormRequest (make:controller --requests, make:model --all),
 * trong khi make:request tạo class trong namespace của plugin, vd: WPSP\App\Http\Requests.
 */
class ControllerMakeCommand extends \Illuminate\Routing\Console\ControllerMakeCommand {

	protected function buildFormRequestReplacements(array $replace, $modelClass) {
		return preg_replace_callback(
			'/(?<![\w\\\\])App\\\\(?=Http\\\\Requests\\\\)/',
			fn() => $this->rootNamespace(),
			parent::buildFormRequestReplacements($replace, $modelClass)
		);
	}

}
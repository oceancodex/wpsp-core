<?php

namespace WPSPCORE\App\Console\Commands\Extends;

class FactoryMakeCommand extends \Illuminate\Database\Console\Factories\FactoryMakeCommand {

	protected function buildClass($name) {
		$root = $this->laravel->make('funcs')->_getRootNamespace();

		return str_replace('namespace Database\Factories', "namespace {$root}\\Database\\Factories", parent::buildClass($name));
	}

}

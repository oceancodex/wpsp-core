<?php

namespace WPSPCORE\App\Console\Commands\Extends;

class TestMakeCommand extends \Illuminate\Foundation\Console\TestMakeCommand {

	protected function rootNamespace() {
		return $this->laravel->make('funcs')->_getRootNamespace() . '\Tests';
	}

	protected function buildClass($name) {
		return str_replace('use Tests\TestCase;', 'use ' . $this->rootNamespace() . '\TestCase;', parent::buildClass($name));
	}

}

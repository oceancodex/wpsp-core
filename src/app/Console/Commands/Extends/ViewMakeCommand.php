<?php

namespace WPSPCORE\App\Console\Commands\Extends;

/**
 * make:view --test: Laravel ghi cứng namespace "Tests", còn class TestCase của plugin là "{Namespace của plugin}\Tests\TestCase".
 */
class ViewMakeCommand extends \Illuminate\Foundation\Console\ViewMakeCommand {

	protected function testNamespace() {
		return $this->laravel->make('funcs')->_getRootNamespace() . '\\' . parent::testNamespace();
	}

	protected function handleTestCreation($path): bool {
		if (!parent::handleTestCreation($path)) {
			return false;
		}

		$file    = $this->getTestPath();
		$content = file_get_contents($file);
		$root    = $this->laravel->make('funcs')->_getRootNamespace();

		return file_put_contents($file, str_replace('use Tests\TestCase;', 'use ' . $root . '\Tests\TestCase;', $content)) !== false;
	}

}
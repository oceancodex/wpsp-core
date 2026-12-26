<?php

namespace WPSPCORE\App\Console\Commands\Extends;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class ModelMakeCommand extends \Illuminate\Foundation\Console\ModelMakeCommand {

	use CommandsTrait;

	public const STUBS_PATH = __DIR__ . '/../../Stubs/Extends/MakeModelCommand/';

//	protected $name        = 'db:wipe';
	protected $description = 'Create a new Eloquent model class. [WPSP]';

	/**
	 * Initializes the command after the input has been bound and before the input
	 * is validated.
	 *
	 * This is mainly useful when a lot of commands extends one main command
	 * where some things need to be initialized based on the input arguments and options.
	 */
	protected function initialize(InputInterface $input, OutputInterface $output): void {
		parent::initialize($input, $output);
		$this->funcs = $this->laravel->make('funcs');
	}

	protected function buildFactoryReplacements() {
		$root = $this->funcs->_getRootNamespace();

		return str_replace('<\Database\Factories\\', "<\\{$root}\\Database\\Factories\\", parent::buildFactoryReplacements());
	}

	/**
	 * Get the stub file for the generator.
	 *
	 * @return string
	 */
	protected function getStub() {
		$stub = match (true) {
			(bool)$this->option('pivot')       => 'model.pivot.stub',
			(bool)$this->option('morph-pivot') => 'model.morph-pivot.stub',
			default                            => 'model.stub',
		};

		// Giống Laravel: ưu tiên stub tác giả đã tuỳ biến trong thư mục stubs/ (php artisan stub:publish).
		return is_file($custom = $this->laravel->basePath('stubs/' . $stub)) ? $custom : static::STUBS_PATH . $stub;
	}

}

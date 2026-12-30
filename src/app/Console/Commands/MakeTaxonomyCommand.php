<?php

namespace WPSPCORE\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class MakeTaxonomyCommand extends Command {

	use CommandsTrait;

	protected $signature = 'make:taxonomy
        {name? : The name of the taxonomy.}';

	protected $description = 'Create a new taxonomy. | Eg: php artisan make:taxonomy custom_taxonomy';

	protected $help = 'This command allows you to create a taxonomy...';

	public function handle() {
		/**
		 * ---
		 * Funcs.
		 * ---
		 */
		$this->funcs = $this->getLaravel()->make('funcs');
		$mainPath    = $this->funcs->mainPath;

		/**
		 * ---
		 * Khai báo, hỏi và kiểm tra.
		 * ---
		 */
		$name = $this->argument('name');

		// Nếu không khai báo, hãy hỏi.
		if (!$name) {
			$name = $this->ask('Please enter the name of the taxonomy (Eg: custom_taxonomy)');

			// Nếu không có câu trả lời, hãy thoát.
			if (empty($name)) {
				$this->error('Missing name for the taxonomy. Please try again.');
				return 1;
			}
		}

		// Kiểm tra chuỗi hợp lệ.
		$this->validateClassName($name);
		$this->validateLength($name, 32);
		$this->ensureNotUsedByWordPress($name);

		// Kiểm tra tồn tại.
		$classPath = $mainPath . '/app/WordPress/Taxonomies/' . $name . '.php';

		if (File::exists($classPath)) {
			$this->error('Taxonomy: "' . $name . '" already exists! Please try again.');
			return 1;
		}

		/**
		 * ---
		 * Class.
		 * ---
		 */
		$stub = File::get(__DIR__ . '/../Stubs/Taxonomies/taxonomy.stub');
		$stub = str_replace(
			['{{ class_name }}', '{{ name }}'],
			[$name, $name],
			$stub
		);
		$stub = $this->replaceNamespaces($stub);

		File::ensureDirectoryExists(dirname($classPath));
		File::put($classPath, $stub);

		/**
		 * ---
		 * Function.
		 * ---
		 */
		$func = File::get(__DIR__ . '/../Funcs/Taxonomies/taxonomy.func');
		$func = str_replace(
			['{{ class_name }}', '{{ name }}'],
			[$name, $name],
			$func
		);

		/**
		 * ---
		 * Use.
		 * ---
		 */
		$use = File::get(__DIR__ . '/../Uses/Taxonomies/taxonomy.use');
		$use = str_replace(
			['{{ class_name }}', '{{ name }}'],
			[$name, $name],
			$use
		);
		$use = $this->replaceNamespaces($use);

		/**
		 * ---
		 * Thêm class vào route.
		 * ---
		 */
		$this->addClassToRoute('Taxonomies', 'taxonomies', $func, $use);

		// Done.
		$this->info('Created new taxonomy: "' . $name . '"');

		return 0;
	}

}

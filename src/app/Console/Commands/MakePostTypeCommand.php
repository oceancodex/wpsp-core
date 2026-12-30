<?php

namespace WPSPCORE\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class MakePostTypeCommand extends Command {

	use CommandsTrait;

	protected $signature = 'make:post-type
        {name? : The name of the post type.}';

	protected $description = 'Create a new post type. | Eg: php artisan make:post-type custom_post_type';

	protected $help = 'This command allows you to create a post type...';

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
			$name = $this->ask('Please enter the name of the post type (Eg: event)');

			// Nếu không có câu trả lời, hãy thoát.
			if (empty($name)) {
				$this->error('Missing name for the post type. Please try again.');
				return 1;
			}
		}

		// Kiểm tra chuỗi hợp lệ.
		$this->validateSlug($name);
		$this->validateLength($name, 20);
		$this->ensureNotUsedByWordPress($name);

		// Chuẩn bị thêm các biến để sử dụng.
		$className = preg_replace('/[^A-Za-z0-9_]/', '_', $name);

		// Kiểm tra tồn tại.
		$classPath = $mainPath . '/app/WordPress/PostTypes/' . $className . '.php';

		if (File::exists($classPath)) {
			$this->error('Post type: "' . $name . '" already exists! Please try again.');
			return 1;
		}

		/**
		 * ---
		 * Class.
		 * ---
		 */
		$stub = File::get(__DIR__ . '/../Stubs/PostTypes/post-type.stub');
		$stub = str_replace(
			['{{ class_name }}', '{{ name }}'],
			[$className, $name],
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
		$func = File::get(__DIR__ . '/../Funcs/PostTypes/post-type.func');
		$func = str_replace(
			['{{ class_name }}', '{{ name }}'],
			[$className, $name],
			$func
		);

		/**
		 * ---
		 * Use.
		 * ---
		 */
		$use = File::get(__DIR__ . '/../Uses/PostTypes/post-type.use');
		$use = str_replace(
			['{{ class_name }}', '{{ name }}'],
			[$className, $name],
			$use
		);
		$use = $this->replaceNamespaces($use);

		/**
		 * ---
		 * Thêm class vào route.
		 * ---
		 */
		$this->addClassToRoute('PostTypes', 'post_types', $func, $use);

		// Done.
		$this->info('Created new post type: "' . $name . '"');

		return 0;
	}

}

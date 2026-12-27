<?php

namespace WPSPCORE\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class MakeThemeTemplateCommand extends Command {

	use CommandsTrait;

	protected $signature = 'make:theme-template
        {name? : The name of theme template.}
        {--post-type= : The post type for theme template.}';

	protected $description = 'Create a new theme template. | Eg: php artisan make:theme-template custom_theme_template --post-type=page';

	protected $help = 'This command allows you to create a theme template.';

	public function handle() {
		/**
		 * ---
		 * Funcs.
		 * ---
		 */
		$this->funcs = $this->getLaravel()->make("funcs");
		$mainPath    = $this->funcs->mainPath;

		/**
		 * ---
		 * Khai báo, hỏi và kiểm tra.
		 * ---
		 */
		$name = $this->argument('name');

		// Nếu không khai báo, hãy hỏi.
		if (!$name) {
			$name = $this->ask('Please enter the name of theme template (Eg: custom_theme_template)');

			// Nếu không có câu trả lời, hãy thoát.
			if (empty($name)) {
				$this->error('Missing name for theme template. Please try again.');
				return 1;
			}

			$postType = $this->ask('Please enter the post type for theme template', 'page');
		}

		// Kiểm tra chuỗi hợp lệ.
		$this->validateSlug($name);

		// Chuẩn bị thêm các biến để sử dụng.
		$className = preg_replace('/[^A-Za-z0-9_]/', '_', $name);
		$postType  = $this->validateOption($postType ?? $this->option('post-type') ?: 'page', 'post type');

		// Kiểm tra tồn tại.
		$classPath = $mainPath . '/app/WordPress/ThemeTemplates/' . $className . '.php';
		$viewPath  = $mainPath . '/resources/views/theme-templates/' . $name . '.php';

		if (File::exists($classPath)) {
			$this->error('Template: "' . $name . '" already exists! Please try again.');
			return 1;
		}

		/**
		 * ---
		 * Class.
		 * ---
		 */
		$stub = File::get(__DIR__ . '/../Stubs/ThemeTemplates/theme-template.stub');
		$stub = str_replace(
			['{{ class_name }}', '{{ name }}', '{{ post_type }}'],
			[$className, $name, $postType],
			$stub
		);
		$stub = $this->replaceNamespaces($stub);

		File::ensureDirectoryExists(dirname($classPath));
		File::put($classPath, $stub);

		/**
		 * ---
		 * Views.
		 * ---
		 */
		$view = File::get(__DIR__ . '/../Views/ThemeTemplates/theme-template.view');
		$view = str_replace(
			['{{ class_name }}', '{{ name }}', '{{ post_type }}'],
			[$className, $name, $postType],
			$view
		);

		File::ensureDirectoryExists(dirname($viewPath));
		File::put($viewPath, $view);

		/**
		 * ---
		 * Function.
		 * ---
		 */
		$func = File::get(__DIR__ . '/../Funcs/ThemeTemplates/theme-template.func');
		$func = str_replace(
			['{{ class_name }}', '{{ name }}', '{{ post_type }}'],
			[$className, $name, $postType],
			$func
		);

		/**
		 * ---
		 * Use.
		 * ---
		 */
		$use = File::get(__DIR__ . '/../Uses/ThemeTemplates/theme-template.use');
		$use = str_replace(
			['{{ class_name }}', '{{ name }}', '{{ post_type }}'],
			[$className, $name, $postType],
			$use
		);
		$use = $this->replaceNamespaces($use);

		/**
		 * ---
		 * Thêm class vào route.
		 * ---
		 */
		$this->addClassToRoute('ThemeTemplates', 'theme_templates', $func, $use);

		// Done.
		$this->info('Created new theme template: "' . $name . '"');

		return 0;
	}

}

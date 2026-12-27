<?php

namespace WPSPCORE\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class MakeRewriteFrontPageCommand extends Command {

	use CommandsTrait;

	protected $signature = 'make:rewrite-front-page
        {path? : The path of the rewrite front page.}
        {--method= : The method for rewrite front page.}
        {--post-type= : The post type for rewrite front page.}
        {--page-slug= : The page slug of post type for rewrite front page.}
        {--template : Generate view using template.}';

	protected $description = 'Create a new rewrite front page. | Eg: php artisan make:rewrite-front-page custom-rewrite-front-page --method=GET --post-type=page --page-slug=parent/rewrite-front-pages --template';

	protected $help = 'This command allows you to create a rewrite front page.';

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
		$path = $this->argument('path');

		// Nếu không khai báo, hãy hỏi.
		if (!$path) {
			$path = $this->ask('Please enter the path of the rewrite front page (Eg: custom-rewrite-front-page)');

			// Nếu không có câu trả lời, hãy thoát.
			if (empty($path)) {
				$this->error('Missing path for the rewrite front page. Please try again.');
				return 1;
			}

			// Nếu có câu trả lời, hãy tiếp tục hỏi.
			$method              = $this->ask('Please enter the method for rewrite front page (Eg: GET, POST or get, post,...)', 'GET');
			$rewritePagePostType = $this->ask('Please enter the post type for rewrite front page (Eg: page,...)', 'page');
			$rewritePageSlug     = $this->ask('Please enter the page name for rewrite front page (Eg: page-for-rewrite-rules,...)', 'rewrite-front-pages');
			$useTemplate         = $this->confirm('Use template for this rewrite front page?', false);
		}

		// Kiểm tra chuỗi hợp lệ.
		$this->validateSlug($path, 'path');

		// Chuẩn bị thêm các biến để sử dụng.
		$className           = preg_replace('/[^A-Za-z0-9_]/', '_', $path);
		$method              = $this->validateMethod($method ?? $this->option('method'));
		$rewritePagePostType = $this->validateOption($rewritePagePostType ?? $this->option('post-type') ?: 'page', 'post type');
		$rewritePageSlug     = $this->validateOption($rewritePageSlug ?? $this->option('page-slug') ?: 'rewrite-front-pages', 'page slug');
		$useTemplate         = $useTemplate ?? $this->option('template') ?: false;

		// Kiểm tra tồn tại.
		$classPath = $mainPath . '/app/WordPress/RewriteFrontPages/' . $className . '.php';
		$viewPath  = $mainPath . '/resources/views/rewrite-front-pages/' . $path . '.blade.php';

		if (File::exists($classPath) || File::exists($viewPath)) {
			$this->error('Rewrite front page: "' . $path . '" already exists! Please try again.');
			return 1;
		}

		/**
		 * ---
		 * Class.
		 * ---
		 */
		$content = File::get(__DIR__ . '/../Stubs/RewriteFrontPages/rewrite-front-page' . ($useTemplate ? '-template' : '') . '.stub');
		$content = str_replace(
			['{{ class_name }}', '{{ path }}', '{{ method }}', '{{ post_type }}', '{{ page_slug }}', '{{ use_template }}'],
			[$className, $path, $method, $rewritePagePostType, $rewritePageSlug, $useTemplate ? 'true' : 'false'],
			$content
		);

		$content = $this->replaceNamespaces($content);

		File::ensureDirectoryExists(dirname($classPath));
		File::put($classPath, $content);

		/**
		 * ---
		 * Views.
		 * ---
		 */
		$viewStubPath = $useTemplate
			? __DIR__ . '/../Views/RewriteFrontPages/rewrite-front-page.view'
			: __DIR__ . '/../Views/RewriteFrontPages/rewrite-front-page-no-template.view';

		$view = File::get($viewStubPath);
		$view = str_replace(
			['{{ class_name }}', '{{ path }}', '{{ method }}', '{{ post_type }}', '{{ page_slug }}', '{{ use_template }}'],
			[$className, $path, $method, $rewritePagePostType, $rewritePageSlug, $useTemplate ? 'true' : 'false'],
			$view
		);

		File::ensureDirectoryExists(dirname($viewPath));
		File::put($viewPath, $view);

		/**
		 * ---
		 * Function.
		 * ---
		 */
		$func = File::get(__DIR__ . '/../Funcs/RewriteFrontPages/rewrite-front-page.func');
		$func = str_replace(
			['{{ class_name }}', '{{ path }}', '{{ method }}', '{{ post_type }}', '{{ page_slug }}', '{{ use_template }}'],
			[$className, $path, $method, $rewritePagePostType, $rewritePageSlug, $useTemplate ? 'true' : 'false'],
			$func
		);

		/**
		 * ---
		 * Use.
		 * ---
		 */
		$use = File::get(__DIR__ . '/../Uses/RewriteFrontPages/rewrite-front-page.use');
		$use = str_replace(
			['{{ class_name }}', '{{ path }}', '{{ method }}', '{{ post_type }}', '{{ page_slug }}', '{{ use_template }}'],
			[$className, $path, $method, $rewritePagePostType, $rewritePageSlug, $useTemplate ? 'true' : 'false'],
			$use
		);
		$use = $this->replaceNamespaces($use);

		/**
		 * ---
		 * Thêm class vào route.
		 * ---
		 */
		$this->addClassToRoute('RewriteFrontPages', 'rewrite_front_pages', $func, $use);

		// Done.
		$this->info('Created new rewrite front page: "' . $path . '"');

		if (function_exists('get_page_by_path') && !get_page_by_path($rewritePageSlug, OBJECT, $rewritePagePostType)) {
			$this->warn('Remember to create a "' . $rewritePagePostType . '" with the slug: "' . $rewritePageSlug . '"');
		}

		return 0;
	}

}

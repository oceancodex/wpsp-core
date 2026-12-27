<?php

namespace WPSPCORE\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class MakeAjaxCommand extends Command {

	use CommandsTrait;

	protected $signature = 'make:ajax
        {action? : The action name of the Ajax}
        {--method= : The HTTP method of the Ajax (GET, POST, PUT, DELETE)}
        {--nopriv : Allow access for non-logged users}';

	protected $description = 'Create a new Ajax action. | Eg: php artisan make:ajax my_action --method=GET --nopriv';

	public function handle() {
		/**
		 * ---
		 * Funcs.
		 * ---
		 */
		$this->funcs = $this->getLaravel()->make('funcs');

		$action = $this->argument('action');

		// Nếu không khai báo, hãy hỏi.
		if (!$action) {
			$action = $this->ask('Please enter the action name of the ajax (Eg: my_action)');

			// Nếu không có câu trả lời, hãy thoát.
			if (empty($action)) {
				$this->error('Missing action name for the ajax. Please try again.');
				return 1;
			}

			// Nếu có câu trả lời, hãy tiếp tục hỏi.
			$method = $this->ask('Please enter the HTTP method of the ajax (Eg: GET, POST or get, post...)', 'GET');
			$nopriv = $this->confirm('Do you want to allow access for non-logged users (nopriv)?', false);
		}

		// Kiểm tra chuỗi hợp lệ.
		$this->validateSlug($action, 'action', false); // Không tạo class nên "9ajax", "list" vẫn hợp lệ.

		// Chuẩn bị thêm các biến để sử dụng.
		$className = preg_replace('/[^A-Za-z0-9_]/', '_', $action);
		$method    = $this->validateMethod($method ?? $this->option('method'));
		$nopriv    = $nopriv ?? $this->option('nopriv') ?: false;

		/**
		 * ---
		 * Function.
		 * ---
		 */
		$func = $nopriv ? File::get(__DIR__ . '/../Funcs/Ajaxs/ajax-nopriv.func') : File::get(__DIR__ . '/../Funcs/Ajaxs/ajax.func');
		$func = str_replace(
			['{{ method }}', '{{ action }}', '{{ class_name }}', '{{ nopriv }}'],
			[$method, $action, $className, $nopriv],
			$func
		);

		/**
		 * ---
		 * Use.
		 * ---
		 */
		$use = File::get(__DIR__ . '/../Uses/Ajaxs/ajax.use');
		$use = str_replace(
			['{{ method }}', '{{ action }}', '{{ class_name }}', '{{ nopriv }}'],
			[$method, $action, $className, $nopriv],
			$use
		);
		$use = $this->replaceNamespaces($use);

		/**
		 * ---
		 * Thêm class vào route.
		 * ---
		 */
		if (!$this->addClassToRoute('Ajaxs', 'ajaxs', $func, $use)) {
			$this->error('Ajax action: "' . $action . '" already exists! Please try again.');
			return 1;
		}

		// Done.
		$this->info("Created new Ajax action: {$action}");

		return 0;
	}

}

<?php

namespace WPSPCORE\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class MakeActionCommand extends Command {

	use CommandsTrait;

	protected $signature = 'make:action
        {action? : The action hook}';

	protected $description = 'Create a new action hook. | Eg: php artisan make:action wp_head';

	public function handle() {
		/**
		 * ---
		 * Funcs.
		 * ---
		 */
		$this->funcs = $this->getLaravel()->make('funcs');

		/**
		 * ---
		 * Khai báo, hỏi và kiểm tra.
		 * ---
		 */
		$action = $this->argument('action');

		// Nếu không khai báo, hãy hỏi.
		if (!$action) {
			$action = $this->ask('Please enter the action hook (Eg: wp_head)');

			// Nếu không có câu trả lời, hãy thoát.
			if (empty($action)) {
				$this->error('Missing action hook. Please try again.');
				return 1;
			}
		}

		// Kiểm tra chuỗi hợp lệ.
		$this->validatePath($action, 'action');

		/**
		 * ---
		 * Function.
		 * ---
		 */
		$func = File::get(__DIR__ . '/../Funcs/Actions/action.func');
		$func = str_replace(
			['{{ action }}'],
			[$action],
			$func
		);

		/**
		 * ---
		 * Use.
		 * ---
		 */
		$use = File::get(__DIR__ . '/../Uses/Actions/action.use');
		$use = $this->replaceNamespaces($use);

		/**
		 * ---
		 * Thêm class vào route.
		 * ---
		 */
		if (!$this->addClassToRoute('Actions', 'actions', $func, $use)) {
			$this->error('Action hook: "' . $action . '" already exists! Please try again.');
			return 1;
		}

		// Done.
		$this->info("Created new action hook: {$action}");

		return 0;
	}

}

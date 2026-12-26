<?php

namespace WPSPCORE\App\Console\Commands;

use Illuminate\Console\Command;
use WPSPCORE\App\View\PackageTranslations;

class PackageTranslationsCommand extends Command {

	/**
	 * Tên & tham số lệnh Artisan.
	 *
	 * @var string
	 */
	protected $signature = 'package:translations';

	/**
	 * Mô tả của command.
	 *
	 * @var string
	 */
	protected $description = 'Rebuild the list of package namespaces whose __() calls use Laravel translations';

	/**
	 * Thực thi command.
	 */
	public function handle(): int {
		$namespaces = PackageTranslations::build($this->laravel);

		$this->components->info(count($namespaces) . ' package namespaces found.');

		if ($this->output->isVerbose()) {
			$this->components->bulletList($namespaces);
		}

		if (!config('app.package_translations')) {
			$this->components->warn('config("app.package_translations") is off, so this list is not used yet.');
		}

		return self::SUCCESS;
	}

}

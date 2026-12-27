<?php

namespace WPSPCORE\App\Console\Commands\Extends;

use Illuminate\Foundation\Console\KeyGenerateCommand as Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use WPSPCORE\App\Console\Traits\CommandsTrait;

class KeyGenerateCommand extends Command {

	use CommandsTrait;

	/**
	 * The name and signature of the console command.
	 *
	 * @var string
	 */
//	protected $signature = 'key:generate
//                    {--show : Display the key instead of modifying files}
//                    {--force : Force the operation to run when in production}';

	/**
	 * The console command description.
	 *
	 * @var string
	 */
	protected $description = 'Set the application key. [WPSP]';

	protected function configure(): void {
		parent::configure();

		$this->addOption('site', null, InputOption::VALUE_NONE, 'Replace the key of this website (stored in the database) instead of the key in .env');
	}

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

	/**
	 * Giống handle() của Laravel nhưng trả exit code FAILURE khi không ghi được key,
	 * để installer (bin/install) phát hiện và dừng lại.
	 */
	public function handle() {
		if ($this->isProhibited()) {
			return self::FAILURE;
		}

		$key = $this->generateRandomKey();

		if ($this->option('show')) {
			$this->line('<comment>' . $key . '</comment>');

			return self::SUCCESS;
		}

		if ($this->option('site')) {
			return $this->setSiteKey($key);
		}

		if (!$this->setKeyInEnvironmentFile($key)) {
			return self::FAILURE;
		}

		// Website có khoá riêng thì khoá trong .env không ảnh hưởng tới website này (xem Funcs::_siteAppKey()).
		$usesSiteKey = $this->siteKeyInUse();
		if (!$usesSiteKey) {
			$this->laravel['config']['app.key'] = $key;
		}

		$this->components->info('Application key set successfully.');

		if ($usesSiteKey) {
			$this->components->info('This website uses its own key, which was not changed. To replace it, run: php artisan key:generate --site');
		}

		return self::SUCCESS;
	}

	protected function siteKeyInUse(): bool {
		return function_exists('get_site_option')
			&& ($siteKey = get_site_option($this->funcs->_siteAppKeyOption()))
			&& $siteKey === $this->laravel['config']['app.key'];
	}

	/** Thay khoá riêng của website. Session, cookie và dữ liệu đã mã hoá bằng khoá cũ sẽ không đọc được nữa. */
	protected function setSiteKey(string $key): int {
		if (!$this->siteKeyInUse()) {
			$this->components->error('This website does not use a key stored in the database.');

			return self::FAILURE;
		}

		if (!$this->confirmToProceed('Data encrypted with the current key can no longer be read.', fn() => true)) {
			return self::FAILURE;
		}

		update_site_option($this->funcs->_siteAppKeyOption(), $key);
		$this->laravel['config']['app.key'] = $key;

		$this->components->info('The key of this website was replaced successfully.');

		return self::SUCCESS;
	}

	/**
	 * Write a new environment file with the given key.
	 *
	 * @param string $key
	 *
	 * @return bool
	 */
	protected function writeNewEnvironmentFileWith($key) {
		$envKey = $this->envKeyName();
		$input  = file_get_contents($this->laravel->environmentFilePath());

		// Dùng callback để giá trị key không bị hiểu là back-reference ($1, \1...) của preg_replace.
		$replaced = preg_replace_callback(
			$this->keyReplacementPattern(),
			fn() => $envKey . '=' . $key,
			$input,
			1
		);

		if ($replaced === $input || $replaced === null) {
			$this->error('Unable to set application key. No ' . $envKey . ' variable was found in the .env file.');

			return false;
		}

		file_put_contents($this->laravel->environmentFilePath(), $replaced);

		return true;
	}

	/**
	 * Get a regex pattern that will match env APP_KEY with any random key.
	 *
	 * Khớp cả dòng "{PREFIX_ENV}APP_KEY=..." (prefix env của plugin, ví dụ: MNP_APP_KEY),
	 * không phụ thuộc root namespace và giá trị key hiện tại (có thể rỗng / có nháy).
	 *
	 * @return string
	 */
	protected function keyReplacementPattern() {
		return '/^' . preg_quote($this->envKeyName(), '/') . '=.*$/m';
	}

	/**
	 * Tên biến APP_KEY trong .env theo prefix env của plugin (ví dụ: WPSP_APP_KEY, MNP_APP_KEY).
	 */
	protected function envKeyName(): string {
		return $this->funcs->_getPrefixEnv() . 'APP_KEY';
	}

}

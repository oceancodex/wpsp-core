<?php

namespace WPSPCORE\App\Updater;

use WPSPCORE\BaseInstances;

abstract class BaseUpdater extends BaseInstances {

	public $sslVerify            = true;	// Whether to verify SSL certificates.
	public $checkForUpdatesLabel = null;	// The label "Check fo updates" in Plugin list page.
	public $packageUrl           = null;	// The URL of the metadata file, a GitHub repository, or another supported update source.
	public $checkPeriod          = 6;		// How often to check for updates (in hours).
	public $optionName           = '';		// Where to store bookkeeping info about update checks.
	public $muPluginFile		 = '';		// The plugin filename relative to the mu-plugins directory.

	/*
	 *
	 */

	public function init() {
		$packageUrl = $this->packageUrl ?: $this->funcs->_config('updater.package_url');

		// Chưa khai báo nơi phát hành bản cập nhật thì không kiểm tra. public/plugin.json trên website của người dùng
		// luôn cùng phiên bản với plugin đang cài, hỏi nó chỉ tốn thêm một request.
		if (!$packageUrl) {
			$this->unscheduleUpdateCheck();
			return $this;
		}

		// Disable SSL verification.
		if (!$this->sslVerify) {
			add_filter('puc_request_info_options-' . $this->funcs->_getTextDomain(), function($options) {
				$options['sslverify'] = false;
				return $options;
			});
		}

		// Change "Check for updates" link text.
		if ($this->checkForUpdatesLabel) {
			add_filter('puc_manual_check_link-' . $this->funcs->_getTextDomain(), function($text) {
				return $this->checkForUpdatesLabel;
			});
		}

		try {
			$updateChecker = PucFactory::buildUpdateChecker(
				$packageUrl,
				$this->funcs->_getMainFilePath(),
				$this->funcs->_getTextDomain(),
				$this->checkPeriod,
				$this->optionName,
				$this->muPluginFile,
			);

//			return $updateChecker->requestInfo();
		}
		catch (\Throwable $e) {
//			return null;
		}

		return $this;
	}

	/**
	 * Gỡ lịch kiểm tra cập nhật do phiên bản trước của plugin để lại trong WP-Cron.
	 */
	private function unscheduleUpdateCheck(): void {
		$hook = 'puc_cron_check_updates-' . $this->funcs->_getTextDomain();

		if (wp_next_scheduled($hook)) {
			wp_clear_scheduled_hook($hook);
		}
	}

}
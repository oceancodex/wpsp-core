<?php

namespace WPSPCORE\App\View;

use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\HtmlString;

/**
 * $this trong file view PHP thuần. Cùng API với WPSPCORELITE\App\View\View của bản LITE.
 *
 * Section và stack nằm trong View Factory của Laravel, nên view PHP và view Blade kế thừa, include lẫn nhau được.
 *
 *   <?php $this->extends('admin-pages.layout'); ?>
 *   <?php $this->section('content'); ?> <p><?php echo esc_html($name); ?></p> <?php $this->endSection(); ?>
 *
 * PHP thuần không tự escape: hãy dùng esc_html(), esc_attr(), esc_url() khi in biến.
 */
class PhpTemplate {

	/** @var \Illuminate\View\Factory */
	protected $factory;

	/** @var array|null Layout mà view này kế thừa: [tên, data]. */
	protected $layout = null;

	/** Số section / push đang mở. */
	protected int $open = 0;

	public function __construct(protected string $file, protected array $data) {
		$this->factory = $data['__env'];
	}

	public function render(): string {
		$content = $this->evaluate();

		if (!$this->layout) {
			return ltrim($content);
		}

		// Nội dung nằm ngoài section được xem là section "content" nếu view không khai báo section này.
		if (!$this->factory->hasSection('content') && trim($content) !== '') {
			$this->factory->startSection('content', new HtmlString($content));
		}

		return $this->include($this->layout[0], $this->layout[1]);
	}

	/*
	 * API dùng trong file view.
	 */

	/** Kế thừa layout. Nội dung của các section sẽ được layout in ra bằng yield(). */
	public function extends($view, array $data = []): void {
		$this->layout = [$view, $data];
	}

	/** Mở section. Khi truyền $content (văn bản, sẽ được escape) thì không cần endSection(). */
	public function section($name, $content = null): void {
		$this->factory->startSection($name, $content);
		if ($content === null) {
			$this->open++;
		}
	}

	public function endSection(): void {
		$this->factory->stopSection();
		$this->open--;
	}

	/** Lấy HTML của section. $default là văn bản, sẽ được escape. */
	public function yield($name, $default = ''): string {
		return $this->factory->yieldContent($name, $default);
	}

	public function hasSection($name): bool {
		return $this->factory->hasSection($name);
	}

	public function push($name): void {
		$this->factory->startPush($name);
		$this->open++;
	}

	public function endPush(): void {
		$this->factory->stopPush();
		$this->open--;
	}

	public function stack($name): string {
		return $this->factory->yieldPushContent($name);
	}

	/**
	 * Render view con và trả về HTML. View con nhận toàn bộ biến của view hiện tại.
	 *
	 * @param string|ViewContract $view Tên view, đối tượng View, hoặc đường dẫn tuyệt đối tới file view.
	 */
	public function include($view, array $data = []): string {
		if ($view instanceof ViewContract) {
			return $view->with(array_merge($this->data, $view->getData(), $data))->render();
		}

		$data = array_merge($this->data, $data);

		return is_string($view) && str_ends_with($view, '.php') && is_file($view)
			? $this->factory->file($view, $data)->render()
			: $this->factory->make($view, $data)->render();
	}

	/*
	 *
	 */

	protected function evaluate(): string {
		$level = ob_get_level();
		ob_start();

		try {
			(function() {
				// EXTR_SKIP: biến của view không được ghi đè $this.
				extract($this->data, EXTR_SKIP);
				include $this->file;
			})();

			if ($this->open !== 0) {
				throw new \LogicException('View [' . $this->file . ']: có section/push chưa được đóng.');
			}
		}
		catch (\Throwable $e) {
			while (ob_get_level() > $level) {
				ob_end_clean();
			}
			throw $e;
		}

		return ob_get_clean();
	}

}

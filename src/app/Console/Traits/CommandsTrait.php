<?php

namespace WPSPCORE\App\Console\Traits;

use Illuminate\Support\Facades\File;
use WPSPCORE\Funcs;

/**
 * @property Funcs $funcs
 */
trait CommandsTrait {

	public $coreNamespace = 'WPSPCORE';
	public $funcs         = null;

	/*
	 *
	 */

	public function replaceNamespaces($content) {
		$content = str_replace('{{ rootNamespace }}', $this->funcs->rootNamespace, $content);
		$content = str_replace('{{ coreNamespace }}', $this->coreNamespace, $content);
		$content = str_replace('{{ root_namespace }}', $this->funcs->rootNamespace, $content);
		$content = str_replace('{{ core_namespace }}', $this->coreNamespace, $content);
		$content = str_replace('{{ demo_name }}', $this->demoName(), $content);
		return $content;
	}

	/**
	 * Tên các trang mẫu trong plugin. Installer đổi tên này theo tên ngắn của plugin;
	 * plugin tạo bằng installer cũ vẫn giữ "wpsp".
	 */
	public function demoName() {
		$shortName = $this->funcs->_getAppShortName();
		return is_dir($this->funcs->_getResourcesPath('/views/admin-pages/' . $shortName)) ? $shortName : 'wpsp';
	}

	/**
	 * Chu kỳ "everyMinute" trong plugin mẫu được đăng ký kèm tên ngắn của plugin để không trùng với plugin khác.\
	 * Plugin tạo từ bản cũ vẫn đăng ký "everyMinute" thì giữ nguyên.
	 */
	public function wordpressInterval($interval) {
		$routeFile = $this->funcs->mainPath . '/routes/Schedules.php';
		$name      = $this->funcs->_getAppShortName() . '_every_minute';
		if ($interval === 'everyMinute' && is_file($routeFile) && str_contains(file_get_contents($routeFile), "Route::interval('" . $name . "'")) {
			return $name;
		}
		return $interval;
	}

	public function validateClassName($className = null, $inputName = 'name') {
		if (empty($className) || @preg_match('/[^A-Za-z0-9_]/', $className)) {
			$this->fail('The ' . $inputName . ': "' . $className . '" is invalid! Allow characters: A-Z, a-z, 0-9, _');
		}
	}

	public function validateSlug($string = null, $inputName = 'slug') {
		if (empty($string) || @preg_match('/[^A-Za-z0-9_-]/', $string)) {
			$this->fail('The ' . $inputName . ': "' . $string . '" is invalid! Allow characters: A-Z, a-z, 0-9, _ and -');
		}
	}

	public function validatePath($path = null, $inputName = 'path') {
		if (empty($path) || @preg_match('/[^A-Za-z0-9_\/-]/', $path)) {
			$this->fail('The ' . $inputName . ': "' . $path . '" is invalid! Allow characters: A-Z, a-z, 0-9, _, - and /');
		}
	}

	/*
	 *
	 */

	public function getRouteContent($routeName) {
		return File::get($this->funcs->mainPath . '/routes/' . $routeName . '.php');
	}

	/*
	 *
	 */

	public function saveRouteContent($routeName, $content) {
		File::put($this->funcs->mainPath . '/routes/' . $routeName . '.php', $content);
	}

	/*
	 *
	 */

	public function addClassToRoute($routeName, $findFunction, $newLineForFindFunction, $newLineUseClass) {
		$routeContent = $this->getRouteContent($routeName);

		// Dòng route này đã có (không tính dòng bị chú thích) → không thêm lần nữa.
		if (preg_match('/^[ \t]*' . preg_quote(trim($newLineForFindFunction), '/') . '/m', $routeContent)) {
			return false;
		}

		$routeContent = preg_replace('/public function ' . $findFunction . '([\S\s]*?)\{/iu', 'public function ' . $findFunction . "$1{\n" . $newLineForFindFunction, $routeContent);
		if (!strpos($routeContent, $newLineUseClass)) {
			$routeContent = preg_replace('/(\n\s*)class ' . $routeName . ' \{/iu', "\n" . $newLineUseClass . '$1class ' . $routeName . ' {', $routeContent);
		}
		$this->saveRouteContent($routeName, $routeContent);

		return true;
	}

	/*
	 *
	 */

	public function slug($str, $separator = '-') {
		if (empty($str)) {
			return '';
		}

		// 1. Chuyển về chữ thường
		$str = mb_strtolower(trim($str), 'UTF-8');

		// 2. Thay thế các ký tự có dấu tiếng Việt thành không dấu
		$unicode = [
			'a' => 'á|à|ả|ã|ạ|ă|ắ|ằ|ẳ|ẵ|ặ|â|ấ|ầ|ẩ|ẫ|ậ',
			'd' => 'đ',
			'e' => 'é|è|ẻ|ẽ|ẹ|ê|ế|ề|ể|ễ|ệ',
			'i' => 'í|ì|ỉ|ĩ|ị',
			'o' => 'ó|ò|ỏ|õ|ọ|ô|ố|ồ|ổ|ỗ|ộ|ơ|ớ|ờ|ở|ỡ|ợ',
			'u' => 'ú|ù|ủ|ũ|ụ|ư|ứ|ừ|ử|ữ|ự',
			'y' => 'ý|ỳ|ỷ|ỹ|ỵ',
		];

		foreach ($unicode as $nonUnicode => $uni) {
			$str = preg_replace("/($uni)/u", $nonUnicode, $str);
		}

		// 3. Xóa các ký tự không phải chữ cái, số, khoảng trắng, "-" hoặc "_"
		$str = preg_replace('/[^a-z0-9\s_-]/u', '', $str);

		// 4. Thay thế khoảng trắng, "-", "_" liên tiếp bằng ký tự separator (giống Str::slug của Laravel)
		$str = preg_replace('/[\s_-]+/', $separator, $str);

		// 5. Cắt bỏ separator thừa ở đầu và cuối chuỗi
		$str = trim($str, $separator);

		return $str;
	}

	/*
	 * Cùng API với bản LITE. WPSPCORE luôn có Blade.
	 */

	public function usesBlade() {
		return true;
	}

	public function viewExtension() {
		return '.blade.php';
	}

	/** Lấy nội dung view mẫu trong /Console/Views/. */
	public function getViewStub($group, $file) {
		return File::get(__DIR__ . '/../Views/' . $group . '/' . $file);
	}

}
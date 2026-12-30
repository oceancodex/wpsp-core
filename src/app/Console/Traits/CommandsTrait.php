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
		$this->ensureUsableClassName($className, $inputName);
	}

	/**
	 * @param bool $asClassName Chuỗi này có được dùng làm tên class không (đa số lệnh make:* có). Đặt false nếu chỉ dùng
	 *                          làm chuỗi trong route, vd: make:ajax.
	 */
	public function validateSlug($string = null, $inputName = 'slug', $asClassName = true) {
		if (empty($string) || @preg_match('/[^A-Za-z0-9_-]/', $string)) {
			$this->fail('The ' . $inputName . ': "' . $string . '" is invalid! Allow characters: A-Z, a-z, 0-9, _ and -');
		}
		if ($asClassName) {
			$this->ensureUsableClassName(preg_replace('/[^A-Za-z0-9_]/', '_', $string), $inputName);
		}
	}

	/**
	 * Đúng ký tự thôi chưa đủ: tên bắt đầu bằng số ("9lich") hoặc là từ khoá của PHP ("class", "list") sẽ tạo ra class
	 * và dòng route sai cú pháp, làm sập cả site lẫn artisan.
	 */
	protected function ensureUsableClassName($className, $inputName = 'name') {
		if (preg_match('/^[0-9]/', $className)) {
			$this->fail('The ' . $inputName . ': "' . $className . '" is invalid! It is used as a PHP class name, so it cannot start with a number.');
		}

		$reserved = [
			'__halt_compiler', 'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone', 'const',
			'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty', 'enddeclare', 'endfor', 'endforeach',
			'endif', 'endswitch', 'endwhile', 'enum', 'eval', 'exit', 'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function',
			'global', 'goto', 'if', 'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'interface', 'isset', 'list',
			'match', 'namespace', 'new', 'or', 'print', 'private', 'protected', 'public', 'readonly', 'require', 'require_once',
			'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use', 'var', 'while', 'xor', 'yield',
			'__class__', '__dir__', '__file__', '__function__', '__line__', '__method__', '__namespace__', '__trait__', '__property__',
			'self', 'parent', 'int', 'float', 'bool', 'string', 'true', 'false', 'null', 'void', 'iterable', 'object', 'mixed', 'never',
		];

		if (in_array(strtolower($className), $reserved, true)) {
			$this->fail('The ' . $inputName . ': "' . $className . '" is reserved by PHP and cannot be used as a class name. Please choose another one.');
		}

		$this->ensureNotImportedByStub($className, $inputName);
	}

	/**
	 * Tệp mẫu của lệnh có "use Illuminate\Http\Request;" thì class sắp tạo không được tên là "request": PHP báo "Cannot declare class ...
	 * because the name is already in use" và cả site lẫn artisan ngừng chạy. Phải kiểm tra trước khi ghi bất kỳ tệp nào.
	 *
	 * Tệp mẫu của lệnh make:post-type là post-type.stub, có thể thêm "-view", "-template".
	 */
	protected function ensureNotImportedByStub($className, $inputName = 'name') {
		$stub  = preg_quote(substr((string)$this->getName(), strlen('make:')), '/');
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../Stubs', \FilesystemIterator::SKIP_DOTS));

		foreach ($files as $file) {
			if (!preg_match('/^' . $stub . '(-view|-template)?\.stub$/', $file->getFilename())) {
				continue;
			}

			$imports = $this->importedNames(str_replace(['{{ ', ' }}'], '', file_get_contents($file->getPathname())));

			if (isset($imports[strtolower($className)])) {
				$this->fail('The ' . $inputName . ': "' . $className . '" cannot be used: the new file already imports a class named "' . basename(str_replace('\\', '/', $imports[strtolower($className)])) . '". Please choose another one.');
			}
		}
	}

	/**
	 * WordPress không đăng ký tên dài quá giới hạn (post type 20 ký tự, taxonomy 32), và chỉ báo khi bật WP_DEBUG.
	 */
	public function validateLength($string, $max, $inputName = 'name') {
		if (strlen($string) > $max) {
			$this->fail('The ' . $inputName . ': "' . $string . '" is too long! WordPress allows at most ' . $max . ' characters, this one has ' . strlen($string) . '.');
		}
	}

	/**
	 * Tên WordPress đã dùng thì không được đăng ký lại:
	 * - Loại có sẵn: "post" ghi đè bài viết, mọi bài cũ báo 404.
	 * - Biến trên URL: có post type "author" thì "/author/ten" và "?author=1" được hiểu là một bài của loại đó.
	 * - Địa chỉ REST: "categories" chiếm "/wp-json/wp/v2/categories" mà trình soạn thảo khối đang dùng.
	 *
	 * Không phân biệt hoa thường: WordPress đổi tên post type thành chữ thường, MySQL coi "Category" và "category" là một.
	 */
	public function ensureNotUsedByWordPress($string, $inputName = 'name') {
		$used = [
			// Post type và taxonomy có sẵn.
			'attachment', 'category', 'custom_css', 'customize_changeset', 'link_category', 'nav_menu', 'nav_menu_item', 'oembed_cache',
			'page', 'post', 'post_format', 'post_tag', 'revision', 'user_request', 'wp_block', 'wp_font_face', 'wp_font_family',
			'wp_global_styles', 'wp_navigation', 'wp_pattern_category', 'wp_template', 'wp_template_part', 'wp_template_part_area', 'wp_theme',

			// Biến trên URL.
			'action', 'attachment_id', 'author', 'author_name', 'cat', 'category_name', 'cpage', 'day', 'embed', 'favicon', 'feed', 'hour',
			'm', 'minute', 'monthnum', 'name', 'order', 'orderby', 'p', 'page_id', 'paged', 'pagename', 'post_type', 'preview', 'robots', 's',
			'search', 'second', 'tag', 'taxonomy', 'tb', 'term', 'theme', 'w', 'withcomments', 'withoutcomments', 'year',

			// Địa chỉ REST trong "wp/v2".
			'block-types', 'blocks', 'categories', 'comments', 'font-collections', 'font-families', 'global-styles', 'icons', 'media',
			'menu-items', 'menu-locations', 'menus', 'navigation', 'pages', 'plugins', 'posts', 'settings', 'sidebars', 'statuses', 'tags',
			'taxonomies', 'themes', 'types', 'users', 'widget-types', 'widgets',
		];

		if (in_array(strtolower($string), $used, true)) {
			$this->fail('The ' . $inputName . ': "' . $string . '" is already used by WordPress, using it again would break existing pages or the editor. Please choose another one.');
		}
	}

	public function validatePath($path = null, $inputName = 'path') {
		if (empty($path) || @preg_match('/[^A-Za-z0-9_\/-]/', $path)) {
			$this->fail('The ' . $inputName . ': "' . $path . '" is invalid! Allow characters: A-Z, a-z, 0-9, _, - and /');
		}
	}

	/**
	 * Trả về phương thức HTTP viết thường, để trống thì là "get".
	 *
	 * Giá trị này được ghi thẳng vào tệp route thành Route::get(...). Gõ sai ("GETT", "get|post") thì route không bao giờ
	 * khớp, hoặc tệp route sai cú pháp làm sập cả site lẫn artisan.
	 */
	public function validateMethod($method = null) {
		$name = strtolower(trim((string)$method)) ?: 'get';
		if (!in_array($name, ['get', 'post', 'put', 'patch', 'delete'], true)) {
			$this->fail('The method: "' . $method . '" is invalid! Allow methods: GET, POST, PUT, PATCH, DELETE');
		}
		return $name;
	}

	/**
	 * Giá trị của các tuỳ chọn --namespace, --ver, --parent... được ghi vào giữa hai dấu nháy trong tệp PHP: có dấu nháy thì
	 * tệp sai cú pháp, làm sập cả site lẫn artisan. Trả về chính giá trị đó, để trống vẫn hợp lệ.
	 *
	 * @param string $extraCharacters Các ký tự được phép thêm, vd: "?=&" cho "edit.php?post_type=page".
	 */
	public function validateOption($value, $inputName, $extraCharacters = '') {
		if (preg_match('/[^A-Za-z0-9_.\/' . preg_quote($extraCharacters, '/') . '-]/', (string)$value)) {
			$allowed = implode(', ', str_split('_-./' . $extraCharacters));
			$this->fail('The ' . $inputName . ': "' . $value . '" is invalid! Allow characters: A-Z, a-z, 0-9, ' . $allowed);
		}
		return $value;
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

	/**
	 * Nhiều lệnh make:* có thể chạy cùng lúc (script, công cụ AI). Các lệnh cùng đọc rồi cùng ghi một tệp route sẽ làm mất
	 * dòng của nhau hoặc làm tệp sai cú pháp, nên mỗi lúc chỉ một lệnh được sửa tệp đó.
	 */
	protected function withRouteLock($routeName, callable $callback) {
		// Không khoá thẳng tệp route: trên Windows, website sẽ không đọc được tệp đang bị khoá.
		$path = $this->funcs->mainPath . '/routes/' . $routeName . '.php';
		$lock = @fopen(sys_get_temp_dir() . '/wpsp-route-' . md5(realpath($path) ?: $path) . '.lock', 'c');

		if ($lock) flock($lock, LOCK_EX); // Chờ tới lượt.

		try {
			return $callback();
		}
		finally {
			if ($lock) fclose($lock); // Tự mở khoá.
		}
	}

	/**
	 * @param bool $atEnd Thêm route vào cuối hàm. Mặc định là đầu hàm, để route mới không bị một route tổng quát hơn đứng trước che mất.
	 */
	public function addClassToRoute($routeName, $findFunction, $newLineForFindFunction, $newLineUseClass, $atEnd = false) {
		return $this->withRouteLock($routeName, fn() => $this->writeClassToRoute($routeName, $findFunction, $newLineForFindFunction, $newLineUseClass, $atEnd));
	}

	protected function writeClassToRoute($routeName, $findFunction, $newLineForFindFunction, $newLineUseClass, $atEnd = false) {
		$routeContent = $this->getRouteContent($routeName);

		// Dòng route này đã có (không tính dòng bị chú thích) → không thêm lần nữa.
		if (preg_match('/^[ \t]*' . preg_quote(trim($newLineForFindFunction), '/') . '/m', $routeContent)) {
			return false;
		}

		$this->ensureNoImportConflict($routeName, $routeContent, $newLineUseClass);

		$appended     = $atEnd ? $this->appendToFunction($routeContent, $findFunction, $newLineForFindFunction) : null;
		$routeContent = $appended ?? preg_replace('/public function ' . $findFunction . '([\S\s]*?)\{/iu', 'public function ' . $findFunction . "$1{\n" . $newLineForFindFunction, $routeContent);
		if (!strpos($routeContent, $newLineUseClass)) {
			$routeContent = preg_replace('/(\n\s*)class ' . $routeName . ' \{/iu', "\n" . $newLineUseClass . '$1class ' . $routeName . ' {', $routeContent);
		}
		$this->saveRouteContent($routeName, $routeContent);

		return true;
	}

	/**
	 * Thêm một dòng vào cuối thân hàm. Đọc bằng tokenizer vì chuỗi và chú thích trong tệp route cũng có dấu ngoặc nhọn.
	 *
	 * @return string|null Null nếu không tìm được hàm.
	 */
	protected function appendToFunction($content, $function, $newLine) {
		if (!function_exists('token_get_all')) return null;

		$offset = 0;	// Vị trí của token đang đọc.
		$depth  = 0;	// Số ngoặc nhọn đang mở trong hàm.
		$found  = false;
		$last   = null;	// Token liền trước, không tính khoảng trắng.

		foreach (token_get_all($content) as $token) {
			[$id, $text] = is_array($token) ? $token : [$token, $token];

			if (!$found) {
				$found = $id === T_STRING && $last === T_FUNCTION && strcasecmp($text, $function) === 0;
				if ($id !== T_WHITESPACE) $last = $id;
			}
			elseif ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
				$depth++;
			}
			elseif ($id === '}' && --$depth === 0) {
				$eol = str_contains($content, "\r\n") ? "\r\n" : "\n";
				return rtrim(substr($content, 0, $offset)) . $eol . $newLine . $eol . "\t" . substr($content, $offset);
			}

			$offset += strlen($text);
		}

		return null;
	}

	/**
	 * Tên class không phân biệt hoa thường, nên class "route" sẽ đụng "use ... as Route" có sẵn trong tệp route
	 * và làm sập cả site. Gặp trường hợp này thì không ghi vào tệp route.
	 */
	protected function ensureNoImportConflict($routeName, $routeContent, $newLineUseClass) {
		// Chính class khai báo trong tệp route (vd: "class Shortcodes") cũng chiếm một tên.
		$used = $this->importedNames($routeContent) + [strtolower($routeName) => 'routes/' . $routeName . '.php'];

		foreach ($this->importedNames($newLineUseClass) as $alias => $class) {
			if (isset($used[$alias]) && strcasecmp($used[$alias], $class) !== 0) {
				$this->fail('The class "' . $class . '" was created but NOT added to routes/' . $routeName . '.php: the name "' . $alias . '" is already used there by "' . $used[$alias] . '". Please delete the new file and choose another name.');
			}
		}
	}

	/**
	 * Các tên mà những dòng "use ...;" trong $code chiếm: [tên viết thường => tên class đầy đủ].
	 */
	protected function importedNames($code) {
		preg_match_all('/^use\s+\\\\?([\w\\\\]+?)(?:\s+as\s+(\w+))?\s*;/mi', $code, $matches, PREG_SET_ORDER);

		$names = [];

		foreach ($matches as $match) {
			$alias = ($match[2] ?? '') ?: basename(str_replace('\\', '/', $match[1]));
			$names[strtolower($alias)] = $match[1];
		}

		return $names;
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
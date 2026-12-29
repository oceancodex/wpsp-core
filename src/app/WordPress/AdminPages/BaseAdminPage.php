<?php

namespace WPSPCORE\App\WordPress\AdminPages;

use WPSPCORE\App\Traits\InstanceMiddlewareTrait;
use WPSPCORE\BaseInstances;

abstract class BaseAdminPage extends BaseInstances {

	use AdminPageTrait, AdminPageScreenOptionsTrait, AdminPageMetaBoxesTrait, InstanceMiddlewareTrait;

	/**
	 * WordPress admin page properties.
	 */
	public $menu_title             = '';
	public $page_title             = '';
	public $capability             = null;
	public $menu_slug              = null;
	public $icon_url               = null;
	public $position               = null;
	public $parent_slug            = '';
	public $priority               = 10;

	/**
	 * Custom properties.
	 */
	public $forceInit              = false;
	public $forceInitPriority      = 10;
	public $forceInitIsSubmenuPage = false;
	public $forceInitParentSlug    = '';
	public $forceInitPageTitle     = '';
	public $forceInitMenuTitle     = '';
	public $forceInitCapability    = null;
	public $forceInitSlug          = null;
	public $forceInitCallback      = null;
	public $forceInitIconUrl       = null;
	public $forceInitPosition      = null;

	public $classes                = null;
	public $isSubmenuPage          = false;
	public $firstSubmenuTitle      = '';
	public $firstSubmenuClasses    = null;
	public $removeFirstSubmenu     = false;

	public $urlsMatchCurrentAccess = [];
	public $urlsMatchHighlightMenu = [];

	public $callback_function      = null;

	private $calledAssets          = false;

	/*
	 *
	 */

	public function afterConstruct() {
		$this->overrideCallbackFunction($this->extraParams['callback_function'] ?? null);
		$this->overrideMenuSlug($this->extraParams['full_path'] ?? null);
		$this->overridePriority($this->extraParams['priority'] ?? null);

		$this->forceInit();

		if (!$this->screenId) {
			$this->screenId = $this->funcs->_slugParams(['page']) ?? $this->menu_slug;
		}
	}

	/*
	 *
	 */

	/**
	 * Cần phải override "callback_function" để xử lý vấn đề maybeCallIndexMethod().\
	 * Tình huống xảy ra với AdminPages/wpsp_tab_tools.php\
	 * Khi callback của metabox là index(). Thì index() sẽ được gọi 2 lần.\
	 * Một lần ở maybeCallIndexMethod() và một lần ở callback của metabox.\
	 * Vì vậy, nếu chỉ muốn index() là callback hợp lệ render ra nội dung của metabox thì cần cho $callback_function = false.
	 */
	private function overrideCallbackFunction($callback_function = null) {
		if ($callback_function && $this->callback_function === null) {
			$this->callback_function = $callback_function;
		}
	}

	private function overrideMenuSlug($menu_slug = null) {
		if ($menu_slug && !$this->menu_slug) {
			$this->menu_slug = $menu_slug;
		}
	}

	private function overridePriority($priority = null) {
		// $this->priority luôn có giá trị mặc định (10) nên không thể dùng "!$this->priority" để quyết định.
		// Priority khai báo ở route (args['priority']) là cấu hình tường minh → luôn được áp dụng.
		if ($priority !== null && $priority !== '') {
			$this->priority = (int)$priority;
		}
	}

	/*
	 *
	 */

	public function init() {
		if (method_exists($this, 'beforeInit'))  {
			$this->callAdminPageMethod('beforeInit');
		}

		$this->addAdminMenuPage();
		$this->handleAdminMenuClasses();
		$this->matchHighlightMenu();
		$this->matchCurrentAccess();

		if (method_exists($this, 'afterInit'))  {
			$this->callAdminPageMethod('afterInit');
		}
	}

	public function forceInit() {
		// Set force init (boolean).
		if (!$this->forceInit && isset($this->extraParams['route']->args['force_init']) && $this->extraParams['route']->args['force_init'] === true) {
			$this->forceInit = true;
//			$routeMethod = $this->extraParams['route']?->method ?? null;
		}

		// Set force init priority.
		// $forceInitPriority có mặc định 10 → args của route (tường minh) luôn được ưu tiên.
		if (isset($this->extraParams['route']->args['force_init_priority'])) {
			$this->forceInitPriority = (int)$this->extraParams['route']->args['force_init_priority'];
		}

		// Set force init is submenu page.
		if (!$this->forceInitIsSubmenuPage && isset($this->extraParams['route']?->args['force_init_is_submenu_page'])) {
			$this->forceInitIsSubmenuPage = $this->extraParams['route']?->args['force_init_is_submenu_page'];
		}

		// Set force init parent slug.
		if (!$this->forceInitParentSlug && isset($this->extraParams['route']?->args['force_init_parent_slug'])) {
			$this->forceInitParentSlug = $this->extraParams['route']?->args['force_init_parent_slug'];
		}

		// Set force init page title.
		if (!$this->forceInitPageTitle && isset($this->extraParams['route']?->args['force_init_page_title'])) {
			$this->forceInitPageTitle = $this->extraParams['route']?->args['force_init_page_title'];
		}

		// Set force init menu title.
		if (!$this->forceInitMenuTitle && isset($this->extraParams['route']?->args['force_init_menu_title'])) {
			$this->forceInitMenuTitle = $this->extraParams['route']?->args['force_init_menu_title'];
		}

		// Set force init capability.
		if (!$this->forceInitCapability && isset($this->extraParams['route']?->args['force_init_capability'])) {
			$this->forceInitCapability = $this->extraParams['route']?->args['force_init_capability'];
		}

		// Set force init slug.
		if (!$this->forceInitSlug && isset($this->extraParams['route']?->args['force_init_slug'])) {
			$this->forceInitSlug = $this->extraParams['route']?->args['force_init_slug'];
		}

		// Set force init callback.
		if (!$this->forceInitCallback && isset($this->extraParams['route']?->args['force_init_callback'])) {
			$this->forceInitCallback = $this->extraParams['route']?->args['force_init_callback'];
		}

		// Set force init icon url.
		if (!$this->forceInitIconUrl && isset($this->extraParams['route']?->args['force_init_icon_url'])) {
			$this->forceInitIconUrl = $this->extraParams['route']?->args['force_init_icon_url'];
		}

		// Set force init position.
		if (!$this->forceInitPosition && isset($this->extraParams['route']?->args['force_init_position'])) {
			$this->forceInitPosition = $this->extraParams['route']?->args['force_init_position'];
		}

		if ($this->forceInit) {
			if (method_exists($this, 'beforeForceInit'))  {
				$this->callAdminPageMethod('beforeForceInit');
			}

			$this->addAdminMenuPageForce();

			if (method_exists($this, 'afterForceInit'))  {
				$this->callAdminPageMethod('afterForceInit');
			}
		}
	}

	/**
	 * Method render admin page được force init, theo thứ tự ưu tiên:
	 * 1. "force_init_callback" khai báo ở route hoặc class.
	 * 2. Route GET và URL hiện tại khớp route → method của chính route, vd: Route::get('page&tab=list', [X::class, 'create']).
	 * 3. "index". Route POST, PUT... chỉ xử lý dữ liệu nên trang vẫn do "index" render.
	 */
	private function forceInitCallbackMethod(): string {
		if ($this->forceInitCallback) {
			return $this->forceInitCallback;
		}

		$route = $this->extraParams['route'] ?? null;

		if (
			is_string($this->callback_function) && $this->callback_function !== ''
			&& strtolower((string)($route->method ?? '')) === 'get'
			&& $this->funcs->_matchRoutePath($route->fullPath, $this->request->getRequestUri())
		) {
			return $this->callback_function;
		}

		return 'index';
	}

	/**
	 * fullPath dùng cho callback của admin page được force init.
	 * - Slug đăng ký vẫn là forceInitSlug (slug hợp lệ của WordPress).
	 * - fullPath dùng regex gốc của route (vd: subtasks&show=(?P<subtask>\d+)...) để getCallParams()
	 *   lấy được named group, nhờ đó binding model hoạt động.
	 * - Nếu URL hiện tại không khớp regex route (vd: ?page=payment_requests không có &tab=list)
	 *   thì dùng forceInitSlug như cũ.
	 */
	private function forceInitCallbackFullPath() {
		$routeFullPath = $this->extraParams['full_path'] ?? null;
		$forceRegex    = $this->extraParams['route']->args['force_regex'] ?? false;

		if ($routeFullPath && $this->matchedRouteUri($this->extraParams['route'] ?? null, $routeFullPath, $this->funcs->_regexPath($routeFullPath, $forceRegex), $this->request->getRequestUri()) !== null) {
			return $routeFullPath;
		}

		return $this->forceInitSlug;
	}

	/*
	 *
	 */

	/**
	 * Callback in nội dung trang. Method có thể echo như WordPress, hoặc return view(...), return redirect(...) như Laravel.
	 */
	private function prepareRenderCallback($method, $path, $fullPath): \Closure {
		$callback = $this->prepareCallbackFunction($method, $path, $fullPath);

		return fn(...$args) => $this->handleAdminActionResult($callback(...$args), true);
	}

	private function addMenuPage() {
		$callback = null;

		if ($this->callback_function && method_exists($this, $this->callback_function)) {
			$callback = $this->prepareRenderCallback($this->callback_function, $this->menu_slug, $this->extraParams['full_path'] ?? $this->menu_slug);
		}

		// Nếu force_init là true và không có callback_function, thì sử dụng phương thức index
		if ($this->forceInit && $this->callback_function === null) {
			$callback = $this->prepareRenderCallback('index', $this->menu_slug, $this->extraParams['full_path'] ?? $this->menu_slug);
		}

		$menuPage = add_menu_page(
			$this->page_title ?: $this->menu_title ?: $this->menu_slug,
			$this->menu_title ?: $this->menu_slug,
			$this->capability,
			$this->menu_slug,
			$callback,
			$this->icon_url,
			$this->position
		);

		// Khi có nhiều submenu, WordPress sẽ tự sinh submenu cho trang chính.
		// Thay đổi tên submenu tự sinh.
		if ($this->firstSubmenuTitle) {
			remove_submenu_page($this->menu_slug, $this->menu_slug); // Xóa submenu tự sinh
			add_submenu_page(
				$this->menu_slug,
				$this->page_title ?: $this->firstSubmenuTitle,
				$this->firstSubmenuTitle,
				$this->capability,
				$this->forceInit ? ($this->forceInitSlug ?? $this->menu_slug) : $this->menu_slug,
				$callback,
				$this->position
			);
		}

		return $menuPage;
	}

	private function addSubMenuPage() {
		$callback = null;

		if ($this->callback_function && method_exists($this, $this->callback_function)) {
			$callback = $this->prepareRenderCallback($this->callback_function, $this->menu_slug, $this->extraParams['full_path'] ?? $this->menu_slug);
		}

		// Nếu force_init là true và không có callback_function, thì sử dụng phương thức index
		if ($this->forceInit && $this->callback_function === null) {
			$callback = $this->prepareRenderCallback('index', $this->menu_slug, $this->extraParams['full_path'] ?? $this->menu_slug);
		}

		$subMenuPage = add_submenu_page(
			$this->parent_slug,
			$this->page_title ?: $this->menu_title ?: $this->menu_slug,
			$this->menu_title ?: $this->menu_slug,
			$this->capability,
			$this->menu_slug,
			$callback,
			$this->position
		);

		/**
		 * Khi đăng ký và load submenu page và không có parent_slug, thiết lập title cho trang admin trước khi header render.\
		 * Hook load-{$hook} chạy trong admin.php trước khi include admin-header.php, nên $title đã có giá trị khi tới strip_tags. Cách này cũng giúp tab trình duyệt hiện đúng tiêu đề.
		 */
		if ($subMenuPage && empty($this->parent_slug)) {
			$pageTitle = $this->page_title ?: $this->menu_title ?: $this->menu_slug;
			add_action('load-' . $subMenuPage, function () use ($pageTitle) {
				global $title;
				if (empty($title)) {
					$title = $pageTitle;
				}
			});
		}

		return $subMenuPage;
	}

	private function addAdminMenuPage() {
		add_action('admin_menu', function() {
			$adminPage = $this->isSubmenuPage ? $this->addSubMenuPage() : $this->addMenuPage();

			// Hook sau khi add admin menu page hoặc submenu page.
			if (method_exists($this, 'afterAddAdminPage')) {
				$this->callAdminPageMethod('afterAddAdminPage', ['adminPage' => $adminPage]);
			}

			// Hook chạy trước khi load admin page.
			if (method_exists($this, 'beforeLoadAdminPage')) {
				$this->callAdminPageMethod('beforeLoadAdminPage', ['adminPage' => $adminPage]);
			}

			/**
			 * Action "load-{admin_page}" chỉ hoạt động với admin menu page được register với slug chuẩn WordPress. Ví dụ: "edit.php", "post-new.php", hoặc "my_custom_page".\
			 * Với các dạng slug khác như: "wpsp&tab=tab-1", action này không hoạt động.
			 */
			add_action('load-' . $adminPage, function() use ($adminPage) {
				// Giữ khung wp-admin trong bộ đệm để index() vẫn trả về được response, chuyển trang... thay cho trang.
				ob_start();

				if (method_exists($this, 'beforeInLoadAdminPage')) {
					$this->callAdminPageMethod('beforeInLoadAdminPage', ['adminPage' => $adminPage]);
				}

				// Enqueue assets.
				$this->assets();

				// Hook chạy trong khi load admin page.
				if (method_exists($this, 'afterInLoadAdminPage')) {
					$this->callAdminPageMethod('afterInLoadAdminPage', ['adminPage' => $adminPage]);
				}
			});

			// Hook chạy sau khi load admin page.
			if (method_exists($this, 'afterLoadAdminPage')) {
				$this->callAdminPageMethod('afterLoadAdminPage', ['adminPage' => $adminPage]);
			}
		}, $this->priority, $this->extraParams['accepted_args'] ?? 1);

		/**
		 * Khi menu có nhiều submenu, WordPress sẽ tự sinh submenu cho trang chính ở vị trí đầu tiên.\
		 * Loại bỏ submenu tự sinh này khỏi danh sách menu items.
		 */
		if ($this->removeFirstSubmenu) {
			add_action('admin_menu', function() {
				remove_submenu_page($this->menu_slug, $this->menu_slug);
			}, 9999999999);
		}
	}

	/*
	 *
	 */

	private function addMenuPageForce() {
		$method   = $this->forceInitCallbackMethod();
		$callback = method_exists($this, $method)
			? $this->prepareRenderCallback($method, $this->forceInitSlug, $this->forceInitCallbackFullPath())
			: null;

		$menuPage = add_menu_page(
			$this->forceInitPageTitle ?: $this->forceInitMenuTitle ?: $this->forceInitSlug,
			$this->forceInitMenuTitle ?: $this->forceInitSlug,
			$this->forceInitCapability,
			$this->forceInitSlug,
			$callback,
			$this->forceInitIconUrl,
			$this->forceInitPosition
		);

		return $menuPage;
	}

	private function addSubMenuPageForce() {
		$method   = $this->forceInitCallbackMethod();
		$callback = method_exists($this, $method)
			? $this->prepareRenderCallback($method, $this->forceInitSlug, $this->forceInitCallbackFullPath())
			: null;

		$subMenuPage = add_submenu_page(
			$this->forceInitParentSlug,
			$this->forceInitPageTitle ?: $this->forceInitMenuTitle ?: $this->forceInitSlug,
			$this->forceInitMenuTitle ?: $this->forceInitSlug,
			$this->forceInitCapability,
			$this->forceInitSlug,
			$callback,
			$this->forceInitPosition
		);

		/**
		 * Khi đăng ký và load submenu page và không có parent_slug, thiết lập title cho trang admin trước khi header render.\
		 * Hook load-{$hook} chạy trong admin.php trước khi include admin-header.php, nên $title đã có giá trị khi tới strip_tags. Cách này cũng giúp tab trình duyệt hiện đúng tiêu đề.
		 */
		if ($subMenuPage && empty($this->forceInitParentSlug)) {
			$pageTitle = $this->forceInitPageTitle ?: $this->forceInitMenuTitle ?: $this->forceInitSlug;
			add_action('load-' . $subMenuPage, function () use ($pageTitle) {
				global $title;
				if (empty($title)) {
					$title = $pageTitle;
				}
			});
		}

		return $subMenuPage;
	}

	private function addAdminMenuPageForce() {
		add_action('admin_menu', function() {
			// Hai kiểm tra dưới đây đặt ở lúc đăng ký, vì "beforeForceInit" vẫn có thể gán slug và quyền.

			// Không có slug thì không đăng ký: slug rỗng làm WordPress trả 404 cho các trang ẩn (parent rỗng) của mọi plugin.
			if (!$this->forceInitSlug) {
				return;
			}

			// Route và class không khai báo quyền → dùng $capability của class. Để null thì WordPress chặn mọi người (403), kể cả quản trị viên.
			if (!$this->forceInitCapability) {
				$this->forceInitCapability = $this->capability;
			}

			$adminPage = $this->forceInitIsSubmenuPage ? $this->addSubMenuPageForce() : $this->addMenuPageForce();

			// Hook sau khi add admin menu page hoặc submenu page.
			if (method_exists($this, 'afterAddAdminPageForce')) {
				$this->callAdminPageMethod('afterAddAdminPageForce', ['adminPage' => $adminPage]);
			}

			// Hook chạy trước khi load admin page.
			if (method_exists($this, 'beforeLoadAdminPageForce')) {
				$this->callAdminPageMethod('beforeLoadAdminPageForce', ['adminPage' => $adminPage]);
			}

			/**
			 * Action "load-{admin_page}" chỉ hoạt động với admin menu page được register với slug chuẩn WordPress. Ví dụ: "edit.php", "post-new.php", hoặc "my_custom_page".\
			 * Với các dạng slug khác như: "wpsp&tab=tab-1", action này không hoạt động.
			 */
			add_action('load-' . $adminPage, function() use ($adminPage) {
				// Giữ khung wp-admin trong bộ đệm để index() vẫn trả về được response, chuyển trang... thay cho trang.
				ob_start();

				if (method_exists($this, 'beforeInLoadAdminPageForce')) {
					$this->callAdminPageMethod('beforeInLoadAdminPageForce', ['adminPage' => $adminPage]);
				}

				// Enqueue assets.
				$this->assets();

				// Hook chạy trong khi load admin page.
				if (method_exists($this, 'afterInLoadAdminPageForce')) {
					$this->callAdminPageMethod('afterInLoadAdminPageForce', ['adminPage' => $adminPage]);
				}
			});

			// Hook chạy sau khi load admin page.
			if (method_exists($this, 'afterLoadAdminPageForce')) {
				$this->callAdminPageMethod('afterLoadAdminPageForce', ['adminPage' => $adminPage]);
			}
		}, $this->forceInitPriority);
	}

	/*
	 *
	 */

	/**
	 * Mặc định khi "add_menu_page" hay "add_submenu_page" với slug tiêu chuẩn và callback "index"\
	 * thì callback sẽ được gọi bình thường. Tuy nhiên, khi thêm admin menu page mà slug chứa dấu "&" thì callback sẽ không được gọi.
	 * Hàm này sẽ gọi method "index" để thực thi callback theo đúng format bình thường.
	 */
	private function maybeCallIndexMethod() {
		if (
			!$this->forceInit
			&& $this->callback_function === 'index'
			&& method_exists($this, 'index')
			&& str_contains($this->menu_slug, '&')
		) {
			$this->handleAdminActionResult($this->callAdminPageMethod('index'), true);
		}
	}

	/**
	 * Một mẫu URL trong "urlsMatchHighlightMenu" / "urlsMatchCurrentAccess" (chuỗi hoặc regex) có khớp với request hiện tại hay không.
	 *
	 * WordPress mở trang theo $_GET, nên "?tab=settings&page=wpsp" và "?page=wpsp&a=1&tab=settings" cũng là tab Settings.\
	 * Vì vậy ngoài URL gốc còn so với URL đã xếp lại tham số theo thứ tự của mẫu (xem Funcs::_adminRouteUris()).
	 */
	private function matchCurrentUrl($pattern, $currentRequest): bool {
		// Nếu URL không phải regex, hãy chuyển nó thành regex.
		$regex = str_starts_with($pattern, '/') ? $pattern : '/' . $this->funcs->_regexPath($pattern) . '/iu';

		foreach ($this->funcs->_adminRouteUris($pattern, $currentRequest) as $uri) {
			if ($this->funcs->_pregMatch($regex, $uri)) {
				return true;
			}
		}

		return false;
	}

	private function matchHighlightMenu() {
		$currentRequest = $this->request->getRequestUri();

		/**
		 * ---
		 * Tùy chọn khớp với request hiện tại.
		 * ---
		 * Xử lý "urlsMatchHighlightMenu".\
		 * Nếu có một trong các url khớp với request hiện tại,\
		 * thì highlight submenu nơi khai báo "urlsMatchHighlightMenu".
		 */
		if (!empty($this->urlsMatchHighlightMenu) && is_array($this->urlsMatchHighlightMenu)) {
			foreach ($this->urlsMatchHighlightMenu as $urlMatchHighlightMenu) {
				if ($this->matchCurrentUrl($urlMatchHighlightMenu, $currentRequest)) {
					add_filter('parent_file', function($parent_file) {
						return $this->parent_slug;
					});
					add_filter('submenu_file', function($submenu_file) {
						return $this->menu_slug;
					});

					/**
					 * "parent_file" và "submenu_file" chỉ có thể highlight 1 menu duy nhất.\
					 * Nếu muốn highlight nhiều menu, cần phải xử lý class="" của menu đó.
					 */
					if ($this->isSubmenuPage) {
						$this->handleAdminMenuClasses('current');
					}
					else {
						$this->handleAdminMenuClasses('wp-menu-open wp-has-current-submenu');
					}

					if (method_exists($this, 'matchedHighLightMenu')) {
						$this->callAdminPageMethod('matchedHighLightMenu');
					}

					break;
				}
			}
		}

		/**
		 * ---
		 * Tự động khớp với request hiện tại.
		 * ---
		 * Khi truy cập submenu, highlight nó.
		 */
		else {
			if ($this->funcs->_matchRoutePath($this->menu_slug, $currentRequest, true, false, true)) {
				add_filter('submenu_file', function($submenu_file) {
					return $this->menu_slug;
				});
			}
		}
	}

	private function matchCurrentAccess() {
		$currentRequest = $this->request->getRequestUri();

		/**
		 * ---
		 * Tùy chọn khớp với request hiện tại.
		 * ---
		 * Xử lý "urlsMatchCurrentAccess".\
		 * Nếu có một trong các url khớp với request hiện tại, thì chạy các code bên trong.
		 */
		if (!empty($this->urlsMatchCurrentAccess) && is_array($this->urlsMatchCurrentAccess)) {
			foreach ($this->urlsMatchCurrentAccess as $urlMatchCurrentAccess) {
				if ($this->matchCurrentUrl($urlMatchCurrentAccess, $currentRequest)) {
					$this->assets();

					if ($this->screenId) {
						$this->overrideCurrentScreen();
					}

					if ($this->pagenow) {
						$this->overridePageNow();
					}

					$this->overridePageTitle();
					$this->maybeCallIndexMethod();

					if (method_exists($this, 'matchedCurrentAccess')) {
						$this->callAdminPageMethod('matchedCurrentAccess');
					}

					if ($this->showScreenOptions) {
						$this->showScreenOptions();
					}

					break;
				}
			}
		}

		/**
		 * ---
		 * Tự động khớp với request hiện tại.
		 * ---
		 * Khi $this->menu_slug khớp với request hiện tại => đang truy cập vào menu_slug này.\
		 * Chạy các code bên trong.
		 */
		else {
			if ($this->funcs->_matchRoutePath($this->menu_slug, $currentRequest, true, false, true)) {
				$this->assets();

				if ($this->screenId) {
					$this->overrideCurrentScreen();
				}

				if ($this->pagenow) {
					$this->overridePageNow();
				}

				$this->overridePageTitle();
				$this->maybeCallIndexMethod();

				if (method_exists($this, 'matchedCurrentAccess')) {
					$this->callAdminPageMethod('matchedCurrentAccess');
				}

				if ($this->showScreenOptions) {
					$this->showScreenOptions();
				}
			}
		}
	}

	/*
	 *
	 */

//	public function beforeInit() {}

//	public function afterAddAdminPage($adminPage) {}

//	public function beforeLoadAdminPage($adminPage) {}

//	public function beforeInLoadAdminPage($adminPage) {}

//	public function afterInLoadAdminPage($adminPage) {}

//	public function afterLoadAdminPage($adminPage) {}

//	public function afterInit() {}

	/*
	 *
	 */

//	public function beforeForceInit() {}

//	public function afterAddAdminPageForce($adminPage) {}

//	public function beforeLoadAdminPageForce($adminPage) {}

//	public function beforeInLoadAdminPageForce($adminPage) {}

//	public function afterInLoadAdminPageForce($adminPage) {}

//	public function afterLoadAdminPageForce($adminPage) {}

//	public function afterForceInit() {}

	/*
	 *
	 */

//	public function matchedHighLightMenu() {}

//	public function matchedCurrentAccess() {}

	/*
	 *
	 */

	/**
	 * Kiểm tra quyền + nonce cho các action thay đổi dữ liệu (POST / GET doaction=...).
	 *
	 * Các action của AdminPages chạy ở hook "init", TRƯỚC khi WordPress kiểm tra capability
	 * của trang admin (admin.php chỉ kiểm tra khi render trang). Vì vậy action thay đổi dữ liệu
	 * phải tự kiểm tra capability và nonce, không được dựa vào $capability của trang.
	 *
	 * Ví dụ:
	 *     // View:    @php wp_nonce_field('wpsp_create_role'); @endphp
	 *     // Handler: $this->verifyAdminAction('wpsp_create_role');
	 *
	 * @param string      $nonceAction Action của nonce (wp_nonce_field / wp_nonce_url).
	 * @param string|null $capability  Capability cần có. null = dùng $this->capability, cuối cùng là 'manage_options'.
	 * @param string      $nonceName   Tên field chứa nonce trong request.
	 */
	protected function verifyAdminAction(string $nonceAction, ?string $capability = null, string $nonceName = '_wpnonce'): void {
		$capability = $capability ?: ($this->capability ?: 'manage_options');

		if (!current_user_can($capability)) {
			wp_die(
				'<h1>ERROR: 403 - Access denied</h1><p>You are not allowed to perform this action.</p>',
				'ERROR: 403 - Access denied',
				['response' => 403, 'back_link' => true]
			);
		}

		$nonce = $_REQUEST[$nonceName] ?? '';
		$nonce = is_string($nonce) ? sanitize_text_field(wp_unslash($nonce)) : '';

		if (!$nonce || !wp_verify_nonce($nonce, $nonceAction)) {
			wp_die(
				'<h1>ERROR: 403 - Invalid request</h1><p>The link you followed has expired or is invalid. Please try again.</p>',
				'ERROR: 403 - Invalid request',
				['response' => 403, 'back_link' => true]
			);
		}
	}

	public function assets() {
		// Hàm này được gọi ở cả "init" và "load-{admin_page}", chỉ đăng ký một lần để styles(), scripts() không chạy lặp lại.
		if ($this->calledAssets) return;

		add_action('admin_enqueue_scripts', function() {
			/**
			 * Enqueue "dashboard" scripts để có thể sắp xếp gửi Ajax khi sắp xếp metaboxes và screen options trong admin page.
			 */
			wp_enqueue_script('dashboard');

			if (method_exists($this, 'styles')) {
				$this->callAdminPageMethod('styles');
			}

			if (method_exists($this, 'scripts')) {
				$this->callAdminPageMethod('scripts');
			}

			if (method_exists($this, 'localizeScripts')) {
				$this->callAdminPageMethod('localizeScripts');
			}
		}, 9999999999);

		$this->calledAssets = true;
	}

//	public function styles() {}

//	public function scripts() {}

//	public function localizeScripts() {}

	/**
	 * Chuyển hướng sau khi xử lý form rồi dừng hẳn. Kết quả hiện bằng Funcs::actionNotice(): ['saved' => 'true'], ['error' => '...'].
	 */
	protected function redirectWith(string $url, array $params = []): never {
		wp_safe_redirect(add_query_arg(array_map(fn($value) => rawurlencode((string)$value), $params), $url));
		exit;
	}

}
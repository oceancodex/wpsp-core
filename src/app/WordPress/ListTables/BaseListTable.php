<?php

namespace WPSPCORE\App\WordPress\ListTables;

use WPSPCORE\App\Traits\BaseInstancesTrait;

// WordPress chỉ nạp sẵn WP_List_Table ở một số màn hình wp-admin. Nạp tại đây để bảng dùng được ở mọi nơi
// (AJAX, REST, artisan) và để những package quét mọi lớp trong app/ không làm sập site.
if (!class_exists('\WP_List_Table') && defined('ABSPATH')) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * @method bulk_edit_form()
 */
abstract class BaseListTable extends \WP_List_Table {

	use BaseInstancesTrait;

	public $args             = [];

	public $allowScreenIds   = null;
	public $itemsPerPageKey  = null;
	public $bulkEditAssets	 = true;

	private $currentScreen   = null;

	/*
	 *
	 */

	public function __construct($args = [], $allowScreenIds = null, $mainPath = null, $rootNamespace = null, $prefixEnv = null, $extraParams = []) {
		global $current_screen;

		$this->currentScreen  = $current_screen;
		$this->args           = $args;
		$this->allowScreenIds = $allowScreenIds ?? $this->allowScreenIds;

		// WP_List_Table cần các hàm về màn hình, WordPress chỉ nạp chúng trong wp-admin. Nạp khi tạo bảng, không nạp
		// ở đầu file: nhiều plugin xem get_current_screen() có tồn tại là đang ở wp-admin.
		foreach (['class-wp-screen', 'screen', 'template'] as $file) {
			require_once ABSPATH . "wp-admin/includes/$file.php";
		}

		// Cần gọi __construct của parent trước.
		parent::__construct($this->args);

		// Hai phần chuẩn hóa bên dưới cần "funcs". Không chuyển baseInstanceConstruct() lên đây được,
		// vì customProperties() chạy trong đó và cần "itemsPerPageKey" đã chuẩn hóa.
		$this->beforeInstanceConstruct();

		// Chuẩn hóa "allowScreenIds".
		if (!$this->allowScreenIds) {
			$this->allowScreenIds = $this->funcs?->_slugParams(['page']);
		}

		// Chuẩn hóa "itemsPerPageKey".
		if (!$this->itemsPerPageKey) {
			$this->itemsPerPageKey = $this->currentScreen?->id ?? $this->funcs?->_getAppShortName() ?? 'wpsp';
			$this->itemsPerPageKey .= '_items_per_page';
		}

		// Khởi tạo các thuộc tính cơ bản.
		$this->baseInstanceConstruct($mainPath, $rootNamespace, $prefixEnv, $extraParams);

		// Tự động đăng ký các checkboxes để ẩn/hiện cột cho Custom List Table trên Screen Options panel.
		$this->autoScreenOptionColumns();

		// List table này có bulk edit hay không.
		$this->maybeEnqueueBulkEditAssets();
	}

	/**
	 * Tự động đăng ký các checkboxes để ẩn/hiện cột cho Custom List Table trên Screen Options panel.
	 */
	public function autoScreenOptionColumns() {
//		add_action('current_screen', function(\WP_Screen $current_screen) {
			$currentScreenId   = $this->currentScreen?->id ?? null;
			$showScreenOptions = $this->currentScreen?->show_screen_options ?? false;
			if ($currentScreenId && $showScreenOptions) {
				/**
				 * Kiểm tra xem "screenId" hiện tại có khớp với "allowScreenIds" được khải báo trong Custom List Table không.
				 * Nếu có thì kích hoạt tính năng "hidden columns" và "items per page" trên "sreen options panel".
				 */
				$isScreenMatched = false;

				// Nếu screenIds là mảng.
				if (is_array($this->allowScreenIds)) {
					foreach ($this->allowScreenIds as $allowScreenId) {
						// Nếu mỗi "screenId" bắt đầu bằng "/", xem như đó là Regex.
						if (str_starts_with($allowScreenId, '/') && preg_match($allowScreenId, $currentScreenId)) {
							$isScreenMatched = true;
							break;
						}
						// Nếu không, nó là chuỗi.
						elseif ($allowScreenId === $currentScreenId) {
							$isScreenMatched = true;
							break;
						}
					}
				}
				// Nếu screenIds là một chuỗi.
				elseif (is_string($this->allowScreenIds) && $currentScreenId == $this->allowScreenIds) {
					$isScreenMatched = true;
				}

				if (!$isScreenMatched) return;

				// Hiển thị tính năng hide columns trên screen options panel.
				add_filter("manage_{$currentScreenId}_columns", function($columns) {
					return array_merge($columns, $this->get_columns());
				});

				// Items per page độc lập theo mỗi screen.
				add_screen_option('per_page', [
					'default' => 20,
					'option'  => $this->itemsPerPageKey,
				]);
			}
//		}, 9999999999);
	}

	/**
	 * Thao tác hàng loạt đang được gửi lên và đã kiểm tra nonce + quyền, hoặc null.
	 *
	 * Chỉ nhận action có trong get_bulk_actions(): form khác trong cùng trang cũng gửi field "action"
	 * (vd: create_role), không được coi là thao tác của bảng.
	 */
	protected function verifiedBulkAction(string $capability = 'manage_options'): ?string {
		$action = $this->current_action();

		if (!$action || !array_key_exists($action, $this->get_bulk_actions())) {
			return null;
		}

		$nonce = $_REQUEST['_wpnonce'] ?? '';

		if (!current_user_can($capability) || !is_string($nonce) || !wp_verify_nonce($nonce, 'bulk-' . $this->_args['plural'])) {
			wp_die('Sorry, you are not allowed to perform this action.', '', ['response' => 403, 'back_link' => true]);
		}

		return $action;
	}

	/** ID các dòng được chọn. */
	protected function selectedItems(): array {
		$items = $this->request->query('items');
		return array_values(array_unique(array_filter(array_map('absint', is_array($items) ? $items : []))));
	}

	/**
	 * Tìm kiếm, sắp xếp và phân trang cho dữ liệu đã có sẵn trong bộ nhớ.
	 *
	 * @return array{0: array, 1: int} [các dòng của trang hiện tại, tổng số dòng]
	 */
	protected function paginateRows(array $rows, array $options): array {
		$search  = trim((string)($options['search'] ?? ''));
		$columns = $options['search_columns'] ?? [];
		$orderby = $options['orderby'] ?? null;
		$perPage = max(1, (int)($options['per_page'] ?? 20));
		$paged   = max(1, (int)($options['paged'] ?? 1));

		if ($search !== '') {
			$rows = array_filter($rows, function($row) use ($search, $columns) {
				foreach ($columns as $column) {
					if (is_scalar($row[$column] ?? null) && mb_stripos((string)$row[$column], $search) !== false) {
						return true;
					}
				}
				return false;
			});
		}

		if (is_string($orderby) && array_key_exists($orderby, $this->get_sortable_columns())) {
			usort($rows, fn($a, $b) => is_numeric($a[$orderby] ?? null) && is_numeric($b[$orderby] ?? null)
				? $a[$orderby] <=> $b[$orderby]
				: strcasecmp((string)($a[$orderby] ?? ''), (string)($b[$orderby] ?? '')));
			if (strtolower((string)($options['order'] ?? 'asc')) === 'desc') {
				$rows = array_reverse($rows);
			}
		}

		return [array_slice($rows, ($paged - 1) * $perPage, $perPage), count($rows)];
	}

	/** URL chạy 1 thao tác của bảng cho đúng 1 dòng, đã kèm nonce. */
	protected function rowActionUrl(string $action, $id): string {
		return wp_nonce_url(add_query_arg([
			'page'    => $this->request->query('page'),
			'tab'     => $this->request->query('tab'),
			'action'  => $action,
			'action2' => '-1',
			'items'   => [$id],
		], admin_url('admin.php')), 'bulk-' . $this->_args['plural']);
	}

	/**
	 * Redirects the request after processing a bulk action by removing unnecessary query variables
	 * from the URL to prevent repetition of the same actions.
	 *
	 * @return void
	 */
	public function redirectBulkActions($removeQueryVars = [], $params = []) {
		$defaultRemoveQueryVars = [
			'_wp_http_referer',
			'_wpnonce',
			'action',
			'action2',
			'bulk_action',
		];

		$removeQueryVars = array_merge($defaultRemoveQueryVars, $removeQueryVars);

		if (isset($_REQUEST['action']) && isset($_REQUEST['action2'])) {
			$url = remove_query_arg($removeQueryVars, stripslashes($_SERVER['REQUEST_URI']));

			if (!empty($params)) {
				$url = add_query_arg($params, $url);
			}

			wp_safe_redirect($url);
			exit;
		}
	}

	/**
	 * Kiểm tra và đăng ký assets cho chức năng bulk edit nếu list table hỗ trợ.
	 *
	 * Method này sẽ tự động đăng ký và enqueue script bulk-edit.js nếu:
	 * - List table có method "bulk_edit_form" được định nghĩa
	 * - Thuộc tính bulkEditAssets được set là true
	 *
	 * @return void
	 */
	public function maybeEnqueueBulkEditAssets() {
		if (method_exists($this, 'bulk_edit_form') && $this->bulkEditAssets) {
			wp_register_script('wpsp-bulk-edit',
				$this->funcs->asset('widen/custom/js/bulk-edit.js'),
				['jquery'],
				$this->funcs->_getVersion(),
				['in_footer' => true]
			);
			add_action('admin_enqueue_scripts', function() {
				wp_enqueue_script('wpsp-bulk-edit');
			});
		}
	}

}
<?php

namespace WPSPCORE\App\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Support\Arr;

/**
 * Guard "wordpress": đăng nhập bằng tài khoản và cookie của WordPress, user() trả về \WP_User.
 *
 *     // config/auth.php
 *     'guards' => ['wordpress' => ['driver' => 'wordpress']],
 *
 * Thêm 'provider' thì user() trả về model của provider đó thay vì \WP_User. Cần cho các package đòi kiểu
 * Authenticatable / Authorizable (spatie/laravel-permission, Filament...), vì \WP_User không có các kiểu này:
 *
 *     'guards' => ['wordpress' => ['driver' => 'wordpress', 'provider' => 'wp_users']],
 *
 *     Auth::guard('wordpress')->attempt(['login' => $nameOrEmail, 'password' => $password], $remember);
 *
 * Điều kiện kèm theo viết như Laravel, tên cột là cột của bảng users:
 *
 *     attempt(['login' => ..., 'password' => ..., 'user_status' => 0, fn($query) => $query->where(...)])
 *     attemptWhen(['login' => ..., 'password' => ...], fn($user) => !$user->isBanned())
 */
class WordPressGuard implements StatefulGuard {

	protected ?\WP_Error $lastError = null;

	/** Model của user hiện tại, chỉ dùng khi guard có provider. */
	protected ?Authenticatable $model = null;

	protected bool $resolving = false;

	/**
	 * @param string|null $userModel Model của bảng users, để kiểm tra các điều kiện kèm theo khi guard không có provider.
	 */
	public function __construct(protected ?UserProvider $provider = null, protected ?string $userModel = null) {}

	/*
	 *
	 */

	public function user(): \WP_User|Authenticatable|null {
		$user = $this->currentWPUser();

		if (!$user || !$this->provider) {
			return $user;
		}

		// WordPress có thể đổi user giữa chừng (wp_set_current_user, đăng nhập, đăng xuất) → chỉ dùng lại model khi còn đúng ID.
		if (!$this->model || (int)$this->model->getAuthIdentifier() !== $user->ID) {
			// retrieveById() chạy truy vấn; nơi theo dõi truy vấn (Telescope, Activitylog...) có thể hỏi lại user → lặp vô hạn.
			if ($this->resolving) {
				return null;
			}

			$this->resolving = true;

			try {
				$this->model = $this->provider->retrieveById($user->ID);
			}
			finally {
				$this->resolving = false;
			}
		}

		return $this->model;
	}

	protected function currentWPUser(): ?\WP_User {
		// Hàm pluggable chưa có trước hook "plugins_loaded".
		if (!function_exists('wp_get_current_user')) {
			return null;
		}

		$user = wp_get_current_user();
		return $user->exists() ? $user : null;
	}

	public function id(): ?int {
		return $this->currentWPUser()?->ID;
	}

	public function check(): bool {
		return $this->currentWPUser() !== null;
	}

	public function guest(): bool {
		return !$this->check();
	}

	/** Giống Laravel: chỉ báo có khi user đã được nạp, để nơi gọi biết user() không phát sinh truy vấn. */
	public function hasUser(): bool {
		return $this->check() && (!$this->provider || $this->model !== null);
	}

	/** @return $this */
	public function setUser($user) {
		wp_set_current_user($this->toWPUser($user)?->ID ?? 0);
		return $this;
	}

	/*
	 *
	 */

	/**
	 * Đăng nhập. Đi qua wp_signon() nên plugin bảo mật (2FA, chặn dò mật khẩu...) vẫn hoạt động.
	 */
	public function attempt(array $credentials = [], $remember = false): bool {
		return $this->attemptWhen($credentials, null, $remember);
	}

	/**
	 * Giống attempt(), nhưng chỉ đăng nhập khi mọi hàm trong $callbacks đều đồng ý. Mỗi hàm nhận (user, guard).
	 *
	 * @param array|callable|null $callbacks
	 */
	public function attemptWhen(array $credentials = [], $callbacks = null, $remember = false): bool {
		[$login, $password] = $this->credentials($credentials);

		$user = $this->withConditions($credentials, Arr::wrap($callbacks), fn() => wp_signon([
			'user_login'    => $login,
			// WordPress băm mật khẩu ở dạng đã thêm slash (giống $_POST) → phải so khớp cùng dạng với wp-login.php.
			'user_password' => wp_slash($password),
			'remember'      => (bool)$remember,
		]));

		if (is_wp_error($user)) {
			$this->lastError = $user;
			return false;
		}

		$this->lastError = null;
		wp_set_current_user($user->ID);
		return true;
	}

	/** Chỉ kiểm tra thông tin, không đăng nhập. */
	public function validate(array $credentials = []): bool {
		return $this->authenticate($credentials) !== null;
	}

	/** Giống validate() nhưng trả về user. */
	public function authenticate(array $credentials = []): ?\WP_User {
		[$login, $password] = $this->credentials($credentials);
		$user = $this->withConditions($credentials, [], fn() => wp_authenticate($login, wp_slash($password)));
		$this->lastError = is_wp_error($user) ? $user : null;
		return $user instanceof \WP_User ? $user : null;
	}

	/** Đăng nhập cho riêng request hiện tại, không gửi cookie. */
	public function once(array $credentials = []): bool {
		$user = $this->authenticate($credentials);
		if (!$user) {
			return false;
		}
		wp_set_current_user($user->ID);
		return true;
	}

	/** @param \WP_User|object|int $user */
	public function login($user, $remember = false): void {
		$user = $this->toWPUser($user) ?? throw new \InvalidArgumentException('WordPress user not found.');

		wp_set_current_user($user->ID);
		wp_set_auth_cookie($user->ID, (bool)$remember);
		do_action('wp_login', $user->user_login, $user);
	}

	public function loginUsingId($id, $remember = false): \WP_User|false {
		$user = $this->toWPUser($id);
		if (!$user) {
			return false;
		}
		$this->login($user, $remember);
		return $user;
	}

	public function onceUsingId($id): \WP_User|false {
		$user = $this->toWPUser($id);
		if (!$user) {
			return false;
		}
		wp_set_current_user($user->ID);
		return $user;
	}

	public function viaRemember(): bool {
		return false;
	}

	public function logout(): void {
		wp_logout();
	}

	/** Lý do thất bại của lần attempt() / validate() gần nhất. Không hiện chi tiết này cho khách. */
	public function lastError(): ?\WP_Error {
		return $this->lastError;
	}

	/*
	 *
	 */

	/** Nhận \WP_User, ID, UserModel (wpUser()) hoặc Eloquent model của bảng users. */
	protected function toWPUser($user): ?\WP_User {
		if ($user instanceof \WP_User) {
			return $user->exists() ? $user : null;
		}

		if (is_object($user)) {
			if (method_exists($user, 'wpUser')) {
				return $user->wpUser();
			}
			$user = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->ID ?? null);
		}

		return is_numeric($user) ? (get_userdata((int)$user) ?: null) : null;
	}

	/** @return array{0: string, 1: string} */
	protected function credentials(array $credentials): array {
		$login    = $credentials['login'] ?? $credentials['email'] ?? $credentials['name'] ?? '';
		$password = $credentials['password'] ?? '';
		return [is_string($login) ? $login : '', is_string($password) ? $password : ''];
	}

	/**
	 * Các điều kiện ngoài tên đăng nhập và mật khẩu, vd: ['user_status' => 0, fn($query) => ...].
	 */
	protected function conditions(array $credentials): array {
		$columns    = ['login' => 'user_login', 'email' => 'user_email', 'name' => 'user_login'];
		$conditions = [];
		$login      = null; // Khoá đã dùng làm tên đăng nhập, xem credentials().

		foreach (array_keys($columns) as $key) {
			if ($login === null && isset($credentials[$key])) {
				$login = $key;
			}
		}

		foreach ($credentials as $key => $value) {
			if ($key !== $login && !str_contains((string)$key, 'password')) {
				$conditions[is_int($key) ? $key : ($columns[$key] ?? $key)] = $value;
			}
		}

		return $conditions;
	}

	/**
	 * Chạy wp_signon() / wp_authenticate() kèm các điều kiện trong $credentials và $callbacks.
	 *
	 * Kiểm tra ở cuối filter "authenticate": lúc này mật khẩu đã đúng mà cookie đăng nhập chưa được gửi. Không đạt thì WordPress coi là
	 * đăng nhập thất bại (chạy "wp_login_failed") như khi sai mật khẩu.
	 */
	protected function withConditions(array $credentials, array $callbacks, \Closure $action) {
		$conditions = $this->conditions($credentials);

		if (!$conditions && !$callbacks) {
			return $action();
		}

		$check = function($user) use ($conditions, $callbacks) {
			if (!$user instanceof \WP_User || ($this->matchesConditions($user, $conditions) && $this->passesCallbacks($user, $callbacks))) {
				return $user;
			}
			return new \WP_Error('authentication_failed', 'These credentials do not match our records.');
		};

		add_filter('authenticate', $check, PHP_INT_MAX);

		try {
			return $action();
		}
		finally {
			remove_filter('authenticate', $check, PHP_INT_MAX);
		}
	}

	/** Giống EloquentUserProvider::retrieveByCredentials(): mảng → whereIn, Closure nhận query, còn lại → where. */
	protected function matchesConditions(\WP_User $user, array $conditions): bool {
		if (!$conditions) {
			return true;
		}

		$model = $this->provider && method_exists($this->provider, 'createModel') ? $this->provider->createModel() : new $this->userModel;
		$query = $model->newQuery()->whereKey($user->ID);

		foreach ($conditions as $column => $value) {
			if ($value instanceof \Closure) {
				$query->where($value); // Trong ngoặc riêng, để orWhere() của hàm không khớp sang tài khoản khác.
			}
			elseif (is_iterable($value)) {
				$query->whereIn($column, $value);
			}
			else {
				$query->where($column, $value);
			}
		}

		return $query->exists();
	}

	protected function passesCallbacks(\WP_User $user, array $callbacks): bool {
		$user = $callbacks && $this->provider ? $this->provider->retrieveById($user->ID) : $user;

		foreach ($callbacks as $callback) {
			if (!$callback($user, $this)) {
				return false;
			}
		}

		return true;
	}

}

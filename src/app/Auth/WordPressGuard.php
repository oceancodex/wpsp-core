<?php

namespace WPSPCORE\App\Auth;

use Illuminate\Contracts\Auth\StatefulGuard;

/**
 * Guard "wordpress": đăng nhập bằng tài khoản và cookie của WordPress, user() trả về \WP_User.
 *
 * Cùng hành vi với WPSPCORELITE\App\Auth\AuthManager của bản LITE, nên code viết cho Lite chạy được trên WPSPCORE.
 *
 *     // config/auth.php
 *     'guards' => ['wordpress' => ['driver' => 'wordpress']],
 *
 *     Auth::guard('wordpress')->attempt(['login' => $nameOrEmail, 'password' => $password], $remember);
 */
class WordPressGuard implements StatefulGuard {

	protected ?\WP_Error $lastError = null;

	/*
	 *
	 */

	public function user(): ?\WP_User {
		// Hàm pluggable chưa có trước hook "plugins_loaded".
		if (!function_exists('wp_get_current_user')) {
			return null;
		}

		$user = wp_get_current_user();
		return $user->exists() ? $user : null;
	}

	public function id(): ?int {
		return $this->user()?->ID;
	}

	public function check(): bool {
		return $this->user() !== null;
	}

	public function guest(): bool {
		return !$this->check();
	}

	public function hasUser(): bool {
		return $this->check();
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
		[$login, $password] = $this->credentials($credentials);

		$user = wp_signon([
			'user_login'    => $login,
			// WordPress băm mật khẩu ở dạng đã thêm slash (giống $_POST) → phải so khớp cùng dạng với wp-login.php.
			'user_password' => wp_slash($password),
			'remember'      => (bool)$remember,
		]);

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
		$user = wp_authenticate($login, wp_slash($password));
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

}

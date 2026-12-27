<?php

namespace WPSPCORE\App\Auth;

use WPSPCORE\App\Traits\TranslatableTrait;

/**
 * Đặt lại mật khẩu bằng cơ chế có sẵn của WordPress (key 1 lần, có hạn dùng), nhưng liên kết trỏ về trang của plugin.
 */
class PasswordBroker {

	use TranslatableTrait;

	/** @param \Closure $url fn(string $key, string $email): string */
	public function __construct(protected \Closure $url) {}

	/**
	 * Gửi email chứa liên kết. Nơi gọi không nên cho khách biết kết quả, để không lộ email nào có tài khoản.
	 */
	public function sendResetLink(string $email): bool {
		$user = get_user_by('email', $email);
		if (!$user) {
			return false;
		}

		$message = function($message, $key, $login, $data) {
			$site = wp_specialchars_decode(get_option('blogname'), ENT_QUOTES);

			return $this->trans('Hello :name,', ['name' => $data->display_name]) . "\n\n"
				. $this->trans('Someone has requested a password reset for your account at :site. If this was not you, ignore this email.', ['site' => $site]) . "\n\n"
				. $this->trans('Open this link to reset your password:') . "\n\n"
				. ($this->url)($key, $data->user_email) . "\n";
		};

		add_filter('retrieve_password_message', $message, 10, 4);
		try {
			return retrieve_password($user->user_login) === true;
		}
		finally {
			remove_filter('retrieve_password_message', $message, 10);
		}
	}

	/** Đặt mật khẩu mới. Sai email, sai key hoặc hết hạn đều trả false. */
	public function reset(string $email, string $key, string $password): bool {
		$user = get_user_by('email', $email);
		$user = $user ? check_password_reset_key($key, $user->user_login) : null;

		if (!$user instanceof \WP_User) {
			return false;
		}

		// Cùng dạng (đã thêm slash) với wp-login.php, xem AuthManager::attempt().
		reset_password($user, wp_slash($password));
		return true;
	}

}

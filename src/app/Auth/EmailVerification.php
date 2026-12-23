<?php

namespace WPSPCORE\App\Auth;

/**
 * Xác thực email cho user WordPress: liên kết có chữ ký và hạn dùng, trạng thái lưu trong user meta.
 *
 * Trạng thái gắn với đúng địa chỉ email: user đổi email thì phải xác thực lại.
 */
class EmailVerification {

	/** @param \Closure $url fn(int $id, string $hash, int $expires): string */
	public function __construct(protected string $prefix, protected \Closure $url, protected int $lifetime = 3600) {}

	public function isVerified(?\WP_User $user): bool {
		$meta = $user?->exists() ? get_user_meta($user->ID, $this->metaKey(), true) : null;
		return is_array($meta) && ($meta['email'] ?? null) === $user->user_email;
	}

	public function url(\WP_User $user): string {
		$expires = time() + $this->lifetime;
		return ($this->url)($user->ID, $this->sign($user, $expires), $expires);
	}

	public function send(\WP_User $user): bool {
		$site = wp_specialchars_decode(get_option('blogname'), ENT_QUOTES);

		return wp_mail(
			$user->user_email,
			sprintf('[%s] Xác thực địa chỉ email', $site),
			"Xin chào {$user->display_name},\n\n"
			. "Hãy mở liên kết sau để xác thực địa chỉ email của bạn:\n\n"
			. $this->url($user) . "\n\n"
			. 'Liên kết có hiệu lực trong ' . (int)ceil($this->lifetime / 60) . " phút. Nếu bạn không đăng ký tài khoản, hãy bỏ qua email này.\n"
		);
	}

	public function verify(\WP_User $user, string $hash, int $expires): bool {
		if ($expires < time() || !hash_equals($this->sign($user, $expires), $hash)) {
			return false;
		}

		update_user_meta($user->ID, $this->metaKey(), ['email' => $user->user_email, 'at' => time()]);
		return true;
	}

	protected function sign(\WP_User $user, int $expires): string {
		return hash_hmac('sha256', implode('|', [$this->prefix, $user->ID, $user->user_email, $expires]), wp_salt('auth'));
	}

	protected function metaKey(): string {
		return $this->prefix . '_email_verified';
	}

}

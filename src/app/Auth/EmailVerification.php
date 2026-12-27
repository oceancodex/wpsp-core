<?php

namespace WPSPCORE\App\Auth;

use WPSPCORE\App\Traits\TranslatableTrait;

/**
 * Xác thực email cho user WordPress: liên kết có chữ ký và hạn dùng, trạng thái lưu trong user meta.
 *
 * Trạng thái gắn với đúng địa chỉ email: user đổi email thì phải xác thực lại.
 */
class EmailVerification {

	use TranslatableTrait;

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
			"[$site] " . $this->trans('Verify your email address'),
			$this->trans('Hello :name,', ['name' => $user->display_name]) . "\n\n"
			. $this->trans('Open this link to verify your email address:') . "\n\n"
			. $this->url($user) . "\n\n"
			. $this->trans('The link expires in :minutes minutes. If you did not create an account, ignore this email.', ['minutes' => (int)ceil($this->lifetime / 60)]) . "\n"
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

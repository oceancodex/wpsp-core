<?php

namespace WPSPCORE\App\Auth;

/**
 * Token cho API dạng "Authorization: Bearer {userId}|{chuỗi ngẫu nhiên}". Mỗi user có 1 token.
 *
 * Database chỉ lưu hash (sha256) nên không đọc lại được token cũ, chỉ có thể tạo token mới.
 */
class ApiToken {

	public function __construct(protected string $prefix) {}

	/** Tạo token mới, token cũ mất hiệu lực. */
	public function issue(\WP_User $user): string {
		$secret = bin2hex(random_bytes(32));
		update_user_meta($user->ID, $this->metaKey(), hash('sha256', $secret));
		return $user->ID . '|' . $secret;
	}

	public function exists(\WP_User $user): bool {
		return (bool)get_user_meta($user->ID, $this->metaKey(), true);
	}

	public function revoke(\WP_User $user): void {
		delete_user_meta($user->ID, $this->metaKey());
	}

	public function find(?string $token): ?\WP_User {
		if (!$token || !preg_match('/^(\d+)\|([a-f0-9]{64})$/D', $token, $matches)) {
			return null;
		}

		$hash = get_user_meta((int)$matches[1], $this->metaKey(), true);

		if (!is_string($hash) || $hash === '' || !hash_equals($hash, hash('sha256', $matches[2]))) {
			return null;
		}

		return get_userdata((int)$matches[1]) ?: null;
	}

	protected function metaKey(): string {
		return $this->prefix . '_api_token';
	}

}

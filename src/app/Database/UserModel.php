<?php

namespace WPSPCORE\App\Database;

use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Model user dựa trên WP_User, dùng tên cột kiểu Laravel: id, login, name, email, password.
 *
 *     $user = UsersModel::create(['login' => 'an', 'email' => 'an@example.com', 'password' => '...']);
 *     $user->update(['name' => 'An']);
 *     $user->wpUser()->add_role('editor');
 *
 * Mật khẩu do WordPress băm, không bao giờ đọc ra được từ model.
 * Model không kiểm tra quyền: nơi gọi phải tự kiểm tra current_user_can().
 */
class UserModel implements \JsonSerializable {

	/** Cột của model => cột của WordPress. */
	protected const COLUMNS = [
		'login'    => 'user_login',
		'name'     => 'display_name',
		'email'    => 'user_email',
		'password' => 'user_pass',
		'role'     => 'role',
	];

	final public function __construct(protected \WP_User $user) {}

	public static function find($id): ?static {
		$user = is_numeric($id) ? get_userdata((int)$id) : false;
		return $user ? new static($user) : null;
	}

	public static function findOrFail($id): static {
		return static::find($id) ?? throw new ModelNotFoundException('User not found.');
	}

	public static function findByEmail(string $email): ?static {
		$user = get_user_by('email', $email);
		return $user ? new static($user) : null;
	}

	/** @throws \RuntimeException Khi WordPress từ chối (trùng tên đăng nhập, trùng email...). */
	public static function create(array $attributes): static {
		$data = static::mapColumns($attributes);
		$data['user_login'] ??= $data['display_name'] ?? '';

		if (($data['user_pass'] ?? '') === '') {
			throw new \InvalidArgumentException('Password is required.');
		}

		return static::findOrFail(static::check(wp_insert_user(wp_slash($data))));
	}

	/** @throws \RuntimeException */
	public function update(array $attributes): bool {
		$data = static::mapColumns($attributes);
		unset($data['user_login']); // WordPress không cho đổi tên đăng nhập.

		static::check(wp_update_user(wp_slash(['ID' => $this->user->ID] + $data)));
		$this->user = get_userdata($this->user->ID);
		return true;
	}

	/**
	 * $reassign: ID user nhận lại bài viết. Bỏ trống thì WordPress xóa luôn bài viết của user này.
	 */
	public function delete(?int $reassign = null): bool {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		return wp_delete_user($this->user->ID, $reassign);
	}

	/*
	 *
	 */

	public function wpUser(): \WP_User {
		return $this->user;
	}

	public function toArray(): array {
		return [
			'id'    => $this->user->ID,
			'login' => $this->user->user_login,
			'name'  => $this->user->display_name,
			'email' => $this->user->user_email,
			'roles' => array_values($this->user->roles),
		];
	}

	public function jsonSerialize(): array {
		return $this->toArray();
	}

	public function __get(string $key) {
		return $this->toArray()[$key] ?? null;
	}

	public function __isset(string $key): bool {
		return isset($this->toArray()[$key]);
	}

	/*
	 *
	 */

	protected static function mapColumns(array $attributes): array {
		$data = [];
		foreach (static::COLUMNS as $from => $to) {
			if (isset($attributes[$from]) && is_scalar($attributes[$from])) {
				$data[$to] = (string)$attributes[$from];
			}
		}
		return $data;
	}

	protected static function check($result): int {
		if (is_wp_error($result)) {
			throw new \RuntimeException(wp_strip_all_tags($result->get_error_message()));
		}
		return (int)$result;
	}

}

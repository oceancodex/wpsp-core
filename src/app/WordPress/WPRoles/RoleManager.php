<?php

namespace WPSPCORE\App\WordPress\WPRoles;

use WPSPCORE\App\Traits\TranslatableTrait;

/**
 * Quản lý vai trò và quyền (capability) do người dùng tạo trong giao diện của plugin.
 *
 * Những gì được tạo ở đây được ghi lại trong 1 option, và chỉ những mục đó mới xóa được:
 * vai trò / quyền của WordPress, của plugin khác hoặc khai báo bằng code (routes/WPRoles.php) luôn được giữ nguyên.
 *
 * Class không kiểm tra quyền của người gọi: nơi gọi phải tự kiểm tra manage_options + nonce.
 */
class RoleManager {

	use TranslatableTrait;

	public function __construct(protected string $prefix) {}

	/*
	 * Vai trò.
	 */

	/** @return array<array{id: string, name: string, display_name: string, users: int, custom: bool}> */
	public function roles(): array {
		$counts = count_users()['avail_roles'] ?? [];
		$custom = $this->store()['roles'];
		$roles  = [];

		foreach (wp_roles()->roles as $slug => $role) {
			$roles[] = [
				'id'           => (string)$slug,
				'name'         => (string)$slug,
				'display_name' => translate_user_role($role['name'] ?? $slug),
				'users'        => (int)($counts[$slug] ?? 0),
				'custom'       => in_array((string)$slug, $custom, true),
			];
		}

		return $roles;
	}

	/** @throws \InvalidArgumentException */
	public function createRole(string $slug, string $displayName): void {
		$this->assertSlug($slug);

		if (wp_roles()->is_role($slug)) {
			throw new \InvalidArgumentException($this->trans('The role ":name" already exists.', ['name' => $slug]));
		}

		if (!add_role($slug, $displayName, ['read' => true])) {
			throw new \InvalidArgumentException($this->trans('The role ":name" could not be created.', ['name' => $slug]));
		}

		$this->remember('roles', $slug);
	}

	/** @throws \InvalidArgumentException */
	public function deleteRole(string $slug): void {
		if (!in_array($slug, $this->store()['roles'], true)) {
			throw new \InvalidArgumentException($this->trans('Only roles created here can be deleted, not ":name".', ['name' => $slug]));
		}

		if ($slug === get_option('default_role')) {
			throw new \InvalidArgumentException($this->trans('":name" is the default role of new members.', ['name' => $slug]));
		}

		// Xóa vai trò đang có người dùng sẽ làm họ mất hết quyền.
		if (get_users(['role' => $slug, 'number' => 1, 'fields' => 'ID'])) {
			throw new \InvalidArgumentException($this->trans('The role ":name" still has users. Move them to another role first.', ['name' => $slug]));
		}

		remove_role($slug);
		$this->forget('roles', $slug);
	}

	/*
	 * Quyền.
	 */

	/** @return array<array{id: string, name: string, roles: string, custom: bool}> */
	public function capabilities(): array {
		$custom = $this->store()['capabilities'];
		$found  = array_fill_keys($custom, []);

		foreach (wp_roles()->roles as $slug => $role) {
			foreach (array_filter((array)($role['capabilities'] ?? [])) as $capability => $granted) {
				$found[$capability][] = $slug;
			}
		}

		$capabilities = [];
		foreach ($found as $capability => $roles) {
			$capabilities[] = [
				'id'     => (string)$capability,
				'name'   => (string)$capability,
				'roles'  => implode(', ', $roles),
				'custom' => in_array((string)$capability, $custom, true),
			];
		}

		return $capabilities;
	}

	/**
	 * Tạo quyền mới và cấp cho 1 vai trò. Không nhận quyền đã có, để không thể dùng form này
	 * cấp quyền lõi (vd: manage_options) cho vai trò khác.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function createCapability(string $capability, string $role): void {
		$this->assertSlug($capability);

		if (in_array($capability, array_column($this->capabilities(), 'name'), true) || wp_roles()->is_role($capability)) {
			throw new \InvalidArgumentException($this->trans('The capability ":name" already exists.', ['name' => $capability]));
		}

		$object = get_role($role);
		if (!$object) {
			throw new \InvalidArgumentException($this->trans('The role ":name" does not exist.', ['name' => $role]));
		}

		$object->add_cap($capability);
		$this->remember('capabilities', $capability);
	}

	/** @throws \InvalidArgumentException */
	public function deleteCapability(string $capability): void {
		if (!in_array($capability, $this->store()['capabilities'], true)) {
			throw new \InvalidArgumentException($this->trans('Only capabilities created here can be deleted, not ":name".', ['name' => $capability]));
		}

		foreach (array_keys(wp_roles()->roles) as $slug) {
			$role = get_role((string)$slug);
			if ($role && array_key_exists($capability, $role->capabilities)) {
				$role->remove_cap($capability);
			}
		}

		$this->forget('capabilities', $capability);
	}

	/*
	 *
	 */

	protected function assertSlug(string $slug): void {
		if (!preg_match('/^[a-z][a-z0-9_-]{1,59}$/D', $slug)) {
			throw new \InvalidArgumentException($this->trans('The name must have 2-60 characters: lowercase letters, numbers, "_" or "-", starting with a letter.'));
		}
	}

	/** @return array{roles: string[], capabilities: string[]} */
	protected function store(): array {
		$store = get_option($this->prefix . '_custom_roles');
		$store = is_array($store) ? $store : [];
		return ['roles' => (array)($store['roles'] ?? []), 'capabilities' => (array)($store['capabilities'] ?? [])];
	}

	protected function remember(string $type, string $slug): void {
		$store          = $this->store();
		$store[$type][] = $slug;
		$store[$type]   = array_values(array_unique($store[$type]));
		update_option($this->prefix . '_custom_roles', $store, false);
	}

	protected function forget(string $type, string $slug): void {
		$store        = $this->store();
		$store[$type] = array_values(array_diff($store[$type], [$slug]));
		update_option($this->prefix . '_custom_roles', $store, false);
	}

}

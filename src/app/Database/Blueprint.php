<?php

namespace WPSPCORE\App\Database;

/**
 * Tên index Laravel tự đặt gồm cả tiền tố bảng (vd: "wp_wpsp_"), nên migration của package có thể vượt giới hạn 64 ký tự
 * của MySQL / MariaDB và không chạy được (vd: Laravel Pulse). Tên quá dài được rút gọn; tên vừa đủ thì giữ nguyên.
 */
class Blueprint extends \Illuminate\Database\Schema\Blueprint {

	protected const MAX_NAME_LENGTH = 64;

	protected function createIndexName($type, array $columns) {
		$name = parent::createIndexName($type, $columns);

		if (
			strlen($name) <= self::MAX_NAME_LENGTH
			|| !in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)
		) {
			return $name;
		}

		// Cùng bảng và cột luôn ra cùng một tên, nên dropIndex(['cột']) vẫn tìm đúng index.
		return substr($name, 0, self::MAX_NAME_LENGTH - 9) . '_' . substr(md5($name), 0, 8);
	}

}
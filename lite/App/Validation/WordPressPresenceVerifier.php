<?php

namespace WPSPCORELITE\App\Validation;

use Illuminate\Validation\DatabasePresenceVerifier;

/**
 * Rule unique / exists của bản LITE hỏi database qua $wpdb: tên bảng viết không có prefix của WordPress,
 * và thấy được dữ liệu WordPress đang ghi dở trong transaction. Rule chỉ định connection hoặc dùng where() → theo Laravel.
 */
class WordPressPresenceVerifier extends DatabasePresenceVerifier {

	public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = []) {
		if ($this->connection || $extra) {
			return parent::getCount($collection, $column, $value, $excludeId, $idColumn, $extra);
		}

		$where = '';
		if ($excludeId !== null && $excludeId !== 'NULL') {
			$where = $GLOBALS['wpdb']->prepare(' AND %i <> %s', $idColumn ?: 'id', $excludeId);
		}

		return $this->count($collection, $column, [$value], 'COUNT(*)', $where);
	}

	public function getMultiCount($collection, $column, array $values, array $extra = []) {
		if ($this->connection || $extra || !$values) {
			return parent::getMultiCount($collection, $column, $values, $extra);
		}

		return $this->count($collection, $column, array_values($values), 'COUNT(DISTINCT %i)', '', [$column]);
	}

	protected function count(string $table, string $column, array $values, string $select, string $where, array $arguments = []): int {
		global $wpdb;

		// Bảng lõi dùng $wpdb->users... (đúng cả multisite), bảng khác tự thêm prefix.
		$name = in_array($table, $wpdb->tables('all', false), true)
			? $wpdb->{$table}
			: (str_starts_with($table, $wpdb->prefix) ? $table : $wpdb->prefix . $table);

		$count = $wpdb->get_var($wpdb->prepare(
			'SELECT ' . $select . ' FROM %i WHERE %i IN (' . implode(', ', array_fill(0, count($values), '%s')) . ')',
			...[...$arguments, $name, $column, ...$values]
		) . $where);

		// Truy vấn lỗi (sai tên bảng / cột) phải báo ra, không được coi là "chưa tồn tại".
		if ($count === null) {
			throw new \RuntimeException('Validation query failed: ' . $wpdb->last_error);
		}

		return (int)$count;
	}

}

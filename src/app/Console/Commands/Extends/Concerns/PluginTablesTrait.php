<?php

namespace WPSPCORE\App\Console\Commands\Extends\Concerns;

/**
 * Lọc bảng của riêng plugin trong database dùng chung với WordPress và các plugin khác.
 */
trait PluginTablesTrait {

	/**
	 * Tên (đầy đủ tiền tố) các bảng thuộc plugin của connection.
	 *
	 * @param \Illuminate\Database\Connection $connection
	 */
	protected function getPluginTables($connection): array {
		$prefix = $connection->getTablePrefix();
		$tables = $this->filterByDatabaseAndPrefix($connection, $connection->getSchemaBuilder()->getTables());

		return $this->rejectTablesOfOtherPlugins($tables, $prefix);
	}

	/**
	 * Lọc nghiêm ngặt theo database hiện tại + prefix, trả về danh sách tên.
	 *
	 * @param \Illuminate\Database\Connection $connection
	 */
	protected function filterByDatabaseAndPrefix($connection, array $items): array {
		$prefix              = $connection->getTablePrefix();
		$currentDatabaseName = $connection->getDatabaseName();

		return collect($items)
			->filter(function($table) use ($currentDatabaseName, $prefix) {
				// Một số driver trả về object chứa thông tin 'schema' hoặc 'database'
				// Ta kiểm tra nếu có trường 'schema'/'database' thì phải khớp với database hiện tại
				$belongsToCurrentDb = true;

				if (isset($table['schema']) && $table['schema'] !== $currentDatabaseName) {
					$belongsToCurrentDb = false;
				}
				elseif (isset($table['database']) && $table['database'] !== $currentDatabaseName) {
					$belongsToCurrentDb = false;
				}

				return $belongsToCurrentDb && str_starts_with($table['name'], $prefix);
			})
			->pluck('name')
			->all();
	}

	/**
	 * Bỏ qua bảng của plugin khác có tiền tố dài hơn, vd: wp_wpsp_ và wp_wpsp_zb_.
	 * Nhận biết plugin khác qua bảng "{tiền tố}migrations" của nó.
	 */
	protected function rejectTablesOfOtherPlugins(array $tables, string $prefix, ?array $allTables = null): array {
		$migrations    = config('database.migrations.table', 'migrations');
		$otherPrefixes = [];

		foreach ($allTables ?? $tables as $table) {
			if (str_ends_with($table, '_' . $migrations)) {
				$other = substr($table, 0, -strlen($migrations));

				if (strlen($other) > strlen($prefix)) {
					$otherPrefixes[] = $other;
				}
			}
		}

		return array_values(array_filter($tables, function($table) use ($otherPrefixes) {
			foreach ($otherPrefixes as $other) {
				if (str_starts_with($table, $other)) {
					return false;
				}
			}

			return true;
		}));
	}

}

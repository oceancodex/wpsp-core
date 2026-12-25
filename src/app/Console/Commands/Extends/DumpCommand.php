<?php

namespace WPSPCORE\App\Console\Commands\Extends;

use Illuminate\Database\Connection;
use Illuminate\Database\Console\DumpCommand as Command;
use Illuminate\Database\MySqlConnection;
use Symfony\Component\Process\Process;
use WPSPCORE\App\Console\Commands\Extends\Concerns\PluginTablesTrait;

/**
 * schema:dump mặc định xuất MỌI bảng trong database kèm "DROP TABLE IF EXISTS".
 * Plugin dùng chung database với WordPress → lần "migrate" / "migrate:fresh" sau đó nạp file này
 * sẽ xoá luôn wp_posts, wp_users... Vì vậy chỉ xuất bảng (và view) của riêng plugin.
 */
class DumpCommand extends Command {

	use PluginTablesTrait;

	protected $description = 'Dump the schema of the tables with a specific prefix. [WPSP]';

	/**
	 * Create a schema state instance for the given connection.
	 */
	protected function schemaState(Connection $connection) {
		// MariaDbConnection kế thừa MySqlConnection. Driver khác không dùng chung database với WordPress.
		if (!$connection instanceof MySqlConnection) {
			return parent::schemaState($connection);
		}

		$names = $this->getDumpableNames($connection);

		// Cùng các bước với parent, chỉ thay cách tạo tiến trình để giới hạn danh sách bảng.
		$limited = $connection->getSchemaState(null, function($command, ...$arguments) use ($names) {
			return Process::fromShellCommandline($this->limitDumpCommand($command, $names), ...$arguments)->setTimeout(null);
		});

		$migrations = config('database.migrations', 'migrations');
		$migrations = is_array($migrations) ? ($migrations['table'] ?? 'migrations') : $migrations;

		return $limited
			->withMigrationTable($this->option('without-migration-data') ? null : $migrations)
			->handleOutputUsing(function($type, $buffer) {
				$this->output->write($buffer);
			});
	}

	/**
	 * Tên bảng và view được phép xuất.
	 */
	protected function getDumpableNames(Connection $connection): array {
		$prefix = $connection->getTablePrefix();
		$tables = $this->getPluginTables($connection);

		// Không có bảng nào thì mysqldump sẽ hiểu là "xuất tất cả" → phải dừng.
		if (!$tables) {
			throw new \RuntimeException('No tables with the prefix [' . $prefix . '] were found. Please run "migrate" first.');
		}

		// Connection chứa bảng gốc của WordPress (vd: "wp", hoặc không đặt tiền tố) → không cho xuất.
		foreach ($tables as $table) {
			if (!str_ends_with($table, 'postmeta')) continue;

			$wpPrefix = substr($table, 0, -strlen('postmeta'));

			if (array_diff([$wpPrefix . 'options', $wpPrefix . 'posts'], $tables)) continue;

			throw new \RuntimeException('The connection [' . $connection->getName() . '] contains WordPress core tables. Loading its schema dump would drop them, so it cannot be dumped.');
		}

		$views     = $this->filterByDatabaseAndPrefix($connection, $connection->getSchemaBuilder()->getViews());
		$allTables = $this->filterByDatabaseAndPrefix($connection, $connection->getSchemaBuilder()->getTables());

		return array_merge($tables, $this->rejectTablesOfOtherPlugins($views, $prefix, $allTables));
	}

	/**
	 * Thêm danh sách bảng vào lệnh xuất cấu trúc (lệnh xuất dữ liệu bảng migrations giữ nguyên).
	 */
	protected function limitDumpCommand(string $command, array $names): string {
		if (!str_contains($command, '--no-data')) {
			return $command;
		}

		$database = '"${:LARAVEL_LOAD_DATABASE}"';

		if (!str_contains($command, $database)) {
			throw new \RuntimeException('Unable to limit the schema dump to the tables of this plugin.');
		}

		// Bỏ --routines: thủ tục/hàm là của cả database, không thuộc riêng plugin.
		return str_replace(
			[$database, ' --routines'],
			[$database . ' "' . implode('" "', $names) . '"', ''],
			$command
		);
	}

}

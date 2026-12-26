<?php

namespace WPSPCORE\App\Console\Commands\Extends;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Console\Migrations\MigrateCommand as Command;
use Illuminate\Database\Events\SchemaLoaded;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\MySqlConnection;

/**
 * Laravel nạp file của schema:dump bằng lệnh "mysql" và giữ nguyên tên bảng trong file.
 * Plugin phát hành thì khác: máy chủ của khách thường không có lệnh đó, và tiền tố bảng có thể khác "wp_".
 * Vì vậy nạp qua PDO và đổi tiền tố trong file sang tiền tố của site đang chạy.
 */
class MigrateCommand extends Command {

	public function __construct(Migrator $migrator, Dispatcher $dispatcher) {
		parent::__construct($migrator, $dispatcher);
	}

	protected function loadSchemaState() {
		$connection = $this->migrator->resolveConnection($this->option('database'));

		// MariaDbConnection kế thừa MySqlConnection. Driver khác: giữ cách của Laravel.
		if (!$connection instanceof MySqlConnection || !is_file($path = $this->schemaPath($connection))) {
			parent::loadSchemaState();
			return;
		}

		$this->components->info('Loading stored database schemas.');

		$this->components->task($path, function() use ($connection, $path) {
			$statements = $this->schemaStatements(file_get_contents($path), $connection->getTablePrefix());

			// File tạo lại bảng migrations nên phải xoá bảng đang có trước.
			$this->migrator->deleteRepository();

			foreach ($statements as $statement) {
				$connection->unprepared($statement);
			}
		});

		$this->newLine();

		$this->dispatcher->dispatch(new SchemaLoaded($connection, $path));
	}

	/**
	 * Tách file mysqldump thành từng câu lệnh, đã đổi tiền tố bảng.
	 */
	protected function schemaStatements(string $sql, string $prefix): array {
		$migrations = config('database.migrations.table', 'migrations');

		// Tiền tố lúc xuất file: lấy từ tên bảng migrations, bảng này luôn có trong file.
		if (!preg_match('/CREATE TABLE `([^`]*)' . preg_quote($migrations, '/') . '`/', $sql, $match)) {
			throw new \RuntimeException('Unable to detect the table prefix of the schema file.');
		}

		if ($match[1] !== $prefix) {
			$sql = $match[1] === ''
				? throw new \RuntimeException('The schema file was dumped without a table prefix.')
				: str_replace('`' . $match[1], '`' . $prefix, $sql); // Bảng, index và khoá ngoại đều nằm trong dấu `.
		}

		// mysqldump kết thúc mỗi câu lệnh bằng ";" ở cuối dòng; xuống dòng trong dữ liệu được ghi là \n.
		$statements = preg_split('/;\s*$/m', $sql);

		// Bỏ dòng "/*M!999999\- enable the sandbox mode */" của MariaDB: chỉ client dòng lệnh hiểu.
		$statements = preg_replace('/^\s*\/\*M?!999999.*?\*\/\s*/s', '', $statements);

		return array_values(array_filter(array_map('trim', $statements)));
	}

}

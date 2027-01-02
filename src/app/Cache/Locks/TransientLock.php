<?php

namespace WPSPCORE\App\Cache\Locks;

use Illuminate\Cache\Lock;

/**
 * Database lock on the options table, mirror of Illuminate\Cache\DatabaseLock.
 *
 * - Row: option_name = "{prefix}lock_{name}", option_value = "{owner}|{expiresAt}", autoload = no.
 * - Acquire: "INSERT IGNORE" (option_name is a UNIQUE key), so only one process can create the row.
 *   add_option() is NOT used because it runs "INSERT ... ON DUPLICATE KEY UPDATE", which is not exclusive.
 * - An expired row is taken over with a compare-and-delete.
 * - Like Laravel, seconds = 0 uses a default timeout (86400s) so a crashed process can't hold it forever,
 *   and a lottery occasionally prunes expired lock rows.
 */
class TransientLock extends Lock {

	protected string $table;
	protected string $keyPrefix;
	protected array  $lottery;
	protected int    $defaultTimeoutInSeconds;

	public function __construct(
		string $table,
		string $keyPrefix,
		$name,
		$seconds,
		$owner = null,
		array $lottery = [2, 100],
		int $defaultTimeoutInSeconds = 86400
	) {
		parent::__construct($name, $seconds, $owner);

		$this->table                   = $table;
		$this->keyPrefix               = $keyPrefix;
		$this->lottery                 = $lottery;
		$this->defaultTimeoutInSeconds = $defaultTimeoutInSeconds;
	}

	public function acquire(): bool {
		$acquired = $this->insert();

		if (!$acquired) {
			$current = $this->readRaw();

			if ($current !== null) {
				[, $expiresAt] = $this->parse($current);

				if ($expiresAt <= time()) {
					global $wpdb;

					$this->runQuery($wpdb->prepare(
						"DELETE FROM {$this->table} WHERE option_name = %s AND option_value = %s",
						$this->key(),
						$current
					));

					$acquired = $this->insert();
				}
			}
		}

		if (count($this->lottery) === 2 && random_int(1, (int) $this->lottery[1]) <= (int) $this->lottery[0]) {
			$this->pruneExpiredLocks();
		}

		return $acquired;
	}

	public function release(): bool {
		global $wpdb;

		// Phải thử lại: không xoá được thì khoá còn nằm đó tới khi hết hạn, các request khác phải chờ.
		return $this->runQuery($wpdb->prepare(
			"DELETE FROM {$this->table} WHERE option_name = %s AND option_value LIKE %s",
			$this->key(),
			$wpdb->esc_like($this->owner . '|') . '%'
		), 10) > 0;
	}

	public function forceRelease(): void {
		global $wpdb;

		$this->runQuery($wpdb->prepare(
			"DELETE FROM {$this->table} WHERE option_name = %s",
			$this->key()
		), 10);
	}

	protected function getCurrentOwner(): ?string {
		$current = $this->readRaw();

		if ($current === null) {
			return null;
		}

		[$owner, $expiresAt] = $this->parse($current);

		return $expiresAt <= time() ? null : $owner;
	}

	/**
	 * Delete every expired lock row of this prefix.
	 */
	public function pruneExpiredLocks(): void {
		global $wpdb;

		$this->runQuery($wpdb->prepare(
			"DELETE FROM {$this->table} WHERE option_name LIKE %s AND CAST(SUBSTRING_INDEX(option_value, '|', -1) AS UNSIGNED) BETWEEN 1 AND %d",
			$wpdb->esc_like($this->keyPrefix) . '%',
			time()
		));
	}

	/*
	 *
	 */

	protected function insert(): bool {
		global $wpdb;

		$expiresAt = time() + ($this->seconds > 0 ? $this->seconds : $this->defaultTimeoutInSeconds);

		return $this->runQuery($wpdb->prepare(
			"INSERT IGNORE INTO {$this->table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			$this->key(),
			$this->owner . '|' . $expiresAt
		)) === 1;
	}

	/**
	 * Chạy câu lệnh, trả về số dòng thay đổi.
	 *
	 * Nhiều request giành cùng một khoá thì MySQL có thể huỷ bớt câu lệnh (deadlock). Khi lấy khoá, đó chỉ là chưa lấy được,
	 * block() sẽ thử lại, nên không để WordPress in lỗi ra trang hay ghi vào debug.log.
	 */
	protected function runQuery(string $query, int $attempts = 1): int {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors(true);

		do {
			$wpdb->query($query);
			$retry = --$attempts > 0 && $wpdb->last_error && $this->causedByConcurrency($wpdb->last_error);
			if ($retry) {
				usleep(random_int(1000, 10000));
			}
		} while ($retry);

		$wpdb->suppress_errors($suppressed);

		// Lỗi khác (mất bảng, hết quyền ghi...) vẫn báo như bình thường.
		if ($wpdb->last_error && !$this->causedByConcurrency($wpdb->last_error)) {
			$wpdb->print_error($wpdb->last_error);
		}

		return $wpdb->last_error ? 0 : (int) $wpdb->rows_affected;
	}

	/**
	 * Lỗi do các request tranh nhau cùng một dòng, giống ConcurrencyErrorDetector của Laravel.
	 */
	protected function causedByConcurrency(string $error): bool {
		return (bool) preg_match('/deadlock|lock wait timeout|record has changed since last read/i', $error);
	}

	protected function readRaw(): ?string {
		global $wpdb;

		$value = $wpdb->get_var($wpdb->prepare(
			"SELECT option_value FROM {$this->table} WHERE option_name = %s LIMIT 1",
			$this->key()
		));

		return $value === null ? null : (string) $value;
	}

	protected function parse(string $raw): array {
		$pos = strrpos($raw, '|');

		if ($pos === false) {
			return [$raw, 0];
		}

		return [substr($raw, 0, $pos), (int) substr($raw, $pos + 1)];
	}

	protected function key(): string {
		$key = $this->keyPrefix . $this->name;

		// option_name is VARCHAR(191).
		return strlen($key) > 191 ? $this->keyPrefix . sha1($this->name) : $key;
	}

}

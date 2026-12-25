<?php

namespace WPSPCORE\App\Cache\Stores;

use Illuminate\Cache\RedisStore as IlluminateRedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisClusterConnection;
use Illuminate\Redis\Connections\PredisConnection;
use RuntimeException;

/**
 * RedisStore của Laravel xóa cache bằng FLUSHDB, tức xóa sạch cả database Redis: cache của plugin khác,
 * queue và session nằm chung database đều mất.\
 * Bản này chỉ xóa các key mang prefix của chính plugin.
 */
class RedisStore extends IlluminateRedisStore {

	protected const SCAN_COUNT = 1000;

	public function flush() {
		$this->deleteByPrefix($this->connection());

		return true;
	}

	public function flushLocks(): bool {
		if (!$this->hasSeparateLockStore()) {
			throw new RuntimeException('Flushing locks is only supported when the lock store is separate from the cache store.');
		}

		$this->deleteByPrefix($this->lockConnection());

		return true;
	}

	/*
	 *
	 */

	protected function deleteByPrefix($connection): void {
		$connectionPrefix = match (true) {
			$connection instanceof PhpRedisConnection => (string)$connection->_prefix(''),
			$connection instanceof PredisConnection   => (string)($connection->getOptions()->prefix?->getPrefix() ?? ''),
			default                                   => '',
		};

		// Không có prefix nào thì không phân biệt được key của ai: giữ cách làm của Laravel.
		if ($connectionPrefix . $this->getPrefix() === '') {
			$connection->flushdb();
			return;
		}

		// phpredis tự thêm prefix của kết nối vào pattern khi bật SCAN_PREFIX.
		$scanPrefix = $connection instanceof PhpRedisConnection
			&& defined('Redis::SCAN_PREFIX')
			&& $connection->client()->getOption(\Redis::OPT_SCAN) === \Redis::SCAN_PREFIX;

		$match = addcslashes(($scanPrefix ? '' : $connectionPrefix) . $this->getPrefix(), '*?[]\\') . '*';

		// SCAN của Predis Cluster phải chạy trên từng node.
		$cluster = $connection instanceof PredisClusterConnection;

		foreach ($cluster ? $connection->client() : [$connection] as $node) {
			foreach ($this->scanKeys($node, $match) as $keys) {
				// SCAN trả key đầy đủ, còn DEL tự thêm prefix của kết nối.
				$keys = array_map(fn($key) => substr($key, strlen($connectionPrefix)), $keys);

				foreach ($cluster ? array_chunk($keys, 1) : [$keys] as $chunk) {
					$connection->del(...$chunk);
				}
			}
		}
	}

	/** @return iterable<string[]> */
	protected function scanKeys($node, string $match): iterable {
		$start = $node instanceof PhpRedisConnection && version_compare(phpversion('redis'), '6.1.0', '>=') ? null : '0';

		$cursor = $start;
		do {
			$result = $node->scan($cursor, ['match' => $match, 'count' => static::SCAN_COUNT]);

			if (!is_array($result) || !is_array($result[1] ?? null)) {
				break;
			}

			[$cursor, $keys] = $result;

			if ($keys) {
				yield array_values(array_unique($keys));
			}
		}
		while ((string)$cursor !== (string)$start && (string)$cursor !== '0');
	}

}

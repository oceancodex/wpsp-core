<?php

namespace WPSPCORE\App\Database;

/**
 * Model lưu dữ liệu trong 1 option của WordPress: không cần bảng riêng, không cần migration, không cần Illuminate.
 *
 *     class SettingsModel extends OptionModel {
 *         protected static string $option   = 'wpsp_lite_settings';
 *         protected static array  $fillable = ['key', 'value'];
 *     }
 *
 *     SettingsModel::create(['key' => 'a', 'value' => 1]);
 *     SettingsModel::query()->where('key', 'a')->first()?->update(['value' => 2]);
 *
 * Hợp với dữ liệu nhỏ (cấu hình, danh mục, vài trăm bản ghi): mỗi lần ghi là ghi lại cả option,
 * và 2 request ghi cùng lúc thì lần ghi sau thắng. Dữ liệu lớn hãy dùng bảng riêng với $wpdb.
 *
 * @property int $id
 */
abstract class OptionModel implements \ArrayAccess, \JsonSerializable {

	/** Tên option chứa dữ liệu. */
	protected static string $option = '';

	/** Các cột được phép ghi. */
	protected static array $fillable = [];

	/** Giữ tối đa bao nhiêu bản ghi mới nhất, 0 = không giới hạn. */
	protected static int $maxRows = 0;

	protected array $attributes = [];

	final public function __construct(array $attributes = []) {
		$this->fill($attributes);
	}

	/*
	 * Truy vấn.
	 */

	public static function query(): OptionQuery {
		return new OptionQuery(static::class);
	}

	/** @return static[] */
	public static function all(): array {
		return static::query()->get();
	}

	public static function where(string $column, ...$arguments): OptionQuery {
		return static::query()->where($column, ...$arguments);
	}

	public static function find($id): ?static {
		return static::query()->find($id);
	}

	public static function findOrFail($id): static {
		return static::query()->findOrFail($id);
	}

	public static function create(array $attributes): static {
		$model = new static($attributes);
		$model->save();
		return $model;
	}

	public static function updateOrCreate(array $match, array $values = []): static {
		return static::query()->updateOrCreate($match, $values);
	}

	/*
	 * Ghi.
	 */

	public function fill(array $attributes): static {
		foreach (array_intersect_key($attributes, array_flip(static::$fillable)) as $key => $value) {
			$this->attributes[$key] = $value;
		}
		return $this;
	}

	public function update(array $attributes): bool {
		return $this->fill($attributes)->save();
	}

	public function save(): bool {
		$store = static::store();
		$now   = gmdate('Y-m-d H:i:s');

		if (empty($this->attributes['id'])) {
			$this->attributes['id']         = ++$store['last_id'];
			$this->attributes['created_at'] = $now;
		}

		$this->attributes['updated_at'] = $now;
		$store['rows'][$this->attributes['id']] = $this->attributes;

		if (static::$maxRows > 0) {
			$store['rows'] = array_slice($store['rows'], -static::$maxRows, null, true);
		}

		return static::persist($store);
	}

	public function delete(): bool {
		return !empty($this->attributes['id']) && static::deleteIds([$this->attributes['id']]) > 0;
	}

	public static function deleteIds(array $ids): int {
		$store   = static::store();
		$before  = count($store['rows']);
		$store['rows'] = array_diff_key($store['rows'], array_flip(array_map('intval', $ids)));
		$deleted = $before - count($store['rows']);

		return $deleted && static::persist($store) ? $deleted : 0;
	}

	/*
	 * Lưu trữ.
	 */

	/** Tên option chứa dữ liệu, dùng khi cần dọn dữ liệu của plugin (xem BaseDeactivation). */
	public static function optionName(): string {
		return static::$option;
	}

	public static function rows(): array {
		return array_values(static::store()['rows']);
	}

	public static function newFromRow(array $row): static {
		$model = new static();
		$model->attributes = $row;
		return $model;
	}

	/** @return array{last_id: int, rows: array<int, array>} */
	protected static function store(): array {
		if (static::$option === '') {
			throw new \LogicException(static::class . ' must define static $option.');
		}

		$store = get_option(static::$option);

		return is_array($store) && isset($store['last_id'], $store['rows']) && is_array($store['rows'])
			? $store
			: ['last_id' => 0, 'rows' => []];
	}

	protected static function persist(array $store): bool {
		// update_option() trả false cả khi dữ liệu không đổi → đọc lại để biết đã lưu đúng hay chưa.
		return update_option(static::$option, $store, false) || get_option(static::$option) == $store;
	}

	/*
	 *
	 */

	public function toArray(): array {
		return $this->attributes;
	}

	public function jsonSerialize(): array {
		return $this->toArray();
	}

	public function __get(string $key) {
		return $this->attributes[$key] ?? null;
	}

	public function __set(string $key, $value) {
		$this->fill([$key => $value]);
	}

	public function __isset(string $key): bool {
		return isset($this->attributes[$key]);
	}

	public function offsetExists(mixed $offset): bool {
		return isset($this->attributes[$offset]);
	}

	public function offsetGet(mixed $offset): mixed {
		return $this->attributes[$offset] ?? null;
	}

	public function offsetSet(mixed $offset, mixed $value): void {
		$this->fill([(string)$offset => $value]);
	}

	public function offsetUnset(mixed $offset): void {
		unset($this->attributes[$offset]);
	}

}

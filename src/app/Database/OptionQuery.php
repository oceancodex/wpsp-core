<?php

namespace WPSPCORE\App\Database;

use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Truy vấn các bản ghi của OptionModel, cú pháp giống query builder của Laravel.
 * Lọc và sắp xếp trong bộ nhớ, xem giới hạn ở OptionModel.
 */
class OptionQuery {

	/** @var callable[] */
	protected array   $filters = [];
	protected ?string $orderBy = null;
	protected bool    $desc    = false;
	protected int     $skip    = 0;
	protected ?int    $take    = null;

	/** @param class-string<OptionModel> $model */
	public function __construct(protected string $model) {}

	/** where('key', 'settings'), where('id', '>', 5), where('key', 'like', '%abc%') */
	public function where(string $column, $operator, $value = null): static {
		if (func_num_args() === 2) {
			[$operator, $value] = ['=', $operator];
		}

		if (!in_array($operator, ['=', '!=', '<>', '>', '>=', '<', '<=', 'like'], true)) {
			throw new \InvalidArgumentException('Unsupported operator [' . $operator . '].');
		}

		$this->filters[] = function(array $row) use ($column, $operator, $value) {
			$current = $row[$column] ?? null;

			// Như SQL: NULL không lớn hơn hay nhỏ hơn bất cứ giá trị nào.
			if (($current === null || $value === null) && in_array($operator, ['>', '>=', '<', '<='], true)) {
				return false;
			}

			[$current, $value] = [$this->toColumn($current), $this->toColumn($value)];

			return match ($operator) {
				'='        => $this->same($current, $value),
				'!=', '<>' => !$this->same($current, $value),
				'>'        => $current > $value,
				'>='       => $current >= $value,
				'<'        => $current < $value,
				'<='       => $current <= $value,
				'like'     => is_scalar($current) && (bool)preg_match(
					'/^' . strtr(preg_quote((string)$value, '/'), ['%' => '.*', '_' => '.']) . '$/isuD',
					(string)$current
				),
			};
		};
		return $this;
	}

	public function whereIn(string $column, array $values): static {
		$this->filters[] = fn(array $row) => (bool)array_filter($values, fn($value) => $this->same($row[$column] ?? null, $value));
		return $this;
	}

	public function orderBy(string $column, string $direction = 'asc'): static {
		$this->orderBy = $column;
		$this->desc    = strtolower($direction) === 'desc';
		return $this;
	}

	public function skip(int $count): static {
		$this->skip = max(0, $count);
		return $this;
	}

	public function take(int $count): static {
		$this->take = max(0, $count);
		return $this;
	}

	/*
	 *
	 */

	/** @return OptionModel[] */
	public function get(): array {
		$rows = $this->rows();

		if ($this->orderBy !== null) {
			usort($rows, fn($a, $b) => ($a[$this->orderBy] ?? null) <=> ($b[$this->orderBy] ?? null));
			if ($this->desc) {
				$rows = array_reverse($rows);
			}
		}

		return array_map([$this->model, 'newFromRow'], array_slice($rows, $this->skip, $this->take));
	}

	public function first(): ?OptionModel {
		return (clone $this)->take(1)->get()[0] ?? null;
	}

	public function find($id): ?OptionModel {
		return (clone $this)->where('id', $id)->first();
	}

	public function findOrFail($id): OptionModel {
		return $this->find($id) ?? throw new ModelNotFoundException('No query results for [' . $this->model . '] ' . (is_scalar($id) ? $id : '') . '.');
	}

	public function pluck(string $column): array {
		return array_map(fn($model) => $model->{$column}, $this->get());
	}

	public function count(): int {
		return count($this->rows());
	}

	public function exists(): bool {
		return $this->count() > 0;
	}

	/*
	 *
	 */

	public function create(array $attributes): OptionModel {
		return $this->model::create($attributes);
	}

	public function updateOrCreate(array $match, array $values = []): OptionModel {
		$query = new static($this->model);
		foreach ($match as $column => $value) {
			$query->where($column, $value);
		}

		if ($model = $query->first()) {
			$model->update($values);
			return $model;
		}

		return $this->create($match + $values);
	}

	/** @return int Số bản ghi đã sửa. */
	public function update(array $values): int {
		$models = $this->get();
		foreach ($models as $model) {
			$model->update($values);
		}
		return count($models);
	}

	/** @return int Số bản ghi đã xóa. */
	public function delete(): int {
		return $this->model::deleteIds(array_map(fn($model) => $model->id, $this->get()));
	}

	/*
	 *
	 */

	protected function rows(): array {
		$rows = $this->model::rows();
		foreach ($this->filters as $filter) {
			$rows = array_filter($rows, $filter);
		}
		return array_values($rows);
	}

	/** So sánh như cột trong database: '5' bằng 5, nhưng không để 'abc' bằng 0. */
	protected function same($a, $b): bool {
		[$a, $b] = [$this->toColumn($a), $this->toColumn($b)];
		return is_scalar($a) && is_scalar($b) ? (string)$a === (string)$b : $a === $b;
	}

	/** Cột trong database lưu true / false là 1 / 0. */
	protected function toColumn($value) {
		return is_bool($value) ? (int)$value : $value;
	}

}

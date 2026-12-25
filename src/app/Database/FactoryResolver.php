<?php

namespace WPSPCORE\App\Database;

use Illuminate\Database\Eloquent\Factories\Factory;

class FactoryResolver {

	/**
	 * Tìm factory từ model và ngược lại theo chính tên class, không lẫn giữa các plugin:
	 * {Root}\App\Models\X ↔ {Root}\Database\Factories\XFactory.
	 */
	public static function register(): void {
		Factory::guessFactoryNamesUsing(fn(string $model) => preg_match('/^(.+)\\\\App\\\\Models\\\\(.+)$/', $model, $m)
			? "{$m[1]}\\Database\\Factories\\{$m[2]}Factory"
			: 'Database\\Factories\\' . (str_starts_with($model, 'App\\Models\\') ? substr($model, 11) : class_basename($model)) . 'Factory'
		);

		Factory::guessModelNamesUsing(fn(Factory $factory) => preg_match('/^(.+)\\\\Database\\\\Factories\\\\(.+)Factory$/', $factory::class, $m)
			? "{$m[1]}\\App\\Models\\{$m[2]}"
			: 'App\\Models\\' . preg_replace('/Factory$/', '', class_basename($factory))
		);
	}

}

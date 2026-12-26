<?php

namespace WPSPCORE\App\Support;

use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Pagination\AbstractCursorPaginator;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Pagination\PaginationState;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Component;

/**
 * Trạng thái tĩnh (static) của Laravel mà mọi plugin WPSP trong cùng request đều dùng chung.
 *
 * Mỗi plugin có container riêng, nhưng class của Laravel chỉ được nạp một lần, nên giá trị static
 * của plugin này sẽ lọt sang plugin kia. Class này đổi các giá trị đó theo plugin đang chạy:
 *
 * - Illuminate\View\Component: cache tên view và View Factory. Không xoá thì plugin thứ hai render cùng
 *   một đoạn Blade sẽ nhận tên view của plugin thứ nhất → "No hint path defined for [__components]".
 * - Paginator / CursorPaginator: trang hiện tại, đường dẫn, query string, View Factory và view mặc định.
 *   Không đổi thì phân trang của mọi plugin đều lấy view của plugin nạp sau cùng.
 * - Danh sách do package đăng ký (xem REGISTRIES): lệnh Artisan, tệp publish, lệnh chạy kèm optimize...
 *   Không đổi thì Artisan của plugin này nạp cả lệnh của package chỉ cài ở plugin kia (Horizon, jwt-auth...),
 *   không tạo được lệnh đó và mọi lệnh đều lỗi, kể cả queue:work, schedule:run và Artisan::call().
 *
 * Được gọi ở WPSP::buildApplication(), WPSP::setApplication*(), WPSP::useContext() và RouteTrait::bindContainerContext().
 */
class SharedState {

	/** Các static của Paginator cần giữ riêng cho từng plugin. */
	private const PAGINATION = [
		AbstractPaginator::class       => ['currentPathResolver', 'currentPageResolver', 'queryStringResolver', 'viewFactoryResolver', 'defaultView', 'defaultSimpleView'],
		AbstractCursorPaginator::class => ['currentCursorResolver'],
	];

	/**
	 * Các danh sách mà package tự thêm vào khi khởi động, cần giữ riêng cho từng plugin.
	 * Chỉ thêm vào đây những thuộc tính có giá trị gốc là [].
	 */
	private const REGISTRIES = [
		ConsoleApplication::class => ['bootstrappers'],          // ServiceProvider::commands(), Artisan::starting()
		ServiceProvider::class    => [
			'publishes', 'publishGroups', 'publishableMigrationPaths',      // vendor:publish
			'optimizeCommands', 'optimizeClearCommands', 'reloadCommands',  // optimize, optimize:clear, reload
		],
		AboutCommand::class       => ['data', 'customDataResolvers'], // about
		Queue::class              => ['createPayloadCallbacks'],      // Queue::createPayloadUsing()
	];

	/** Giá trị gốc của Laravel, trước khi có plugin nào thay đổi. */
	private static ?array $pristine = null;

	/** Giá trị của từng plugin, key là container. WeakMap để không giữ container sống lâu hơn cần thiết. */
	private static ?\WeakMap $states = null;

	/**
	 * Trước khi một plugin khởi động: trả về giá trị gốc để nó không thừa hưởng thiết lập của plugin trước.
	 */
	public static function booting(): void {
		self::$pristine ??= self::capture();
		self::remember(Facade::getFacadeApplication());
		self::restore(self::$pristine);
	}

	/**
	 * Lưu giá trị hiện tại cho plugin (gọi sau khi plugin khởi động xong và mỗi khi rời khỏi plugin).
	 */
	public static function remember($app): void {
		if ($app) {
			self::$states ??= new \WeakMap();
			self::$states[$app] = self::capture();
		}
	}

	/**
	 * Chuyển từ plugin $from sang plugin $to. Phải gọi mỗi lần đổi container.
	 */
	public static function switch($from, $to): void {
		if ($from === $to) {
			return;
		}

		self::remember($from);

		if ($to && isset(self::$states[$to])) {
			self::restore(self::$states[$to]);
		}
		else {
			self::restore(self::$pristine ?? []);

			// Container không do WPSP khởi động (vd: app của PHPUnit).
			if ($to && $to->bound('request')) {
				PaginationState::resolveUsing($to);
			}
		}

		// Chỉ là cache: xoá đi thì plugin kế tiếp tự tạo lại từ View Factory của chính nó.
		if (class_exists(Component::class, false)) {
			Component::flushCache();
			Component::forgetFactory();
		}
	}

	/*
	 *
	 */

	private static function capture(): array {
		$state = [];

		foreach (self::PAGINATION + self::REGISTRIES as $class => $properties) {
			// Class chưa được nạp thì danh sách của nó chắc chắn đang trống → không nạp class chỉ để đọc.
			if (isset(self::REGISTRIES[$class]) && !class_exists($class, false)) {
				continue;
			}

			$reflection = new \ReflectionClass($class);

			foreach ($properties as $property) {
				// Bỏ qua nếu phiên bản Laravel khác không có thuộc tính này.
				if ($reflection->hasProperty($property)) {
					$state[$class][$property] = $reflection->getStaticPropertyValue($property);
				}
			}
		}

		return $state;
	}

	private static function restore(array $state): void {
		foreach ($state as $class => $properties) {
			$reflection = new \ReflectionClass($class);

			foreach ($properties as $property => $value) {
				$reflection->setStaticPropertyValue($property, $value);
			}
		}

		// Class chỉ được nạp sau khi lưu $state (vd: do package của plugin khác) → lúc lưu, danh sách của nó đang trống.
		foreach (self::REGISTRIES as $class => $properties) {
			if (isset($state[$class]) || !class_exists($class, false)) {
				continue;
			}

			$reflection = new \ReflectionClass($class);

			foreach ($properties as $property) {
				if ($reflection->hasProperty($property)) {
					$reflection->setStaticPropertyValue($property, []);
				}
			}
		}
	}

}

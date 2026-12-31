<?php

namespace WPSPCORE\App\Support;

use Illuminate\Routing\UrlGenerator;

/**
 * url(), route()... theo site đang chạy, kể cả giữa switch_to_blog() và restore_current_blog().
 *
 * Chỉ đọc địa chỉ của site khi thật sự tạo link, không dùng hook "switch_blog": có plugin chuyển site hàng trăm lần,
 * và lúc WordPress đang tạo site mới thì bảng options của site đó chưa tồn tại.
 */
class SiteUrlGenerator extends UrlGenerator {

	protected ?int    $siteId   = null;
	protected ?string $siteRoot = null;

	/** Giữ nguyên mọi thiết lập (route, session, khoá ký URL...) của $url. */
	public static function from(UrlGenerator $url): UrlGenerator {
		// Package đã thay bằng lớp riêng: giữ lớp đó.
		if ($url::class !== UrlGenerator::class) {
			return $url;
		}

		$new = (new \ReflectionClass(static::class))->newInstanceWithoutConstructor();

		foreach ((fn() => get_object_vars($this))->call($url) as $name => $value) {
			$new->$name = $value;
		}

		$new->routeGenerator = null; // Đối tượng này còn trỏ tới $url.

		return $new;
	}

	public function useSiteRoot(string $root): void {
		$this->forceRootUrl($root);

		$this->siteId   = get_current_blog_id();
		$this->siteRoot = $this->forcedRoot;
	}

	public function formatRoot($scheme, $root = null) {
		// Code của plugin đã tự gọi URL::forceRootUrl() thì giữ nguyên.
		if ($root === null && $this->siteId !== null && $this->forcedRoot === $this->siteRoot && $this->siteId !== get_current_blog_id()) {
			$this->useSiteRoot(home_url());
		}

		return parent::formatRoot($scheme, $root);
	}

}

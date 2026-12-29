<?php

namespace WPSPCORE\App\Traits;

use WPSPCORE\App\Routes\RouteData;

/**
 * Header và cookie mà middleware đặt trên response của $next($request).
 *
 * WordPress kiểm tra quyền rồi mới chạy action, ở hai thời điểm khác nhau, nên khi middleware chạy thì chưa có response thật:
 * $next() trả về một response tạm. Trait này ghi lại header và cookie đặt trên response tạm rồi chuyển sang kết quả thật.
 * Nội dung và mã trạng thái đặt trên response tạm không có tác dụng.
 *
 * 1. rememberMiddlewareHeaders(): ghi lại sau mỗi middleware đã cho qua.
 * 2. sendMiddlewareHeaders()    : gửi ngay trước khi chạy action, vì action có thể tự in nội dung rồi exit.
 * 3. mergeMiddlewareHeaders()   : gắn vào response mà action trả về.
 *
 * Dùng trong RouteTrait. Mỗi header được lưu dạng: tên chữ thường => ['label' => tên gốc, 'values' => string[], 'hash' => ?string].
 */
trait MiddlewareHeadersTrait {

	/**
	 * Ghi lại header, cookie mà middleware vừa thêm hoặc đổi.
	 *
	 * @param object $response  Response middleware trả về.
	 * @param object $temporary Response tạm mà $next() đã đưa cho middleware.
	 */
	protected function rememberMiddlewareHeaders($request, $response, $temporary): void {
		// Các header nói về chính nội dung tạm.
		$ignored = ['date', 'location', 'content-length', 'content-encoding', 'content-md5', 'content-digest', 'digest', 'transfer-encoding'];

		if ($response !== $temporary) {
			$ignored[] = 'content-type';
		}

		$defaults = $this->responseHeaders($this->makeNextResponse());
		$changed  = [];

		foreach ($this->responseHeaders($response) as $name => $header) {
			// Hai giá trị Cache-Control này do Symfony tự đặt khi middleware không khai báo.
			$isDefault = $name === 'cache-control'
				? in_array($header['values'][0] ?? '', ['no-cache, private', 'private, must-revalidate'], true)
				: $header['values'] === ($defaults[$name]['values'] ?? null);

			if ($isDefault || in_array($name, $ignored, true)) {
				continue;
			}

			// ETag tính từ nội dung tạm, vd: middleware "cache.headers:etag" → tính lại theo nội dung thật.
			if ($name === 'etag') {
				$content = (string)(method_exists($temporary, 'getContent') ? $temporary->getContent() : $temporary->get_data());

				foreach (['xxh128', 'md5', 'sha1', 'sha256'] as $algorithm) {
					if (trim(preg_replace('/^W\//', '', $header['values'][0]), '"') === hash($algorithm, $content)) {
						$header['hash'] = $algorithm;
					}
				}
			}

			$changed[$name] = $header;
		}

		// Middleware tự so với If-Modified-Since rồi đổi response tạm thành 304, Symfony xoá Last-Modified khi đó.
		// Bản trình duyệt đang giữ vẫn mới → ngày của bản đó cho ra cùng kết quả với response thật.
		if ($this->getResponseStatusCode($response) === 304 && !isset($changed['last-modified']) && !empty($_SERVER['HTTP_IF_MODIFIED_SINCE'])) {
			$changed['last-modified'] = ['label' => 'Last-Modified', 'values' => [wp_unslash($_SERVER['HTTP_IF_MODIFIED_SINCE'])]];
		}

		if ($changed) {
			$key = $this->middlewareHeadersKey('passed');
			$this->requestStash($request, $key, [...($this->requestStash($request, $key) ?? []), $changed]);
		}
	}

	/**
	 * Route này sắp chạy action, tức là đang được truy cập → gửi header, cookie của các middleware đã cho qua.
	 */
	protected function sendMiddlewareHeaders($route): void {
		if (!$route instanceof RouteData || !in_array($route->type, RouteData::HTTP_TYPES, true)) {
			return;
		}

		$request = $this->resolveCurrentRequest();
		$key     = $this->middlewareHeadersKey($route);
		$passed  = $this->requestStash($request, $key);

		if (!$passed) {
			return;
		}

		$this->requestStash($request, $key, null);

		$active = $this->activeMiddlewareHeaders();

		foreach ($passed as $headers) {
			// Giống WordPress: trang của người đã đăng nhập không được lưu ở bộ đệm dùng chung (CDN, proxy).
			if (is_user_logged_in() && $this->isSharedCacheControl($headers['cache-control'] ?? null)) {
				unset($headers['cache-control'], $headers['expires']);
			}

			foreach ($headers as $name => $header) {
				// Middleware khai báo trước nằm ngoài cùng nên giá trị của nó được giữ, như Laravel.
				if (isset($active[$name])) {
					if (!$this->isListHeader($name)) {
						continue;
					}

					$header['values']        = array_diff($header['values'], $active[$name]['values']);
					$active[$name]['values'] = [...$active[$name]['values'], ...$header['values']];
				}
				else {
					$active[$name] = $header;
				}

				// ETag theo nội dung phải đợi có nội dung. Request REST nội bộ không được đụng tới header của trang đang mở.
				if (isset($header['hash']) || $this->runningInternalRestRequest || headers_sent()) {
					continue;
				}

				foreach (array_values($header['values']) as $i => $value) {
					header($header['label'] . ': ' . $value, $i === 0 && !$this->isListHeader($name));
				}
			}
		}

		$this->activeMiddlewareHeaders($active);

		// Action tự báo lỗi hoặc chuyển trang bằng hàm của WordPress: wp_send_json(..., 422), wp_redirect()...
		if (!$this->runningInternalRestRequest && array_intersect_key($active, ['cache-control' => 1, 'etag' => 1, 'last-modified' => 1, 'expires' => 1])) {
			$check = function($value, $status) {
				if ((int)$status >= 300 && (int)$status !== 304) {
					$this->dropMiddlewareCacheHeaders();
				}
				return $value;
			};

			add_filter('status_header', $check, 10, 2);
			add_filter('wp_redirect_status', fn($status) => $check($status, $status));
		}
	}

	/**
	 * Gắn header của middleware vào response thật. Middleware chạy sau action nên giá trị của nó thay giá trị của action.
	 *
	 * @param object      $response Response của Laravel hoặc \WP_HTTP_Response.
	 * @param string|null $content  Nội dung thật để tính ETag, null = lấy từ $response.
	 */
	protected function mergeMiddlewareHeaders($response, ?string $content = null): void {
		$status = $this->getResponseStatusCode($response);

		if (($status < 200 || $status >= 300) && $status !== 304) {
			$this->dropMiddlewareCacheHeaders();
		}

		$active = $this->activeMiddlewareHeaders();

		if (!$active) {
			return;
		}

		$isWp       = $response instanceof \WP_HTTP_Response;
		$isInternal = $this->runningInternalRestRequest;
		$headers    = $this->responseHeaders($response);

		foreach ($active as $name => $header) {
			$current = $headers[$name]['values'] ?? [];

			if ($name === 'set-cookie') {
				continue; // Đã gửi ở sendMiddlewareHeaders().
			}

			if (isset($header['hash'])) {
				$content ??= (string)($isWp ? wp_json_encode($response->get_data()) : $response->getContent());

				if ($current || $content === '') {
					continue; // Action đã tự đặt ETag, hoặc trả về tệp.
				}

				$weak             = str_starts_with($header['values'][0], 'W/') ? 'W/' : '';
				$header['values'] = [$weak . '"' . hash($header['hash'], $content) . '"'];
			}
			elseif ($this->isListHeader($name)) {
				// Giá trị của middleware đã được gửi. Chỉ WordPress gửi đè header cùng tên, Symfony gửi thêm dòng mới.
				if (!$isInternal && (!$isWp || !$current)) {
					continue;
				}

				$header['values'] = array_values(array_unique([...$current, ...$header['values']]));
			}
			elseif (!$isInternal && !headers_sent()) {
				header_remove($header['label']);
			}

			$headers[$name] = $header;

			if (!$isWp) {
				$response->headers->set($header['label'], $header['values']);
			}
		}

		if ($isWp) {
			$response->set_headers($this->flatHeaders($headers));
		}

		// Trình duyệt đã có đúng nội dung này → chỉ cần trả 304.
		if (!$isInternal && $status === 200 && (isset($active['etag']) || isset($active['last-modified'])) && $this->isNotModified($this->flatHeaders($headers))) {
			if ($isWp) {
				$response->set_status(304);
				$response->set_data(null);
			}
			else {
				$response->setNotModified();
			}
		}
	}

	/**
	 * Kết quả REST dạng dữ liệu (mảng, model...): chỉ đổi thành \WP_REST_Response khi middleware có đặt header.
	 */
	protected function mergeMiddlewareHeadersIntoData($data) {
		if (is_wp_error($data)) {
			$this->dropMiddlewareCacheHeaders();
			return $data;
		}

		if (!$this->activeMiddlewareHeaders()) {
			return $data;
		}

		$rest = rest_ensure_response($data);
		$this->mergeMiddlewareHeaders($rest);

		return $rest;
	}

	/**
	 * Trang lỗi, trang chuyển hướng: bỏ các header cho phép lưu đệm mà middleware đã đặt cho nội dung bình thường của route.
	 */
	protected function dropMiddlewareCacheHeaders(): void {
		$active = $this->activeMiddlewareHeaders();
		$drop   = array_intersect_key($active, ['etag' => 1, 'last-modified' => 1, 'expires' => 1]);

		// "no-store", "private"... vẫn đúng với trang lỗi.
		if ($this->isSharedCacheControl($active['cache-control'] ?? null)) {
			$drop['cache-control'] = $active['cache-control'];
		}

		if (!$drop) {
			return;
		}

		$this->activeMiddlewareHeaders(array_diff_key($active, $drop));

		if (!$this->runningInternalRestRequest && !headers_sent()) {
			foreach ($drop as $header) {
				header_remove($header['label']);
			}

			if (isset($drop['cache-control'])) {
				nocache_headers();
			}
		}
	}

	/**
	 * Đọc, hoặc ghi ($headers), các header đang áp dụng cho kết quả của route đang chạy.
	 */
	protected function activeMiddlewareHeaders(?array $headers = null): array {
		$request = $this->resolveCurrentRequest();
		$key     = $this->middlewareHeadersKey('active');

		if ($headers !== null) {
			$this->requestStash($request, $key, $headers ?: null);
		}

		return $this->requestStash($request, $key) ?? [];
	}

	/**
	 * @param RouteData|string $name
	 */
	protected function middlewareHeadersKey($name): string {
		return '_' . $this->hookPrefix() . '_middleware_headers.' . (is_object($name) ? spl_object_id($name) : $name);
	}

	/**
	 * Header, cookie của response bất kỳ (duck-typing): tên chữ thường => ['label' => tên gốc, 'values' => string[]].
	 */
	protected function responseHeaders($response): array {
		if (method_exists($response, 'get_headers')) {
			$headers = (array)$response->get_headers();
		}
		elseif (isset($response->headers) && is_object($response->headers) && method_exists($response->headers, 'allPreserveCaseWithoutCookies')) {
			$headers = $response->headers->allPreserveCaseWithoutCookies() + array_filter(['Set-Cookie' => array_map('strval', $response->headers->getCookies())]);
		}
		else {
			$headers = [];
		}

		$result = [];

		foreach ($headers as $label => $values) {
			$result[strtolower((string)$label)] = ['label' => (string)$label, 'values' => array_map('strval', array_values((array)$values))];
		}

		return $result;
	}

	/**
	 * ['Tên' => 'giá trị'] như \WP_HTTP_Response dùng.
	 */
	protected function flatHeaders(array $headers): array {
		return array_column(array_map(fn($header) => [$header['label'], implode(', ', $header['values'])], $headers), 1, 0);
	}

	/**
	 * Header gồm nhiều giá trị độc lập: thêm vào, không thay giá trị đã có.
	 */
	protected function isListHeader(string $name): bool {
		return in_array($name, ['vary', 'link', 'set-cookie'], true);
	}

	/**
	 * Cache-Control này cho phép CDN, proxy lưu lại nội dung.
	 */
	protected function isSharedCacheControl(?array $header): bool {
		return $header !== null && !preg_match('/\b(private|no-store|no-cache)\b/i', implode(',', $header['values']));
	}

}
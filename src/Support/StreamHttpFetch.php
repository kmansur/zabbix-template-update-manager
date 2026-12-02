<?php

namespace Modules\ZabbixTemplateUpdateManager\Support;

/**
 * Bounded HTTP GET through the PHP stream wrapper, for hosts without cURL.
 *
 * Returns the HTTP status of the first response line together with the body.
 * Callers must require status 200: with `follow_location = 0` a redirect is
 * otherwise returned as an apparently successful body. Response headers are
 * read from stream metadata, not `$http_response_header` (deprecated in PHP 8.5).
 */
final class StreamHttpFetch {

	/**
	 * @param resource $context
	 * @return array{status: int, content: string|false}
	 */
	public static function get(string $url, $context, int $maxBytes): array {
		$content = false;
		$headers = [];
		$handle = @fopen($url, 'rb', false, $context);
		if (is_resource($handle)) {
			$meta = stream_get_meta_data($handle);
			if (is_array($meta['wrapper_data'] ?? null)) {
				$headers = $meta['wrapper_data'];
			}
			$content = stream_get_contents($handle, $maxBytes + 1);
			fclose($handle);
		}

		return [
			'status' => self::statusFromHeaders($headers),
			'content' => is_string($content) ? $content : false
		];
	}

	public static function statusFromHeaders(array $headers): int {
		if (isset($headers[0])
				&& preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $headers[0], $matches) === 1) {
			return (int) $matches[1];
		}
		return 0;
	}
}

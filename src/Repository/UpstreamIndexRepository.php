<?php

namespace Modules\ZabbixTemplateUpdateManager\Repository;

use Modules\ZabbixTemplateUpdateManager\Support\ProjectVersion;
use Modules\ZabbixTemplateUpdateManager\Support\ZabbixVersion;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__).'/Support/ProjectVersion.php';
require_once dirname(__DIR__).'/Support/ZabbixVersion.php';
require_once __DIR__.'/OfflineBundleRepository.php';

final class UpstreamIndexRepository {

	private const SCHEMA_VERSION = 1;
	private const CACHE_TTL = 900;
	private const MAX_INDEX_BYTES = 5242880;
	private const BASE_URL = 'https://raw.githubusercontent.com/kmansur/zabbix-template-update-manager/upstream-index/indexes';
	private const INITIAL_RELEASE_BASE_URL = 'https://raw.githubusercontent.com/kmansur/zabbix-template-update-manager/upstream-index/initial';

	private string $cacheDir;
	private OfflineBundleRepository $offlineBundle;

	public function __construct(?string $cacheDir = null, ?OfflineBundleRepository $offlineBundle = null) {
		$this->cacheDir = $cacheDir ?? '/var/lib/zabbix-template-update-manager/cache';
		$this->offlineBundle = $offlineBundle ?? new OfflineBundleRepository();
	}

	public static function endpointForVersion(string $zabbixVersion): ?string {
		$line = ZabbixVersion::line($zabbixVersion);
		return $line === null ? null : self::BASE_URL.'/'.rawurlencode($line).'.json';
	}

	public static function initialReleaseEndpointForVersion(string $zabbixVersion): ?string {
		$line = ZabbixVersion::line($zabbixVersion);
		return $line === null ? null : self::INITIAL_RELEASE_BASE_URL.'/'.rawurlencode($line).'.json';
	}

	public static function transportCapabilities(): array {
		$offline = new OfflineBundleRepository();
		return [
			'curl' => function_exists('curl_init'),
			'allow_url_fopen' => filter_var((string) ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN),
			'openssl' => extension_loaded('openssl'),
			'offline_bundle' => $offline->isConfigured(),
			'offline_only' => $offline->isOfflineOnly()
		];
	}

	public function load(string $zabbixVersion): array {
		$line = ZabbixVersion::line($zabbixVersion);
		if ($line === null) {
			throw new RuntimeException('Unable to determine the Zabbix major.minor line.');
		}

		$offlineContent = $this->offlineBundle->readIndex($line);
		if ($offlineContent !== null) {
			$index = self::decodeIndex($offlineContent, $line);
			$index['runtime'] = [
				'cache_status' => 'offline',
				'cache_age_seconds' => 0,
				'offline_only' => $this->offlineBundle->isOfflineOnly()
			];
			return $index;
		}
		if ($this->offlineBundle->isOfflineOnly()) {
			throw new RuntimeException(
				'Offline-only mode is enabled but the configured bundle does not contain index '.$line.'.'
			);
		}

		$cacheFile = $this->cacheFile($line);
		$cached = $this->readCache($cacheFile);

		if ($cached !== null && $cached['age'] <= self::CACHE_TTL) {
			$index = self::decodeIndex($cached['content'], $line);
			$index['runtime'] = [
				'cache_status' => 'fresh',
				'cache_age_seconds' => $cached['age']
			];
			return $index;
		}

		try {
			$endpoint = self::endpointForVersion($zabbixVersion);
			if ($endpoint === null) {
				throw new RuntimeException('Unable to build the upstream index endpoint.');
			}

			$content = $this->fetch($endpoint);
			$index = self::decodeIndex($content, $line);
			$this->writeCache($cacheFile, $content);
			$index['runtime'] = [
				'cache_status' => 'remote',
				'cache_age_seconds' => 0
			];
			return $index;
		}
		catch (Throwable $exception) {
			if ($cached !== null) {
				$index = self::decodeIndex($cached['content'], $line);
				$index['runtime'] = [
					'cache_status' => 'stale',
					'cache_age_seconds' => $cached['age'],
					'refresh_error' => true
				];
				return $index;
			}

			throw new RuntimeException(
				'Unable to retrieve the upstream template index: '.$exception->getMessage(),
				0,
				$exception
			);
		}
	}

	/**
	 * Loads the immutable initial-release template index for the detected
	 * Zabbix line (for example 7.0.0 -> vendor baseline 7.0-0).
	 *
	 * This is intentionally separate from the moving release/<line> index: it
	 * provides a stable UUID -> historical source-path mapping across later file
	 * consolidation/renames and avoids reconstructing that first official
	 * baseline from dozens of runtime history requests.
	 */
	public function loadInitialRelease(string $zabbixVersion): array {
		$line = ZabbixVersion::line($zabbixVersion);
		if ($line === null) {
			throw new RuntimeException('Unable to determine the Zabbix major.minor line.');
		}

		if ($this->offlineBundle->isOfflineOnly()) {
			throw new RuntimeException(
				'Offline-only mode is enabled and the initial-release baseline index is not available from the network.'
			);
		}

		$cacheFile = rtrim($this->cacheDir, DIRECTORY_SEPARATOR)
			.DIRECTORY_SEPARATOR.'upstream-initial-'.str_replace('.', '-', $line).'.json';
		$cached = $this->readCache($cacheFile);

		// Initial-release indexes are immutable by tag/commit. Once a valid copy
		// is cached there is no need for a TTL refresh.
		if ($cached !== null) {
			$index = self::decodeIndex($cached['content'], $line);
			$index['runtime'] = [
				'cache_status' => 'immutable',
				'cache_age_seconds' => $cached['age']
			];
			return $index;
		}

		$endpoint = self::initialReleaseEndpointForVersion($zabbixVersion);
		if ($endpoint === null) {
			throw new RuntimeException('Unable to build the initial-release baseline index endpoint.');
		}

		$content = $this->fetch($endpoint);
		$index = self::decodeIndex($content, $line);
		$expectedRef = $line.'.0';
		if ((string) ($index['source']['ref'] ?? '') !== $expectedRef) {
			throw new RuntimeException('The initial-release baseline index source ref is not the expected immutable release tag.');
		}

		$this->writeCache($cacheFile, $content);
		$index['runtime'] = [
			'cache_status' => 'remote',
			'cache_age_seconds' => 0
		];
		return $index;
	}

	public static function decodeIndex(string $json, string $expectedLine): array {
		if ($json === '' || strlen($json) > self::MAX_INDEX_BYTES) {
			throw new RuntimeException('The upstream index is empty or exceeds the size limit.');
		}

		$data = json_decode($json, true);
		if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
			throw new RuntimeException('The upstream index is not valid JSON.');
		}

		if (($data['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
			throw new RuntimeException('Unsupported upstream index schema version.');
		}

		$source = $data['source'] ?? null;
		if (!is_array($source) || ($source['line'] ?? null) !== $expectedLine) {
			throw new RuntimeException('The upstream index source line does not match the requested Zabbix line.');
		}

		if (!preg_match('/^[a-f0-9]{40}$/', (string) ($source['commit'] ?? ''))) {
			throw new RuntimeException('The upstream index contains an invalid source commit.');
		}

		$templates = $data['templates'] ?? null;
		if (!is_array($templates)) {
			throw new RuntimeException('The upstream index template map is missing.');
		}

		foreach ($templates as $uuid => $template) {
			if (!preg_match('/^[a-f0-9]{32}$/', (string) $uuid)) {
				throw new RuntimeException('The upstream index contains an invalid UUID key.');
			}
			if (!is_array($template) || ($template['uuid'] ?? null) !== $uuid) {
				throw new RuntimeException('The upstream index contains an invalid template record.');
			}

			$paths = $template['paths'] ?? null;
			if (!is_array($paths) || $paths === []) {
				throw new RuntimeException('The upstream index contains a template without source paths.');
			}
			foreach ($paths as $path) {
				if (!self::isValidTemplatePath($path)) {
					throw new RuntimeException(
						'The upstream index contains an invalid source path: '.self::summarizePath($path)
					);
				}
			}

			$versionCommit = $template['version_commit'] ?? null;
			$versionDate = $template['version_date'] ?? null;
			if (($versionCommit === null) !== ($versionDate === null)) {
				throw new RuntimeException('The upstream index contains incomplete template version metadata.');
			}
			if ($versionCommit !== null) {
				if (!is_string($versionCommit) || !preg_match('/^[a-f0-9]{40}$/', $versionCommit)) {
					throw new RuntimeException('The upstream index contains an invalid template version commit.');
				}
				if (!is_string($versionDate) || trim($versionDate) === '') {
					throw new RuntimeException('The upstream index contains an invalid template version date.');
				}
				try {
					new \DateTimeImmutable($versionDate);
				}
				catch (\Exception $exception) {
					throw new RuntimeException('The upstream index contains an invalid template version date.', 0, $exception);
				}
			}

			$hashes = $template['content_sha256s'] ?? null;
			if (!is_array($hashes) || $hashes === []) {
				throw new RuntimeException('The upstream index contains a template without content hashes.');
			}
			foreach ($hashes as $hash) {
				if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/', $hash)) {
					throw new RuntimeException('The upstream index contains an invalid content hash.');
				}
			}

			$sources = $template['sources'] ?? null;
			if ($sources !== null) {
				if (!is_array($sources) || $sources === []) {
					throw new RuntimeException('The upstream index contains an invalid source fingerprint map.');
				}

				$sourcePaths = [];
				foreach ($sources as $source) {
					if (!is_array($source)) {
						throw new RuntimeException('The upstream index contains an invalid source fingerprint record.');
					}
					$sourcePath = $source['path'] ?? null;
					$sourceSha256 = $source['sha256'] ?? null;
					if (!self::isValidTemplatePath($sourcePath)
							|| !is_string($sourceSha256)
							|| !preg_match('/^[a-f0-9]{64}$/', $sourceSha256)) {
						throw new RuntimeException('The upstream index contains an invalid raw source fingerprint.');
					}
					if (isset($sourcePaths[$sourcePath])) {
						throw new RuntimeException('The upstream index contains a duplicate raw source path.');
					}
					$sourcePaths[$sourcePath] = true;
				}

				$declaredPaths = array_fill_keys($paths, true);
				ksort($sourcePaths, SORT_STRING);
				ksort($declaredPaths, SORT_STRING);
				if ($sourcePaths !== $declaredPaths) {
					throw new RuntimeException('The upstream index source fingerprints do not match the declared source paths.');
				}
			}
		}

		return $data;
	}

	public static function isValidTemplatePath($path): bool {
		if (!is_string($path)
				|| preg_match('#^templates/(?:[A-Za-z0-9._+-]+/)*[A-Za-z0-9._+-]+\.yaml$#D', $path) !== 1) {
			return false;
		}

		foreach (explode('/', $path) as $segment) {
			if ($segment === '.' || $segment === '..') {
				return false;
			}
		}

		return true;
	}

	private static function summarizePath($path): string {
		if (!is_string($path)) {
			return '<non-string>';
		}

		$path = preg_replace('/[\x00-\x1F\x7F]+/', '?', $path) ?? '';
		return strlen($path) > 220 ? mb_strcut($path, 0, 220, 'UTF-8').'…' : $path;
	}

	private function cacheFile(string $line): string {
		return $this->cacheDir.DIRECTORY_SEPARATOR.'upstream-'.str_replace('.', '-', $line).'.json';
	}

	private function cacheDirectoryIsPrivate(): bool {
		if (is_link($this->cacheDir) || !is_dir($this->cacheDir)) {
			return false;
		}
		$mode = @fileperms($this->cacheDir);
		$owner = @fileowner($this->cacheDir);
		return $mode !== false && ($mode & 0777) === 0700
			&& $owner !== false && function_exists('posix_geteuid') && $owner === posix_geteuid();
	}

	private function readCache(string $cacheFile): ?array {
		if (!$this->cacheDirectoryIsPrivate() || is_link($cacheFile) || !is_file($cacheFile)
				|| @fileowner($cacheFile) !== posix_geteuid()
				|| (@fileperms($cacheFile) & 0777) !== 0600) {
			return null;
		}

		$content = @file_get_contents($cacheFile);
		$mtime = @filemtime($cacheFile);
		if ($content === false || $mtime === false) {
			return null;
		}

		return [
			'content' => $content,
			'age' => max(0, time() - $mtime)
		];
	}

	private function writeCache(string $cacheFile, string $content): void {
		if (!$this->cacheDirectoryIsPrivate() || is_link($cacheFile)) {
			return;
		}

		$tmpFile = $cacheFile.'.tmp-'.bin2hex(random_bytes(12));
		$oldUmask = umask(0077);
		try {
			$written = @file_put_contents($tmpFile, $content, LOCK_EX);
		}
		finally {
			umask($oldUmask);
		}
		if ($written === false) {
			return;
		}

		@chmod($tmpFile, 0600);
		if (!@rename($tmpFile, $cacheFile)) {
			@unlink($tmpFile);
		}
	}

	private function fetch(string $url): string {
		$errors = [];

		if (function_exists('curl_init')) {
			try {
				return $this->fetchWithCurl($url);
			}
			catch (Throwable $exception) {
				$errors[] = 'cURL: '.$this->sanitizeTransportError($exception->getMessage());
			}
		}
		else {
			$errors[] = 'cURL: extension unavailable';
		}

		if (filter_var((string) ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
			try {
				return $this->fetchWithStream($url);
			}
			catch (Throwable $exception) {
				$errors[] = 'stream: '.$this->sanitizeTransportError($exception->getMessage());
			}
		}
		else {
			$errors[] = 'stream: allow_url_fopen disabled';
		}

		throw new RuntimeException('All HTTP transports failed. '.implode(' | ', $errors));
	}

	private function fetchWithCurl(string $url): string {
		$handle = curl_init($url);
		if ($handle === false) {
			throw new RuntimeException('Unable to initialize cURL.');
		}

		curl_setopt_array($handle, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => 10,
			CURLOPT_USERAGENT => ProjectVersion::userAgent(),
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2
		]);

		$content = curl_exec($handle);
		$status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
		$error = curl_error($handle);
		curl_close($handle);

		if (!is_string($content) || $status !== 200) {
			throw new RuntimeException(sprintf(
				'HTTP %d%s',
				$status,
				$error !== '' ? ' - '.$error : ''
			));
		}

		if (strlen($content) > self::MAX_INDEX_BYTES) {
			throw new RuntimeException('The upstream index response exceeds the size limit.');
		}

		return $content;
	}

	private function fetchWithStream(string $url): string {
		$context = stream_context_create([
			'http' => [
				'method' => 'GET',
				'timeout' => 10,
				'ignore_errors' => true,
				'header' => "User-Agent: ".ProjectVersion::userAgent()."\r\n"
			],
			'ssl' => [
				'verify_peer' => true,
				'verify_peer_name' => true
			]
		]);

		// Read response headers from the stream metadata instead of $http_response_header:
		// PHP 8.5 deprecates that magic local, and PHP < 8.4 lacks http_get_last_response_headers().
		$content = false;
		$responseHeaders = [];
		$handle = @fopen($url, 'rb', false, $context);
		if (is_resource($handle)) {
			$meta = stream_get_meta_data($handle);
			if (is_array($meta['wrapper_data'] ?? null)) {
				$responseHeaders = $meta['wrapper_data'];
			}
			$content = stream_get_contents($handle, self::MAX_INDEX_BYTES + 1);
			fclose($handle);
		}
		$status = 0;
		if (isset($responseHeaders[0])
				&& preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $responseHeaders[0], $matches) === 1) {
			$status = (int) $matches[1];
		}

		if (!is_string($content) || $status !== 200) {
			$error = error_get_last();
			$detail = is_array($error) ? (string) ($error['message'] ?? '') : '';
			throw new RuntimeException(sprintf(
				'HTTP %d%s',
				$status,
				$detail !== '' ? ' - '.$detail : ''
			));
		}

		if (strlen($content) > self::MAX_INDEX_BYTES) {
			throw new RuntimeException('The upstream index response exceeds the size limit.');
		}

		return $content;
	}

	private function sanitizeTransportError(string $message): string {
		$message = preg_replace('/[\r\n\t]+/', ' ', $message) ?? '';
		$message = trim($message);
		return strlen($message) > 300 ? mb_strcut($message, 0, 300, 'UTF-8').'…' : $message;
	}
}

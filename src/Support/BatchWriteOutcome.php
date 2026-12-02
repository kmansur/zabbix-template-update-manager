<?php

namespace Modules\ZabbixTemplateUpdateManager\Support;

use Modules\ZabbixTemplateUpdateManager\Exception\LockContendedException;
use Modules\ZabbixTemplateUpdateManager\Exception\WriteNotAttemptedException;
use Throwable;

require_once dirname(__DIR__).'/Exception/LockContendedException.php';
require_once dirname(__DIR__).'/Exception/WriteNotAttemptedException.php';

/**
 * Maps a request-bounded batch write outcome to the persisted entry state.
 *
 * - release:   lock contention; nothing ran, the entry returns to pending.
 * - failed:    refused before the import boundary; no configuration write.
 * - uncertain: anything raised during/after the import, or unknown failures.
 * - succeeded: the controlled service reported a validated write.
 *
 * Unknown exceptions stay `uncertain` (fail closed): only types proven to be
 * raised before the import may downgrade the state.
 */
final class BatchWriteOutcome {

	public const RELEASE = 'release';
	public const SUCCEEDED = 'succeeded';
	public const FAILED = 'failed';
	public const UNCERTAIN = 'uncertain';

	public static function forException(Throwable $exception): string {
		if ($exception instanceof LockContendedException) {
			return self::RELEASE;
		}
		if ($exception instanceof WriteNotAttemptedException) {
			return self::FAILED;
		}
		return self::UNCERTAIN;
	}

	public static function forResult(?array $result, string $successStatus): string {
		if (!is_array($result)) {
			return self::UNCERTAIN;
		}
		if (($result['status'] ?? null) === $successStatus) {
			return self::SUCCEEDED;
		}
		if (!empty($result['write_performed'])
				|| !empty($result['write_attempted'])
				|| ($result['write_outcome'] ?? null) === 'uncertain') {
			return self::UNCERTAIN;
		}
		return self::FAILED;
	}
}

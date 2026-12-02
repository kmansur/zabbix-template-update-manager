<?php

namespace Modules\ZabbixTemplateUpdateManager\Exception;

use Throwable;

require_once __DIR__.'/ZtumException.php';

/**
 * A controlled operation was refused before any Zabbix configuration write was
 * attempted (preflight, evidence, candidate reconstruction, lock acquisition).
 *
 * Only code paths that are proven to run before the single import boundary may
 * raise or wrap into this type. Anything raised during or after the import must
 * keep its original type so callers continue to treat it as an uncertain write.
 */
class WriteNotAttemptedException extends ZtumException {

	public static function wrap(Throwable $exception): self {
		if ($exception instanceof self) {
			return $exception;
		}

		$code = $exception instanceof ZtumException
			? $exception->getMachineCode()
			: 'write_not_attempted';

		return new self($code, $exception->getMessage(), $exception);
	}
}

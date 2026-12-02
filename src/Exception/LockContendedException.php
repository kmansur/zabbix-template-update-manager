<?php

namespace Modules\ZabbixTemplateUpdateManager\Exception;

require_once __DIR__.'/WriteNotAttemptedException.php';

/**
 * Lock contention is raised while acquiring the global lock, before the fresh
 * preflight and before any configuration write.
 */
final class LockContendedException extends WriteNotAttemptedException {

	public function __construct(string $message = 'Another Template Update Manager configuration operation is already in progress.') {
		parent::__construct('lock_contended', $message);
	}
}

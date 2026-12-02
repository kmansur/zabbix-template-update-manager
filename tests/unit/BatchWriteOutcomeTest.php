<?php

/**
 * Regression for batch write outcome classification:
 * - a refusal before the import boundary is `failed`, not `uncertain`;
 * - anything raised during/after the import stays `uncertain`;
 * - batch bookkeeping never runs inside the write try block;
 * - begin() refuses a review mode different from the persisted plan.
 */

use Modules\ZabbixTemplateUpdateManager\Exception\ConfigurationImportException;
use Modules\ZabbixTemplateUpdateManager\Exception\LockContendedException;
use Modules\ZabbixTemplateUpdateManager\Exception\WriteNotAttemptedException;
use Modules\ZabbixTemplateUpdateManager\Repository\BatchOperationRepository;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateControlledUpdateService;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateOperationLockService;
use Modules\ZabbixTemplateUpdateManager\Support\BatchWriteOutcome;

$root = dirname(__DIR__, 2);
require_once $root.'/src/Exception/ConfigurationImportException.php';
require_once $root.'/src/Repository/BatchOperationRepository.php';
require_once $root.'/src/Service/TemplateControlledUpdateService.php';
require_once $root.'/src/Service/TemplateOperationLockService.php';
require_once $root.'/src/Support/BatchWriteOutcome.php';

function assertOutcome($expected, $actual, string $message): void {
	if ($expected !== $actual) {
		fwrite(STDERR, $message."\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
		exit(1);
	}
}

function caught(callable $callback): ?Throwable {
	try {
		$callback();
	}
	catch (Throwable $exception) {
		return $exception;
	}
	return null;
}

// 1. Exception classification.
assertOutcome(BatchWriteOutcome::RELEASE, BatchWriteOutcome::forException(new LockContendedException()),
	'Lock contention must release the entry back to pending.');
assertOutcome(BatchWriteOutcome::FAILED,
	BatchWriteOutcome::forException(new WriteNotAttemptedException('preflight_error', 'refused')),
	'A proven pre-import refusal must be recorded as failed, not uncertain.');
assertOutcome(BatchWriteOutcome::UNCERTAIN, BatchWriteOutcome::forException(new RuntimeException('boom')),
	'Unknown exceptions must stay uncertain (fail closed).');
$importException = caught(static function (): void {
	throw new ConfigurationImportException('Import failed.');
});
assertOutcome(BatchWriteOutcome::UNCERTAIN, BatchWriteOutcome::forException($importException),
	'A configuration import failure must stay uncertain.');

// 2. Result classification.
assertOutcome(BatchWriteOutcome::SUCCEEDED, BatchWriteOutcome::forResult(['status' => 'updated', 'write_performed' => true], 'updated'),
	'A validated update is succeeded.');
assertOutcome(BatchWriteOutcome::UNCERTAIN, BatchWriteOutcome::forResult(['status' => 'validation_failed', 'write_performed' => true], 'updated'),
	'A write with failed post-validation is uncertain.');
assertOutcome(BatchWriteOutcome::UNCERTAIN, BatchWriteOutcome::forResult(['status' => 'import_failed', 'write_attempted' => true, 'write_performed' => false, 'write_outcome' => 'uncertain'], 'installed'),
	'An attempted import with unknown outcome is uncertain.');
assertOutcome(BatchWriteOutcome::FAILED, BatchWriteOutcome::forResult(['status' => 'blocked_evidence_changed', 'write_performed' => false], 'updated'),
	'A blocked result without write is failed.');
assertOutcome(BatchWriteOutcome::UNCERTAIN, BatchWriteOutcome::forResult(null, 'updated'),
	'A missing result is uncertain.');

// 3. Controlled update service: pre-import failures are typed, import failures are not.
$evidence = hash('sha256', 'fresh-preflight');
$candidate = [
	'commit' => '0123456789abcdef0123456789abcdef01234567',
	'path' => 'templates/os/linux/template_os_linux.yaml',
	'source_sha256' => hash('sha256', 'raw-source'),
	'content_sha256' => hash('sha256', 'content'),
	'uuid' => 'f8f7908280354f2abeed07dc788c3747',
	'name' => 'Linux by Zabbix agent',
	'technical_name' => 'Linux by Zabbix agent',
	'vendor_name' => 'Zabbix',
	'vendor_version' => '7.0-8'
];
$preflight = [
	'status' => 'passed',
	'write_enabled' => false,
	'evidence_sha256' => $evidence,
	'candidate' => $candidate,
	'template' => ['uuid' => $candidate['uuid']],
	'rollback' => ['sha256' => hash('sha256', 'rollback')]
];
$built = $candidate + [
	'import_sha256' => hash('sha256', 'isolated'),
	'format' => 'json',
	'source' => '{"zabbix_export":{"version":"7.0","templates":[]}}'
];
$validator = static fn(): array => ['status' => 'validated', 'valid' => true];
$noPolicy = static fn(): bool => false;
$imports = 0;
$countingImporter = static function () use (&$imports): void {
	$imports++;
};

$preflightCrash = caught(static fn() => (new TemplateControlledUpdateService(
	static function (): array {
		throw new RuntimeException('API unavailable during preflight.');
	},
	static fn(): array => [],
	$countingImporter,
	$validator,
	$noPolicy
))->execute('10001', $evidence));
assertOutcome(true, $preflightCrash instanceof WriteNotAttemptedException,
	'A preflight exception must be raised as WriteNotAttemptedException.');
assertOutcome('API unavailable during preflight.', $preflightCrash->getMessage(),
	'The original refusal message must be preserved.');

$builderCrash = caught(static fn() => (new TemplateControlledUpdateService(
	static fn(): array => $preflight,
	static function (): array {
		throw new RuntimeException('Immutable source hash mismatch.');
	},
	$countingImporter,
	$validator,
	$noPolicy
))->execute('10001', $evidence));
assertOutcome(true, $builderCrash instanceof WriteNotAttemptedException,
	'A candidate reconstruction failure happens before import and must be typed as not attempted.');

$identityDrift = caught(static fn() => (new TemplateControlledUpdateService(
	static fn(): array => $preflight,
	static fn(): array => ['uuid' => 'ffffffffffffffffffffffffffffffff'] + $built,
	$countingImporter,
	$validator,
	$noPolicy
))->execute('10001', $evidence));
assertOutcome(true, $identityDrift instanceof WriteNotAttemptedException,
	'A rebuilt-candidate identity mismatch must be typed as not attempted.');
assertOutcome(0, $imports, 'No pre-import refusal may reach the importer.');

$importCrash = caught(static fn() => (new TemplateControlledUpdateService(
	static fn(): array => $preflight,
	static fn(): array => $built,
	static function (): void {
		throw new ConfigurationImportException('Zabbix rejected the import.');
	},
	$validator,
	$noPolicy
))->execute('10001', $evidence));
assertOutcome(true, $importCrash instanceof ConfigurationImportException,
	'An import exception must keep its type.');
assertOutcome(false, $importCrash instanceof WriteNotAttemptedException,
	'An import exception must never be classified as not attempted.');
assertOutcome(BatchWriteOutcome::UNCERTAIN, BatchWriteOutcome::forException($importCrash),
	'An import exception must be recorded as uncertain.');

$blocked = (new TemplateControlledUpdateService(
	static fn(): array => ['status' => 'blocked_candidate', 'reason' => 'x'] + $preflight,
	static fn(): array => $built,
	$countingImporter,
	$validator,
	$noPolicy
))->execute('10001', $evidence);
assertOutcome('blocked_preflight', $blocked['status'], 'Blocked preflight results keep their result contract.');

$ok = (new TemplateControlledUpdateService(
	static fn(): array => $preflight,
	static fn(): array => $built,
	$countingImporter,
	$validator,
	$noPolicy
))->execute('10001', $evidence);
assertOutcome('updated', $ok['status'], 'The happy path still updates.');
assertOutcome($evidence, $ok['preflight_evidence_sha256'], 'The fresh evidence is still reported.');
assertOutcome(1, $imports, 'The happy path imports exactly once.');

// 4. Lock service: setup failures are typed; callback exceptions pass through.
$lockDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ztum-outcome-lock-'.bin2hex(random_bytes(6));
$lock = new TemplateOperationLockService($lockDir);
$badName = caught(static fn() => $lock->run('INVALID NAME', 'template-1', static fn() => null));
assertOutcome(true, $badName instanceof WriteNotAttemptedException,
	'Lock validation failures happen before any write and must be typed as not attempted.');
$inside = caught(static fn() => $lock->run('update', 'template-1', static function (): void {
	throw new RuntimeException('Raised after the write started.');
}));
assertOutcome(RuntimeException::class, get_class($inside),
	'Exceptions from inside the locked callback must not be reclassified.');
$contended = caught(static fn() => $lock->run('update', 'template-1', static fn() => (new TemplateOperationLockService($lockDir))
	->run('install', 'uuid-1', static fn() => null)));
assertOutcome(true, $contended instanceof LockContendedException, 'Lock contention keeps its type.');

// 5. begin() binds the persisted review mode.
$batchDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ztum-outcome-batch-'.bin2hex(random_bytes(6));
$repo = new BatchOperationRepository($batchDir);
$e1 = hash('sha256', 'reviewed-entry');
$state = $repo->create('update', [['subject' => 'template-1', 'evidence_sha256' => $e1, 'manual_override' => true]], '1');
$mismatch = caught(static fn() => $repo->begin($state['id'], 'template-1', $e1, 'update', '1', false));
assertOutcome(true, $mismatch instanceof RuntimeException && str_contains($mismatch->getMessage(), 'review mode'),
	'begin() must refuse a standard-mode request for a reviewed plan entry.');
assertOutcome('pending', $repo->load($state['id'])['entries'][0]['state'], 'A refused begin() must not claim the entry.');
$repo->begin($state['id'], 'template-1', $e1, 'update', '1', true);
assertOutcome('running', $repo->load($state['id'])['entries'][0]['state'], 'A matching review mode claims the entry.');

// 6. Controllers keep bookkeeping out of the write try block.
foreach (['actions/TemplateBatchUpdateOne.php', 'actions/TemplateInstallBatchExecuteOne.php'] as $relative) {
	$content = (string) file_get_contents($root.'/'.$relative);
	$runAt = strpos($content, 'TemplateOperationLockService())->run(');
	$tryAt = strrpos(substr($content, 0, (int) $runAt), 'try {');
	$catchAt = strpos($content, 'catch (Throwable $exception)', (int) $runAt);
	if ($runAt === false || $tryAt === false || $catchAt === false) {
		fwrite(STDERR, 'Unable to locate the write try block in '.$relative."\n");
		exit(1);
	}
	$writeBlock = substr($content, $tryAt, $catchAt - $tryAt);
	foreach (['->finish(', '->release('] as $call) {
		assertOutcome(false, str_contains($writeBlock, $call),
			$relative.' must not call '.$call.' inside the write try block.');
	}
	assertOutcome(true, str_contains($content, 'BatchWriteOutcome::forException('),
		$relative.' must classify exceptions through BatchWriteOutcome.');
	assertOutcome(true, str_contains($content, "'batch_state_error'"),
		$relative.' must report bookkeeping failures separately from the write outcome.');
}

echo "Batch write outcome classification tests passed.\n";

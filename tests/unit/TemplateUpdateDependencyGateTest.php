<?php

/*
 * Regression: an official update candidate whose host prototypes link templates that are not
 * installed locally (field case: "Azure by HTTP" 8.0-7 linking "Azure Container Apps by HTTP")
 * passed update preflight, made the operator confirm, and was only rejected by Zabbix during
 * configuration.import. Missing template-link dependencies must block the update during
 * analysis/preflight, before backup and confirmation, and must never reach the import boundary.
 */

use Modules\ZabbixTemplateUpdateManager\Service\TemplateBatchPlanService;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateControlledUpdateService;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateInstallDependencyService;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateUpdateAnalysisService;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateUpdatePreflightService;

require_once dirname(__DIR__, 2).'/src/Service/TemplateBatchPlanService.php';
require_once dirname(__DIR__, 2).'/src/Service/TemplateControlledUpdateService.php';
require_once dirname(__DIR__, 2).'/src/Service/TemplateInstallDependencyService.php';
require_once dirname(__DIR__, 2).'/src/Service/TemplateUpdateAnalysisService.php';
require_once dirname(__DIR__, 2).'/src/Service/TemplateUpdatePreflightService.php';

function assertDependencyGate($expected, $actual, string $message): void {
	if ($expected !== $actual) {
		fwrite(STDERR, $message."\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
		exit(1);
	}
}

// 1. Host-prototype template links are detected as dependencies of the isolated candidate.
$candidateTemplate = [
	'template' => 'Azure by HTTP',
	'name' => 'Azure by HTTP',
	'discovery_rules' => [[
		'name' => 'Azure Container App discovery',
		'host_prototypes' => [[
			'host' => 'Azure Container App {#NAME}',
			'templates' => [['name' => 'Azure Container Apps by HTTP']]
		], [
			'host' => 'Azure VM {#NAME}',
			'templates' => [['name' => 'Azure Virtual Machine by HTTP']]
		]]
	]]
];
$localRecords = [
	['host' => 'Azure by HTTP', 'name' => 'Azure by HTTP'],
	['host' => 'Azure Virtual Machine by HTTP', 'name' => 'Azure Virtual Machine by HTTP']
];
$dependencies = TemplateInstallDependencyService::analyze($candidateTemplate, $localRecords);
assertDependencyGate(['Azure Container Apps by HTTP', 'Azure Virtual Machine by HTTP'], $dependencies['required'],
	'Host-prototype template links must be collected as candidate dependencies.');
assertDependencyGate(['Azure Container Apps by HTTP'], $dependencies['missing'],
	'A host-prototype link to an absent template must be reported as missing.');
assertDependencyGate(false, $dependencies['complete'], 'Missing host-prototype dependencies must be incomplete.');

// 2. The readiness gate blocks before backup/confirmation and never enables writes.
$reviewReadiness = [
	'status' => 'review_backup_verified',
	'next_step' => 'confirm_manual_review',
	'candidate_for_backup' => true,
	'backup_verified' => true,
	'manual_confirmation_required' => true,
	'manual_reasons' => ['unverified_historical_baseline'],
	'blockers' => [],
	'review_flags' => ['unverified_historical_baseline'],
	'write_enabled' => false
];
$gated = TemplateUpdateAnalysisService::applyDependencyGate($reviewReadiness, $dependencies);
assertDependencyGate('blocked_dependencies', $gated['status'], 'Missing dependencies must block readiness.');
assertDependencyGate('install_dependencies', $gated['next_step'], 'The next step must point to installing prerequisites.');
assertDependencyGate(false, $gated['candidate_for_backup'], 'A dependency-blocked update must not create a rollback backup.');
assertDependencyGate(false, $gated['manual_confirmation_required'], 'A dependency-blocked update must not ask for confirmation.');
assertDependencyGate([], $gated['manual_reasons'], 'Manual review reasons must not survive a hard dependency block.');
assertDependencyGate(false, $gated['write_enabled'], 'A dependency-blocked update must never enable writes.');
assertDependencyGate(['missing_template_dependencies'], $gated['blockers'], 'The blocker must be explicit.');
assertDependencyGate(['Azure Container Apps by HTTP'], $gated['missing_dependencies'], 'Missing names must be exposed to the operator.');

$complete = ['required' => ['X'], 'installed' => ['X'], 'missing' => [], 'complete' => true];
assertDependencyGate($reviewReadiness, TemplateUpdateAnalysisService::applyDependencyGate($reviewReadiness, $complete),
	'Complete dependencies must leave readiness unchanged.');
assertDependencyGate($reviewReadiness, TemplateUpdateAnalysisService::applyDependencyGate($reviewReadiness, null),
	'Analyses without an update candidate must leave readiness unchanged.');

// 3. Preflight fails closed on missing or unresolved dependency evidence, even in reviewed mode.
$backupSha = hash('sha256', 'current-export');
$analysis = [
	'template' => [
		'templateid' => '777',
		'uuid' => 'fa58228fee8a4e34a7c6503950d1c615',
		'name' => 'Azure by HTTP',
		'technical_name' => 'Azure by HTTP',
		'vendor_version' => '7.0-7',
		'upstream_vendor_version' => '8.0-7',
		'host_count' => 0,
		'upstream' => [
			'name' => 'Azure by HTTP',
			'technical_name' => 'Azure by HTTP',
			'vendor_name' => 'Zabbix',
			'vendor_version' => '8.0-7',
			'content_sha256s' => [hash('sha256', 'content')],
			'sources' => [[
				'path' => 'templates/cloud/azure_http/template_cloud_azure_http.yaml',
				'sha256' => hash('sha256', 'raw')
			]]
		]
	],
	'comparison_error' => null,
	'upstream_source' => ['commit' => str_repeat('a', 40)],
	'source_path' => 'templates/cloud/azure_http/template_cloud_azure_http.yaml',
	'external_template_names' => [],
	'template_dependencies' => $complete,
	'update_readiness' => $reviewReadiness,
	'backup_verification' => [
		'status' => 'current_match',
		'current_match' => true,
		'latest' => ['created_at' => '2026-12-02T10:00:00Z', 'bytes' => 10, 'sha256' => $backupSha],
		'current_export' => ['bytes' => 10, 'sha256' => $backupSha]
	]
];
$noPolicy = static fn(string $id, string $uuid): bool => false;
$runPreflight = static fn(array $fixture, bool $manual = true): array
	=> (new TemplateUpdatePreflightService(static fn(string $id): array => $fixture, $noPolicy))->run('777', $manual);

$passed = $runPreflight($analysis);
assertDependencyGate('passed', $passed['status'], 'Complete dependencies must keep the reviewed path available.');

$missingFixture = $analysis;
$missingFixture['template_dependencies'] = $dependencies;
$blocked = $runPreflight($missingFixture);
assertDependencyGate('blocked_dependencies', $blocked['status'], 'Missing dependencies must block preflight even in reviewed mode.');
assertDependencyGate('missing_template_dependencies', $blocked['reason'], 'Dependency block reason must be explicit.');
assertDependencyGate(['Azure Container Apps by HTTP'], $blocked['missing_dependencies'], 'Preflight must list every missing template.');
assertDependencyGate(null, $blocked['evidence_sha256'], 'A dependency-blocked preflight must not emit write evidence.');
assertDependencyGate(false, $blocked['write_enabled'], 'A dependency-blocked preflight must never enable writes.');

$gatedFixture = $analysis;
$gatedFixture['update_readiness'] = $gated;
assertDependencyGate('blocked_dependencies', $runPreflight($gatedFixture)['status'],
	'A dependency-gated readiness must block preflight.');

$unresolved = $analysis;
unset($unresolved['template_dependencies']);
$unresolvedResult = $runPreflight($unresolved);
assertDependencyGate('blocked_candidate', $unresolvedResult['status'], 'Absent dependency evidence must fail closed.');
assertDependencyGate('template_dependencies_unresolved', $unresolvedResult['reason'], 'Absent dependency evidence must be explicit.');

// 4. Required dependencies are bound into the preflight evidence fingerprint.
$otherDependencies = $analysis;
$otherDependencies['template_dependencies'] = ['required' => ['X', 'Y'], 'installed' => ['X', 'Y'], 'missing' => [], 'complete' => true];
$otherEvidence = $runPreflight($otherDependencies)['evidence_sha256'];
assertDependencyGate(true, is_string($otherEvidence) && $otherEvidence !== $passed['evidence_sha256'],
	'A change in required template dependencies must change the preflight evidence.');

// 5. The controlled update never reaches the import boundary when dependencies are missing.
$importCalled = false;
$controlled = new TemplateControlledUpdateService(
	static fn(string $id, bool $manual): array => $runPreflight($missingFixture, $manual),
	static function (array $preflight): array {
		throw new RuntimeException('Candidate must not be built for a dependency-blocked update.');
	},
	static function (array $candidate) use (&$importCalled): void {
		$importCalled = true;
	},
	static fn(string $id, array $candidate): array => ['status' => 'validated', 'valid' => true],
	$noPolicy
);
$execution = $controlled->execute('777', (string) $passed['evidence_sha256'], true);
assertDependencyGate(false, $execution['write_performed'], 'A dependency-blocked update must report no write.');
assertDependencyGate(false, $importCalled, 'A dependency-blocked update must never call the import boundary.');

// 6. Batch preparation classifies the candidate as blocked and lists what to install.
$batch = new TemplateBatchPlanService(
	static function (string $id) use ($missingFixture, $gated): array {
		$fixture = $missingFixture;
		$fixture['update_readiness'] = $gated;
		return $fixture;
	},
	static function (array $template): array {
		throw new RuntimeException('Batch preparation must not create backups for dependency-blocked updates.');
	},
	null,
	static fn(array $analysis): array => $analysis
);
$item = $batch->build(['777'], true)['items'][0];
assertDependencyGate('blocked', $item['category'], 'Batch preparation must classify missing dependencies as Blocked.');
assertDependencyGate('blocked_dependencies', $item['readiness_status'], 'Batch item must expose the dependency readiness state.');
assertDependencyGate('missing_template_dependencies', $item['reason'], 'Batch item must expose the dependency reason.');
assertDependencyGate(['Azure Container Apps by HTTP'], $item['missing_dependencies'], 'Batch item must list missing templates.');
assertDependencyGate(false, $item['batch_manual_eligible'], 'Dependency-blocked templates must not be selectable for reviewed batch execution.');

echo "Template update dependency gate tests passed.\n";

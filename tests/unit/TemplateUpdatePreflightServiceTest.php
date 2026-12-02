<?php

use Modules\ZabbixTemplateUpdateManager\Service\TemplateUpdatePreflightService;

require_once dirname(__DIR__, 2).'/src/Service/TemplateUpdatePreflightService.php';

function assertPreflight($expected, $actual, string $message): void {
	if ($expected !== $actual) {
		fwrite(STDERR, $message."\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
		exit(1);
	}
}

$backupSha = hash('sha256', 'current-template-export');
$upstreamSourceSha = hash('sha256', 'official-upstream-yaml-bytes');
$upstreamContentSha = hash('sha256', 'canonical-template-content');
$analysis = [
	'template' => [
		'templateid' => '12345',
		'uuid' => 'f8f79082-8035-4f2a-beed-07dc788c3747',
		'name' => 'Linux by Zabbix agent',
		'technical_name' => 'Linux by Zabbix agent',
		'vendor_version' => '7.0-3',
		'upstream_vendor_version' => '7.0-8',
		'host_count' => 37,
		'upstream' => [
			'name' => 'Linux by Zabbix agent',
			'technical_name' => 'Linux by Zabbix agent',
			'vendor_name' => 'Zabbix',
			'vendor_version' => '7.0-8',
			'content_sha256s' => [$upstreamContentSha],
			'sources' => [[
				'path' => 'templates/os/linux/template_os_linux.yaml',
				'sha256' => $upstreamSourceSha
			]]
		]
	],
	'comparison_error' => null,
	'upstream_source' => [
		'commit' => '0123456789abcdef0123456789abcdef01234567'
	],
	'source_path' => 'templates/os/linux/template_os_linux.yaml',
	'template_dependencies' => [
		'required' => ['Linux by Zabbix agent active'],
		'installed' => ['Linux by Zabbix agent active'],
		'missing' => [],
		'complete' => true
	],
	'update_readiness' => [
		'status' => 'backup_verified',
		'write_enabled' => false
	],
	'backup_verification' => [
		'status' => 'current_match',
		'current_match' => true,
		'latest' => [
			'created_at' => '2026-09-15T03:00:00+00:00',
			'bytes' => 1234,
			'sha256' => $backupSha
		],
		'current_export' => [
			'bytes' => 1234,
			'sha256' => $backupSha
		]
	]
];

$service = new TemplateUpdatePreflightService(static fn(string $templateId): array => $analysis);
$result = $service->run('12345');

assertPreflight('passed', $result['status'], 'Fresh backup_verified analysis should pass preflight.');
assertPreflight(false, $result['write_enabled'], 'Passing preflight must never enable Zabbix configuration writes by itself.');
assertPreflight('controlled_update_confirmation', $result['next_step'], 'Passing preflight must advance only to explicit controlled-update confirmation.');
assertPreflight('12345', $result['template']['templateid'], 'Preflight must preserve template identity.');
assertPreflight('f8f7908280354f2abeed07dc788c3747', $result['template']['uuid'], 'Preflight must normalize the template UUID.');
assertPreflight('0123456789abcdef0123456789abcdef01234567', $result['candidate']['commit'], 'Preflight must bind the exact upstream commit.');
assertPreflight('templates/os/linux/template_os_linux.yaml', $result['candidate']['path'], 'Preflight must bind the exact upstream path.');
assertPreflight($upstreamSourceSha, $result['candidate']['source_sha256'], 'Preflight must bind the exact raw upstream source fingerprint.');
assertPreflight($upstreamContentSha, $result['candidate']['content_sha256'], 'Preflight must bind the canonical template content fingerprint.');
assertPreflight('Zabbix', $result['candidate']['vendor_name'], 'Preflight must bind upstream vendor identity.');
assertPreflight('Linux by Zabbix agent', $result['candidate']['technical_name'], 'Preflight must bind upstream technical identity.');
assertPreflight($backupSha, $result['rollback']['sha256'], 'Preflight must bind the verified rollback fingerprint.');
assertPreflight($backupSha, $result['rollback']['current_export_sha256'], 'Rollback fingerprint must match the fresh current export.');
assertPreflight(37, $result['direct_host_count'], 'Direct host count must remain impact context.');
assertPreflight(true, is_string($result['evidence_sha256']) && strlen($result['evidence_sha256']) === 64, 'Passing preflight must emit a deterministic evidence fingerprint.');

$resultAgain = $service->run('12345');
assertPreflight($result['evidence_sha256'], $resultAgain['evidence_sha256'], 'Unchanged authoritative evidence must produce the same fingerprint.');

$policyBlocked = new TemplateUpdatePreflightService(
	static fn(string $templateId): array => $analysis,
	static fn(string $templateId, string $uuid): bool => true
);
$result = $policyBlocked->run('12345');
assertPreflight('blocked_update_policy', $result['status'], 'Never update policy must block fresh preflight.');
assertPreflight('update_policy_never', $result['reason'], 'Never update policy blocker must be explicit.');
assertPreflight(false, $result['write_enabled'], 'Never update policy must never enable configuration writes.');

$policyUnavailable = new TemplateUpdatePreflightService(
	static fn(string $templateId): array => $analysis,
	static function (string $templateId, string $uuid): bool {
		throw new RuntimeException('simulated policy store failure');
	}
);
$result = $policyUnavailable->run('12345');
assertPreflight('blocked_update_policy', $result['status'], 'Unavailable policy storage must fail closed.');
assertPreflight('update_policy_unavailable', $result['reason'], 'Unavailable policy storage reason must be explicit.');

$notReady = $analysis;
$notReady['update_readiness']['status'] = 'candidate_for_backup';
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $notReady))->run('12345');
assertPreflight('blocked_readiness', $result['status'], 'Anything below backup_verified must remain blocked.');
assertPreflight(false, $result['write_enabled'], 'Blocked readiness must not enable writes.');

$badCandidate = $analysis;
$badCandidate['upstream_source']['commit'] = 'release/7.0';
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $badCandidate))->run('12345');
assertPreflight('blocked_candidate', $result['status'], 'A non-immutable upstream identity must fail closed.');

$missingCandidateIdentity = $analysis;
$missingCandidateIdentity['template']['upstream']['vendor_name'] = '';
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $missingCandidateIdentity))->run('12345');
assertPreflight('blocked_candidate', $result['status'], 'Incomplete upstream candidate identity must fail closed.');

$missingSourceFingerprint = $analysis;
unset($missingSourceFingerprint['template']['upstream']['sources']);
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $missingSourceFingerprint))->run('12345');
assertPreflight('blocked_candidate', $result['status'], 'Legacy index data without a raw source fingerprint must block controlled update.');

$ambiguousContent = $analysis;
$ambiguousContent['template']['upstream']['content_sha256s'] = [$upstreamContentSha, hash('sha256', 'variant')];
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $ambiguousContent))->run('12345');
assertPreflight('blocked_candidate', $result['status'], 'Multiple official content variants must fail closed before update.');

$staleBackup = $analysis;
$staleBackup['backup_verification']['current_export']['sha256'] = hash('sha256', 'changed-template-export');
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $staleBackup))->run('12345');
assertPreflight('blocked_backup', $result['status'], 'Rollback evidence that no longer matches LOCAL must fail closed.');

$analysisError = $analysis;
$analysisError['comparison_error'] = 'failed';
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $analysisError))->run('12345');
assertPreflight('blocked_analysis', $result['status'], 'Comparison errors must block preflight.');

$wrongTemplate = $analysis;
$wrongTemplate['template']['templateid'] = '54321';
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $wrongTemplate))->run('12345');
assertPreflight('blocked_analysis', $result['status'], 'Analysis for a different template ID must fail closed.');
assertPreflight('template_identity_mismatch', $result['reason'], 'Template identity mismatch must be explicit.');

$unexpectedWrite = $analysis;
$unexpectedWrite['update_readiness']['write_enabled'] = true;
$threw = false;
try {
	(new TemplateUpdatePreflightService(static fn(string $templateId): array => $unexpectedWrite))->run('12345');
}
catch (RuntimeException $exception) {
	$threw = true;
}
assertPreflight(true, $threw, 'Preflight must reject readiness that unexpectedly enables writes.');

$threw = false;
try {
	$service->run('../12345');
}
catch (RuntimeException $exception) {
	$threw = true;
}
assertPreflight(true, $threw, 'Preflight must validate template IDs independently.');


$reviewed = $analysis;
$reviewed['update_readiness'] = [
	'status' => 'review_backup_verified',
	'write_enabled' => false,
	'manual_confirmation_required' => true,
	'manual_reasons' => ['local_customization_overwrite', 'high_technical_risk']
];
$reviewedService = new TemplateUpdatePreflightService(static fn(string $templateId): array => $reviewed);
$result = $reviewedService->run('12345');
assertPreflight('blocked_readiness', $result['status'], 'Reviewed update path must not pass without explicit manual override mode.');
assertPreflight('manual_override_required', $result['reason'], 'Missing manual override must be explicit.');

$result = $reviewedService->run('12345', true);
assertPreflight('passed', $result['status'], 'Reviewed update path may pass after explicit manual override selection and verified rollback evidence.');
assertPreflight(true, $result['manual_override'], 'Passing reviewed preflight must bind manual override into evidence.');
assertPreflight(
	['local_customization_overwrite', 'high_technical_risk'],
	$result['manual_reasons'],
	'Passing reviewed preflight must bind the exact reviewed reasons.'
);
assertPreflight(
	false,
	hash_equals($service->run('12345')['evidence_sha256'], $result['evidence_sha256']),
	'Reviewed and standard preflight modes must produce different evidence fingerprints.'
);

$malformedReview = $reviewed;
$malformedReview['update_readiness']['manual_reasons'] = [];
$result = (new TemplateUpdatePreflightService(static fn(string $templateId): array => $malformedReview))->run('12345', true);
assertPreflight('blocked_readiness', $result['status'], 'Malformed reviewed readiness evidence must fail closed.');
assertPreflight('invalid_manual_review_evidence', $result['reason'], 'Malformed reviewed readiness reason must be explicit.');

echo "TemplateUpdatePreflightService tests passed.\n";

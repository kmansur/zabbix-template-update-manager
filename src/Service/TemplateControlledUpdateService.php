<?php

namespace Modules\ZabbixTemplateUpdateManager\Service;

use Modules\ZabbixTemplateUpdateManager\Exception\WriteNotAttemptedException;
use Modules\ZabbixTemplateUpdateManager\Repository\TemplateUpdatePolicyRepository;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__).'/Exception/WriteNotAttemptedException.php';
require_once dirname(__DIR__).'/Repository/TemplateUpdatePolicyRepository.php';
require_once __DIR__.'/TemplateConfigurationImportService.php';
require_once __DIR__.'/TemplatePostUpdateValidationService.php';
require_once __DIR__.'/TemplateUpdateCandidateService.php';
require_once __DIR__.'/TemplateUpdatePreflightService.php';

/**
 * Executes one controlled official-template update after a fresh preflight.
 *
 * The caller must provide the evidence fingerprint shown during explicit user
 * confirmation. This service reruns preflight immediately before the write and
 * rejects stale evidence before building/importing the candidate.
 */
final class TemplateControlledUpdateService {

	private const READY_TO_IMPORT = '__ready_to_import';

	private $preflightRunner;
	private $candidateBuilder;
	private $importer;
	private $validator;
	private $policyChecker;

	public function __construct(
		?callable $preflightRunner = null,
		?callable $candidateBuilder = null,
		?callable $importer = null,
		?callable $validator = null,
		?callable $policyChecker = null
	) {
		$this->preflightRunner = $preflightRunner ?? static fn(string $templateId, bool $manualOverride = false): array
			=> (new TemplateUpdatePreflightService())->run($templateId, $manualOverride);
		$this->candidateBuilder = $candidateBuilder ?? static fn(array $preflight): array
			=> (new TemplateUpdateCandidateService())->build($preflight);
		$this->importer = $importer ?? static function (array $candidate): void {
			(new TemplateConfigurationImportService())->import(
				(string) ($candidate['source'] ?? ''),
				(string) ($candidate['format'] ?? 'json')
			);
		};
		$this->validator = $validator ?? static fn(string $templateId, array $candidate): array
			=> (new TemplatePostUpdateValidationService())->validate($templateId, $candidate);
		$this->policyChecker = $policyChecker ?? static fn(string $templateId, string $uuid): bool
			=> (new TemplateUpdatePolicyRepository())->isNeverUpdate($templateId, $uuid);
	}

	public function execute(
		string $templateId,
		string $expectedEvidenceSha256,
		bool $manualOverride = false,
		bool $localOverwriteConfirmed = true,
		bool $conflictsConfirmed = false
	): array {
		// Everything before the import is a refusal with no configuration write.
		// Typing it lets batch callers distinguish a safe stop from an uncertain write.
		try {
			$prepared = $this->prepareWrite(
				$templateId,
				$expectedEvidenceSha256,
				$manualOverride,
				$localOverwriteConfirmed,
				$conflictsConfirmed
			);
		}
		catch (Throwable $exception) {
			throw WriteNotAttemptedException::wrap($exception);
		}

		if (($prepared['status'] ?? null) !== self::READY_TO_IMPORT) {
			return $prepared;
		}

		$templateId = (string) $prepared['template_id'];
		$preflight = $prepared['preflight'];
		$candidate = $prepared['candidate'];
		$freshEvidence = (string) $prepared['fresh_evidence'];

		($this->importer)($candidate);

		try {
			$validation = ($this->validator)($templateId, $candidate);
			if (!is_array($validation)) {
				throw new RuntimeException('Post-update validation returned an invalid result.');
			}
		}
		catch (Throwable $exception) {
			error_log(sprintf(
				'[Zabbix Template Update Manager] Post-update validation failed after import for template %s: %s',
				$templateId,
				$exception->getMessage()
			));
			$validation = [
				'status' => 'validation_error',
				'valid' => false,
				'reasons' => ['validation_exception'],
				'expected_version' => (string) ($candidate['vendor_version'] ?? ''),
				'installed_version' => '',
				'content_status' => 'not_available',
				'remaining_changes' => -1
			];
		}

		return [
			'status' => !empty($validation['valid']) ? 'updated' : 'validation_failed',
			'write_performed' => true,
			'reason' => !empty($validation['valid']) ? null : 'post_update_validation_failed',
			'preflight_status' => 'passed',
			'preflight_evidence_sha256' => $freshEvidence,
			'manual_override' => !empty($preflight['manual_override']),
			'manual_reasons' => is_array($preflight['manual_reasons'] ?? null) ? $preflight['manual_reasons'] : [],
			'rollback_sha256' => (string) ($preflight['rollback']['sha256'] ?? ''),
			'candidate' => [
				'commit' => (string) ($candidate['commit'] ?? ''),
				'path' => (string) ($candidate['path'] ?? ''),
				'source_sha256' => (string) ($candidate['source_sha256'] ?? ''),
				'content_sha256' => (string) ($candidate['content_sha256'] ?? ''),
				'uuid' => (string) ($candidate['uuid'] ?? ''),
				'vendor_version' => (string) ($candidate['vendor_version'] ?? ''),
				'import_sha256' => (string) ($candidate['import_sha256'] ?? '')
			],
			'validation' => $validation
		];
	}

	/**
	 * Fresh preflight, evidence, policy and candidate checks. Runs strictly before
	 * the import boundary and never writes Zabbix configuration.
	 */
	private function prepareWrite(
		string $templateId,
		string $expectedEvidenceSha256,
		bool $manualOverride,
		bool $localOverwriteConfirmed,
		bool $conflictsConfirmed
	): array {
		$templateId = trim($templateId);
		$expectedEvidenceSha256 = strtolower(trim($expectedEvidenceSha256));

		if ($templateId === '' || !ctype_digit($templateId) || (int) $templateId <= 0) {
			throw new RuntimeException('A valid numeric template ID is required for controlled update.');
		}
		if (!preg_match('/^[a-f0-9]{64}$/', $expectedEvidenceSha256)) {
			throw new RuntimeException('A valid preflight evidence fingerprint is required for controlled update.');
		}

		$preflight = ($this->preflightRunner)($templateId, $manualOverride);
		if (!is_array($preflight)) {
			throw new RuntimeException('Fresh update preflight returned an invalid result.');
		}

		if (($preflight['status'] ?? null) !== 'passed') {
			return [
				'status' => 'blocked_preflight',
				'write_performed' => false,
				'reason' => (string) ($preflight['reason'] ?? 'preflight_not_passed'),
				'preflight_status' => (string) ($preflight['status'] ?? 'unknown'),
				'preflight' => $preflight,
				'candidate' => null,
				'validation' => null
			];
		}

		if (!empty($preflight['write_enabled'])) {
			throw new RuntimeException('Preflight must remain a non-write evidence gate.');
		}

		if ($manualOverride
				&& in_array('local_customization_overwrite', (array) ($preflight['manual_reasons'] ?? []), true)
				&& !$localOverwriteConfirmed) {
			return [
				'status' => 'blocked_manual_confirmation',
				'write_performed' => false,
				'reason' => 'local_overwrite_confirmation_required',
				'preflight_status' => 'passed',
				'preflight' => $preflight,
				'candidate' => null,
				'validation' => null
			];
		}

		if ($manualOverride
				&& in_array('confirmed_three_way_conflict', (array) ($preflight['manual_reasons'] ?? []), true)
				&& !$conflictsConfirmed) {
			return [
				'status' => 'blocked_manual_confirmation',
				'write_performed' => false,
				'reason' => 'conflict_confirmation_required',
				'preflight_status' => 'passed',
				'preflight' => $preflight,
				'candidate' => null,
				'validation' => null
			];
		}

		$freshEvidence = strtolower(trim((string) ($preflight['evidence_sha256'] ?? '')));
		if (!preg_match('/^[a-f0-9]{64}$/', $freshEvidence)
				|| !hash_equals($expectedEvidenceSha256, $freshEvidence)) {
			return [
				'status' => 'blocked_evidence_changed',
				'write_performed' => false,
				'reason' => 'preflight_evidence_changed',
				'preflight_status' => 'passed',
				'preflight' => $preflight,
				'candidate' => null,
				'validation' => null
			];
		}

		$preflightTemplate = is_array($preflight['template'] ?? null) ? $preflight['template'] : [];
		$preflightUuid = (string) ($preflightTemplate['uuid'] ?? '');

		try {
			if (($this->policyChecker)($templateId, $preflightUuid)) {
				return [
					'status' => 'blocked_update_policy',
					'write_performed' => false,
					'reason' => 'update_policy_never',
					'preflight_status' => 'passed',
					'preflight' => $preflight,
					'candidate' => null,
					'validation' => null
				];
			}
		}
		catch (Throwable $exception) {
			return [
				'status' => 'blocked_update_policy',
				'write_performed' => false,
				'reason' => 'update_policy_unavailable',
				'preflight_status' => 'passed',
				'preflight' => $preflight,
				'candidate' => null,
				'validation' => null
			];
		}

		$candidate = ($this->candidateBuilder)($preflight);
		if (!is_array($candidate)) {
			throw new RuntimeException('Update candidate builder returned an invalid result.');
		}

		$this->assertCandidateMatchesPreflight($candidate, $preflight);

		return [
			'status' => self::READY_TO_IMPORT,
			'template_id' => $templateId,
			'preflight' => $preflight,
			'candidate' => $candidate,
			'fresh_evidence' => $freshEvidence
		];
	}

	private function assertCandidateMatchesPreflight(array $candidate, array $preflight): void {
		$expected = is_array($preflight['candidate'] ?? null) ? $preflight['candidate'] : [];

		foreach (['commit', 'path', 'source_sha256', 'content_sha256', 'uuid', 'name', 'technical_name', 'vendor_name', 'vendor_version'] as $field) {
			if ((string) ($candidate[$field] ?? '') !== (string) ($expected[$field] ?? '')) {
				throw new RuntimeException('The rebuilt update candidate does not match the fresh preflight identity.');
			}
		}

		if (!preg_match('/^[a-f0-9]{64}$/', (string) ($candidate['source_sha256'] ?? ''))
				|| !preg_match('/^[a-f0-9]{64}$/', (string) ($candidate['content_sha256'] ?? ''))
				|| !preg_match('/^[a-f0-9]{64}$/', (string) ($candidate['import_sha256'] ?? ''))
				|| !is_string($candidate['source'] ?? null)
				|| $candidate['source'] === '') {
			throw new RuntimeException('The rebuilt update candidate content evidence is invalid.');
		}
	}
}

<?php

namespace Modules\ZabbixTemplateUpdateManager\Service;

use Modules\ZabbixTemplateUpdateManager\Repository\TemplateUpdatePolicyRepository;
use RuntimeException;
use Throwable;

require_once dirname(__DIR__).'/Repository/TemplateUpdatePolicyRepository.php';
require_once __DIR__.'/TemplateUpdateAnalysisService.php';

/**
 * Recomputes the complete update analysis and converts it into deterministic
 * evidence for the controlled update gate.
 *
 * This service never enables or performs a Zabbix configuration write. A
 * passing result only proves that the current prerequisites were freshly
 * re-evaluated and that the rollback artifact still matches LOCAL.
 */
final class TemplateUpdatePreflightService {

	private $analyzer;
	private $policyChecker;

	public function __construct(?callable $analyzer = null, ?callable $policyChecker = null) {
		$this->analyzer = $analyzer ?? static fn(string $templateId): array
			=> (new TemplateUpdateAnalysisService())->analyze($templateId);
		$this->policyChecker = $policyChecker ?? static fn(string $templateId, string $uuid): bool
			=> (new TemplateUpdatePolicyRepository())->isNeverUpdate($templateId, $uuid);
	}

	public function run(string $templateId, bool $manualOverride = false): array {
		$templateId = trim($templateId);
		if ($templateId === '' || !ctype_digit($templateId) || (int) $templateId <= 0) {
			throw new RuntimeException('A valid numeric template ID is required for update preflight.');
		}

		$analysis = ($this->analyzer)($templateId);
		if (!is_array($analysis)) {
			throw new RuntimeException('Update analysis returned an invalid result.');
		}

		$result = [
			'status' => 'blocked_analysis',
			'write_enabled' => false,
			'next_step' => 'resolve_analysis',
			'reason' => 'analysis_unavailable',
			'template' => null,
			'candidate' => null,
			'rollback' => null,
			'direct_host_count' => 0,
			'evidence_sha256' => null,
			'manual_override' => false,
			'manual_reasons' => [],
			'missing_dependencies' => []
		];

		$template = is_array($analysis['template'] ?? null) ? $analysis['template'] : null;
		if ($template !== null) {
			$result['template'] = [
				'templateid' => (string) ($template['templateid'] ?? ''),
				'uuid' => self::normalizeUuid((string) ($template['uuid'] ?? '')),
				'name' => (string) ($template['name'] ?? ''),
				'technical_name' => (string) ($template['technical_name'] ?? ''),
				'installed_version' => (string) ($template['vendor_version'] ?? ''),
				'available_version' => (string) ($template['upstream_vendor_version'] ?? '')
			];
			$result['direct_host_count'] = max(0, (int) ($template['host_count'] ?? 0));
		}

		if (($analysis['comparison_error'] ?? null) !== null || $template === null) {
			return $result;
		}

		if ($result['template']['templateid'] !== $templateId
				|| !preg_match('/^[a-f0-9]{32}$/', $result['template']['uuid'])) {
			$result['reason'] = 'template_identity_mismatch';
			return $result;
		}

		try {
			if (($this->policyChecker)($templateId, $result['template']['uuid'])) {
				$result['status'] = 'blocked_update_policy';
				$result['next_step'] = 'allow_updates';
				$result['reason'] = 'update_policy_never';
				return $result;
			}
		}
		catch (Throwable $exception) {
			$result['status'] = 'blocked_update_policy';
			$result['next_step'] = 'resolve_update_policy';
			$result['reason'] = 'update_policy_unavailable';
			return $result;
		}

		$readiness = is_array($analysis['update_readiness'] ?? null)
			? $analysis['update_readiness']
			: null;
		$readinessStatus = (string) ($readiness['status'] ?? 'unavailable');

		$dependencies = is_array($analysis['template_dependencies'] ?? null)
			? $analysis['template_dependencies']
			: null;
		if ($readinessStatus === 'blocked_dependencies'
				|| ($dependencies !== null && empty($dependencies['complete']))) {
			$missing = is_array($dependencies['missing'] ?? null)
				? $dependencies['missing']
				: (is_array($readiness['missing_dependencies'] ?? null) ? $readiness['missing_dependencies'] : []);
			$result['status'] = 'blocked_dependencies';
			$result['next_step'] = 'install_dependencies';
			$result['reason'] = 'missing_template_dependencies';
			$result['missing_dependencies'] = self::sortedNames($missing);
			return $result;
		}

		$manualRequired = !empty($readiness['manual_confirmation_required']);
		$manualReasons = is_array($readiness['manual_reasons'] ?? null)
			? array_values(array_map('strval', $readiness['manual_reasons']))
			: [];

		if ($readiness === null
				|| !in_array($readinessStatus, ['backup_verified', 'review_backup_verified'], true)) {
			$result['status'] = 'blocked_readiness';
			$result['next_step'] = 'resolve_readiness';
			$result['reason'] = 'readiness_'.$readinessStatus;
			return $result;
		}

		if ($readinessStatus === 'review_backup_verified'
				&& (!$manualRequired || $manualReasons === [])) {
			$result['status'] = 'blocked_readiness';
			$result['next_step'] = 'resolve_readiness';
			$result['reason'] = 'invalid_manual_review_evidence';
			return $result;
		}

		if ($readinessStatus === 'review_backup_verified' && !$manualOverride) {
			$result['status'] = 'blocked_readiness';
			$result['next_step'] = 'confirm_manual_review';
			$result['reason'] = 'manual_override_required';
			$result['manual_reasons'] = $manualReasons;
			return $result;
		}

		if ($readinessStatus === 'backup_verified') {
			$manualOverride = false;
			$manualRequired = false;
			$manualReasons = [];
		}

		if (!empty($readiness['write_enabled'])) {
			throw new RuntimeException('Readiness unexpectedly enabled configuration writes.');
		}

		$result['manual_override'] = $manualOverride && $manualRequired;
		$result['manual_reasons'] = $manualReasons;

		$candidate = $this->candidateDescriptor($analysis, $template);
		if ($candidate === null) {
			$result['status'] = 'blocked_candidate';
			$result['next_step'] = 'resolve_candidate_identity';
			$result['reason'] = 'candidate_identity_unresolved';
			return $result;
		}

		// Fail closed: the dependency audit must have run and resolved every template link.
		if ($dependencies === null || !is_array($dependencies['required'] ?? null)) {
			$result['status'] = 'blocked_candidate';
			$result['next_step'] = 'resolve_candidate_identity';
			$result['reason'] = 'template_dependencies_unresolved';
			return $result;
		}
		$requiredDependencies = self::sortedNames($dependencies['required']);

		$rollback = $this->rollbackDescriptor($analysis);
		if ($rollback === null) {
			$result['status'] = 'blocked_backup';
			$result['next_step'] = 'reverify_backup';
			$result['reason'] = 'rollback_evidence_unresolved';
			return $result;
		}

		$result['candidate'] = $candidate;
		$result['rollback'] = $rollback;

		$evidence = [
			'schema_version' => 6,
			'templateid' => $result['template']['templateid'],
			'uuid' => $result['template']['uuid'],
			'installed_version' => $result['template']['installed_version'],
			'available_version' => $result['template']['available_version'],
			'upstream_commit' => $candidate['commit'],
			'upstream_path' => $candidate['path'],
			'upstream_source_sha256' => $candidate['source_sha256'],
			'upstream_content_sha256' => $candidate['content_sha256'],
			'upstream_name' => $candidate['name'],
			'upstream_technical_name' => $candidate['technical_name'],
			'upstream_vendor_name' => $candidate['vendor_name'],
			'external_template_names' => $candidate['external_template_names'],
			'template_dependencies' => $requiredDependencies,
			'rollback_sha256' => $rollback['sha256'],
			'current_export_sha256' => $rollback['current_export_sha256'],
			'direct_host_count' => $result['direct_host_count'],
			'manual_override' => $result['manual_override'],
			'manual_reasons' => $result['manual_reasons']
		];

		$encoded = json_encode($evidence, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		if (!is_string($encoded)) {
			throw new RuntimeException('Unable to encode update preflight evidence.');
		}

		$result['status'] = 'passed';
		$result['next_step'] = 'controlled_update_confirmation';
		$result['reason'] = null;
		$result['evidence_sha256'] = hash('sha256', $encoded);

		return $result;
	}

	private function candidateDescriptor(array $analysis, array $template): ?array {
		$source = is_array($analysis['upstream_source'] ?? null) ? $analysis['upstream_source'] : [];
		$upstream = is_array($template['upstream'] ?? null) ? $template['upstream'] : [];
		$commit = strtolower(trim((string) ($source['commit'] ?? '')));
		$path = trim((string) ($analysis['source_path'] ?? ''));
		$uuid = self::normalizeUuid((string) ($template['uuid'] ?? ''));
		$availableVersion = trim((string) ($template['upstream_vendor_version'] ?? ''));
		$name = trim((string) ($upstream['name'] ?? ''));
		$technicalName = trim((string) ($upstream['technical_name'] ?? ''));
		$vendorName = trim((string) ($upstream['vendor_name'] ?? ''));
		$hashes = is_array($upstream['content_sha256s'] ?? null) ? $upstream['content_sha256s'] : [];
		$hashes = array_values(array_unique(array_map(
			static fn($hash): string => strtolower(trim((string) $hash)),
			$hashes
		)));
		$contentSha256 = count($hashes) === 1 ? $hashes[0] : '';

		$sourceSha256 = '';
		$sources = is_array($upstream['sources'] ?? null) ? $upstream['sources'] : [];
		foreach ($sources as $source) {
			if (!is_array($source) || (string) ($source['path'] ?? '') !== $path) {
				continue;
			}
			$sourceSha256 = strtolower(trim((string) ($source['sha256'] ?? '')));
			break;
		}

		$externalTemplateNames = is_array($analysis['external_template_names'] ?? null)
			? array_values(array_unique(array_filter(array_map(
				static fn($name): string => trim((string) $name),
				$analysis['external_template_names']
			), static fn(string $name): bool => $name !== '')))
			: [];
		sort($externalTemplateNames, SORT_NATURAL | SORT_FLAG_CASE);

		if (!preg_match('/^[a-f0-9]{40}$/', $commit)
				|| !self::isSafeTemplatePath($path)
				|| !preg_match('/^[a-f0-9]{32}$/', $uuid)
				|| !preg_match('/^[a-f0-9]{64}$/', $sourceSha256)
				|| !preg_match('/^[a-f0-9]{64}$/', $contentSha256)
				|| $availableVersion === ''
				|| $name === ''
				|| $technicalName === ''
				|| $vendorName === '') {
			return null;
		}

		return [
			'commit' => $commit,
			'path' => $path,
			'external_template_names' => $externalTemplateNames,
			'source_sha256' => $sourceSha256,
			'content_sha256' => $contentSha256,
			'uuid' => $uuid,
			'name' => $name,
			'technical_name' => $technicalName,
			'vendor_name' => $vendorName,
			'vendor_version' => $availableVersion
		];
	}

	private function rollbackDescriptor(array $analysis): ?array {
		$verification = is_array($analysis['backup_verification'] ?? null)
			? $analysis['backup_verification']
			: [];
		$latest = is_array($verification['latest'] ?? null) ? $verification['latest'] : [];
		$currentExport = is_array($verification['current_export'] ?? null)
			? $verification['current_export']
			: [];

		$storedSha = strtolower(trim((string) ($latest['sha256'] ?? '')));
		$currentSha = strtolower(trim((string) ($currentExport['sha256'] ?? '')));
		$createdAt = trim((string) ($latest['created_at'] ?? ''));
		$bytes = (int) ($latest['bytes'] ?? -1);
		$currentBytes = (int) ($currentExport['bytes'] ?? -2);

		if (($verification['status'] ?? null) !== 'current_match'
				|| empty($verification['current_match'])
				|| !preg_match('/^[a-f0-9]{64}$/', $storedSha)
				|| !preg_match('/^[a-f0-9]{64}$/', $currentSha)
				|| !hash_equals($storedSha, $currentSha)
				|| $bytes < 1
				|| $bytes !== $currentBytes) {
			return null;
		}

		return [
			'created_at' => $createdAt,
			'bytes' => $bytes,
			'sha256' => $storedSha,
			'current_export_sha256' => $currentSha
		];
	}

	private static function isSafeTemplatePath(string $path): bool {
		if ($path === '' || !str_starts_with($path, 'templates/') || !str_ends_with($path, '.yaml')) {
			return false;
		}

		foreach (explode('/', $path) as $segment) {
			if ($segment === '' || $segment === '.' || $segment === '..') {
				return false;
			}
		}

		return true;
	}

	private static function sortedNames(array $names): array {
		$names = array_values(array_unique(array_filter(array_map(
			static fn($name): string => trim((string) $name),
			$names
		), static fn(string $name): bool => $name !== '')));
		sort($names, SORT_NATURAL | SORT_FLAG_CASE);

		return $names;
	}

	private static function normalizeUuid(string $uuid): string {
		return strtolower(str_replace('-', '', trim($uuid)));
	}
}

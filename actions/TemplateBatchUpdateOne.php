<?php

namespace Modules\ZabbixTemplateUpdateManager\Actions;

use CController;
use CControllerResponseData;
use CWebUser;
use Modules\ZabbixTemplateUpdateManager\Repository\BatchOperationRepository;
use Modules\ZabbixTemplateUpdateManager\Exception\ZtumException;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateControlledUpdateService;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateOperationLockService;
use Modules\ZabbixTemplateUpdateManager\Service\TemplateOperationHistoryService;
use Modules\ZabbixTemplateUpdateManager\Support\BatchWriteOutcome;
use Throwable;

require_once dirname(__DIR__).'/src/Exception/ZtumException.php';
require_once dirname(__DIR__).'/src/Repository/BatchOperationRepository.php';
require_once dirname(__DIR__).'/src/Service/TemplateControlledUpdateService.php';
require_once dirname(__DIR__).'/src/Service/TemplateOperationLockService.php';
require_once dirname(__DIR__).'/src/Service/TemplateOperationHistoryService.php';
require_once dirname(__DIR__).'/src/Support/BatchWriteOutcome.php';

/**
 * Executes exactly one previously prepared Ready template.
 *
 * Batch sequencing lives in the browser so cumulative batch duration never
 * occupies one reverse-proxy request. The controlled update service still
 * reruns fresh preflight, verifies bound evidence and owns fail-closed
 * semantics for this template.
 */
class TemplateBatchUpdateOne extends CController {

	protected function checkInput(): bool {
		$ret = $this->validateInput([
			'templateid' => 'required|id',
			'evidence_sha256' => 'required|string',
			'confirm' => 'required|in 1',
			'operation_id' => 'required|string',
			'manual_override' => 'in 1'
		]);

		if ($ret) {
			$evidence = strtolower(trim((string) $this->getInput('evidence_sha256')));
			$operationId = strtolower(trim((string) $this->getInput('operation_id')));
			$ret = preg_match('/^[a-f0-9]{64}$/', $evidence) === 1
				&& preg_match('/^[a-f0-9]{32}$/', $operationId) === 1;
		}

		if (!$ret) {
			$this->setResponse(
				(new CControllerResponseData([
					'main_block' => json_encode([
						'ok' => false,
						'result' => null,
						'error_code' => 'invalid_request',
						'error' => _('Invalid single-template update execution request.')
					], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
				]))->disableView()
			);
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return $this->getUserType() === USER_TYPE_SUPER_ADMIN;
	}

	protected function doAction(): void {
		$templateId = (string) $this->getInput('templateid');
		$evidence = strtolower(trim((string) $this->getInput('evidence_sha256')));
		$operationId = strtolower(trim((string) $this->getInput('operation_id')));
		$output = ['ok' => false, 'result' => null, 'error_code' => null, 'error' => null];

		$operationException = null;
		$result = null;
		$subject = 'template-'.$templateId;

		$batchRepo = new BatchOperationRepository();
		$batchStarted = false;

		// Phase 1: claim the persisted entry and run the controlled write.
		// Batch bookkeeping is deliberately outside this try so a state-store
		// failure after a successful write can never be reported as a failed write.
		try {
			$manualOverride = (string) $this->getInput('manual_override', '') === '1';
			$batchRepo->begin($operationId, $subject, $evidence, 'update', (string) (CWebUser::$data['userid'] ?? ''), $manualOverride);
			$batchStarted = true;
			$result = (new TemplateOperationLockService())->run(
				'update',
				$subject,
				static fn(): array => (new TemplateControlledUpdateService())->execute(
					$templateId,
					$evidence,
					$manualOverride,
					true,
					true
				)
			);
		}
		catch (Throwable $exception) {
			$operationException = $exception;
			error_log(sprintf(
				'[Zabbix Template Update Manager] Request-bounded batch update failed for %s: %s',
				$subject,
				$exception->getMessage()
			));
		}

		// Phase 2: record the outcome in the persisted plan.
		if ($batchStarted) {
			$outcome = $operationException === null
				? BatchWriteOutcome::forResult(is_array($result) ? $result : null, 'updated')
				: BatchWriteOutcome::forException($operationException);
			$errorCode = $operationException instanceof ZtumException
				? $operationException->getMachineCode()
				: ($operationException !== null ? 'unexpected_error' : null);

			try {
				if ($outcome === BatchWriteOutcome::RELEASE) {
					// Lock contention happens before preflight/import: no write was attempted,
					// so the entry returns to pending and the same plan can be resumed.
					$batchRepo->release($operationId, $subject);
				}
				else {
					$batchRepo->finish(
						$operationId,
						$subject,
						$outcome,
						is_array($result) ? (string) ($result['status'] ?? '') : null,
						$errorCode
					);
				}
			}
			catch (Throwable $batchException) {
				// The entry stays running, so begin() refuses later entries (fail closed).
				$output['batch_state_error'] = true;
				error_log('[Zabbix Template Update Manager] Unable to finalize persisted update batch state: '.$batchException->getMessage());
			}
		}

		if ($operationException === null) {
			$output['ok'] = true;
			$output['result'] = $result;
		}
		else {
			$output['error_code'] = $operationException instanceof ZtumException
				? $operationException->getMachineCode()
				: 'unexpected_error';
			$output['write_not_attempted'] = BatchWriteOutcome::forException($operationException) !== BatchWriteOutcome::UNCERTAIN;
			$output['error'] = $operationException->getMessage() !== ''
				? $operationException->getMessage()
				: _('Unable to complete this controlled update request. Inspect the local template state before retrying.');
		}

		(new TemplateOperationHistoryService())->recordBestEffort(
			'update',
			'template-'.$templateId,
			$output['result'],
			$operationException,
			(string) (CWebUser::$data['userid'] ?? '')
		);

		$this->setResponse(
			(new CControllerResponseData([
				'main_block' => json_encode(
					$output,
					JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
				)
			]))->disableView()
		);
	}
}

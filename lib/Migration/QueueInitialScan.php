<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\Migration;

use OCA\ContentCredentials\AppInfo\Application;
use OCA\ContentCredentials\BackgroundJob\InitialScanJob;
use OCA\ContentCredentials\Service\CredentialService;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Queues the background scan of all existing files on first install, and again on upgrades
 * that change how results are computed (CredentialService::SUMMARY_VERSION), so stored
 * results from older versions get redone. Files with a current result are skipped by the job.
 */
class QueueInitialScan implements IRepairStep {
	private const KEY_VERSION = 'initial_scan_summary_version';

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Queue Content Credentials scan of existing files';
	}

	public function run(IOutput $output): void {
		$scannedWith = $this->appConfig->getValueInt(Application::APP_ID, self::KEY_VERSION, 0);
		$neverQueued = !$this->appConfig->hasKey(Application::APP_ID, InitialScanJob::KEY_DONE);
		if (!$neverQueued && $scannedWith >= CredentialService::SUMMARY_VERSION) {
			return;
		}
		$this->appConfig->setValueInt(Application::APP_ID, self::KEY_VERSION, CredentialService::SUMMARY_VERSION);
		$this->appConfig->deleteKey(Application::APP_ID, InitialScanJob::KEY_USER);
		$this->appConfig->setValueBool(Application::APP_ID, InitialScanJob::KEY_DONE, false);
		$output->info('Existing files will be (re)scanned for Content Credentials by the next cron runs.');
	}
}

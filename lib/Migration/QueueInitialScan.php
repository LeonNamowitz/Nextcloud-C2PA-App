<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\Migration;

use OCA\ContentCredentials\AppInfo\Application;
use OCA\ContentCredentials\BackgroundJob\InitialScanJob;
use OCP\IAppConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Queues the one-time scan of all existing files on first install
 * (and on upgrade from versions that did not have it).
 */
class QueueInitialScan implements IRepairStep {
	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function getName(): string {
		return 'Queue Content Credentials scan of existing files';
	}

	public function run(IOutput $output): void {
		if ($this->appConfig->hasKey(Application::APP_ID, InitialScanJob::KEY_DONE)) {
			return;
		}
		$this->appConfig->setValueBool(Application::APP_ID, InitialScanJob::KEY_DONE, false);
		$output->info('Existing files will be scanned for Content Credentials by the next cron runs.');
	}
}

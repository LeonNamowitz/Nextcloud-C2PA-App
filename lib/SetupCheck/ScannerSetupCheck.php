<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Content Credentials for Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContentCredentials\SetupCheck;

use OCA\ContentCredentials\AppInfo\Application;
use OCA\ContentCredentials\Service\Scanner;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/** Shown under Administration settings → Overview. */
class ScannerSetupCheck implements ISetupCheck {
	public function __construct(
		private Scanner $scanner,
		private IL10N $l10n,
	) {
	}

	public function getCategory(): string {
		return 'system';
	}

	public function getName(): string {
		return $this->l10n->t('Content Credentials scanner');
	}

	public function run(): SetupResult {
		try {
			$v = $this->scanner->version();
			return SetupResult::success($this->l10n->t('%1$s %2$s (%3$s) is working.', [$v['tool'], $v['version'], $v['sdk']]));
		} catch (\Throwable $e) {
			return SetupResult::error($this->l10n->t('The c2pa-scan binary of the %1$s app cannot be run: %2$s', [Application::APP_ID, $e->getMessage()]));
		}
	}
}

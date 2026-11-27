<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\Migration;

use OCA\ContentCredentials\Service\CredentialService;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IMetadataValueWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Declares our metadata keys. EDIT_FORBIDDEN makes sure users cannot forge a "valid"
 * badge by PROPPATCHing nc:metadata-c2pa-state on their own files.
 */
class InitMetadataKeys implements IRepairStep {
	public function __construct(
		private IFilesMetadataManager $metadataManager,
	) {
	}

	public function getName(): string {
		return 'Register Content Credentials file metadata keys';
	}

	public function run(IOutput $output): void {
		foreach ([CredentialService::KEY_STATE, CredentialService::KEY_SUMMARY] as $key) {
			$this->metadataManager->initMetadata(
				$key,
				IMetadataValueWrapper::TYPE_STRING,
				false,
				IMetadataValueWrapper::EDIT_FORBIDDEN,
			);
		}
	}
}

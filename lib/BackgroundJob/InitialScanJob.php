<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\BackgroundJob;

use OCA\ContentCredentials\AppInfo\Application;
use OCA\ContentCredentials\Service\CredentialService;
use OCA\ContentCredentials\Service\Scanner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMovableMount;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\IAppConfig;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * Scans all existing files once after the app was installed (queued by the QueueInitialScan
 * repair step). Works through the users in chunks of a few minutes per cron run and resumes
 * where it stopped; files that already have an up to date result are skipped cheaply.
 *
 * Re-run it with: occ config:app:set contentcredentials initial_scan_done --value=false --type=boolean
 */
class InitialScanJob extends TimedJob {
	private const TIME_BUDGET = 240;
	public const KEY_DONE = 'initial_scan_done';
	public const KEY_USER = 'initial_scan_user';

	public function __construct(
		ITimeFactory $time,
		private IAppConfig $appConfig,
		private IUserManager $userManager,
		private IRootFolder $rootFolder,
		private IFilesMetadataManager $metadataManager,
		private Scanner $scanner,
		private CredentialService $credentials,
		private LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(60);
	}

	protected function run($argument): void {
		if ($this->appConfig->getValueBool(Application::APP_ID, self::KEY_DONE, true)) {
			return;
		}

		$deadline = time() + self::TIME_BUDGET;
		$resumeUser = $this->appConfig->getValueString(Application::APP_ID, self::KEY_USER, '');
		$skipping = $resumeUser !== '';
		$complete = true;
		$scanned = 0;

		$this->userManager->callForSeenUsers(function (IUser $user) use (&$skipping, &$complete, &$scanned, $resumeUser, $deadline): bool {
			$uid = $user->getUID();
			if ($skipping) {
				if ($uid !== $resumeUser) {
					return true;
				}
				$skipping = false;
			}
			$this->appConfig->setValueString(Application::APP_ID, self::KEY_USER, $uid);
			try {
				$folder = $this->rootFolder->getUserFolder($uid);
				if (!$this->scanFolder($folder, $deadline, $scanned)) {
					$complete = false;
					return false;
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Content Credentials initial scan failed for user ' . $uid . ': ' . $e->getMessage(), ['exception' => $e]);
			}
			return true;
		});

		if ($skipping) {
			// the user we wanted to resume with no longer exists: start over next time
			$this->appConfig->deleteKey(Application::APP_ID, self::KEY_USER);
			return;
		}
		if ($complete) {
			$this->appConfig->deleteKey(Application::APP_ID, self::KEY_USER);
			$this->appConfig->setValueBool(Application::APP_ID, self::KEY_DONE, true);
			$this->logger->info('Content Credentials initial scan finished');
		} else {
			$this->logger->debug('Content Credentials initial scan paused after ' . $scanned . ' files, continuing next cron run');
		}
	}

	/** @return bool false when the time budget ran out */
	private function scanFolder(Folder $folder, int $deadline, int &$scanned): bool {
		$mount = $folder->getMountPoint();
		// shares are scanned through their owner; external storages are left alone (could be huge / remote)
		if ($mount instanceof IMovableMount || $mount->getMountType() === 'external') {
			return true;
		}

		foreach ($folder->getDirectoryListing() as $node) {
			if (time() > $deadline) {
				return false;
			}
			if ($node instanceof Folder) {
				if (!$this->scanFolder($node, $deadline, $scanned)) {
					return false;
				}
				continue;
			}
			if (!$node instanceof File
				|| !$this->scanner->supports($node->getMimetype())
				|| $node->getSize() > $this->scanner->maxFileSize()) {
				continue;
			}
			try {
				$metadata = $this->metadataManager->getMetadataForNode($node, true);
				if (!$this->credentials->isUpToDate($node, $metadata)) {
					$this->credentials->scanInto($node, $metadata);
					$this->metadataManager->saveMetadata($metadata);
					$scanned++;
				}
			} catch (\Throwable $e) {
				$this->logger->warning('Content Credentials initial scan failed for file ' . $node->getId() . ': ' . $e->getMessage(), ['exception' => $e]);
			}
		}
		return true;
	}
}

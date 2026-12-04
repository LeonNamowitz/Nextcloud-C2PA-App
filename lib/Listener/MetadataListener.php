<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\Listener;

use OCA\ContentCredentials\Service\CredentialService;
use OCA\ContentCredentials\Service\Scanner;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\File;
use OCP\FilesMetadata\Event\MetadataBackgroundEvent;
use OCP\FilesMetadata\Event\MetadataLiveEvent;
use Psr\Log\LoggerInterface;

/**
 * Hooks into Nextcloud's file metadata pipeline, which runs on every upload/write and
 * for `occ files:scan --generate-metadata`.
 *
 * Small files are scanned immediately; larger ones are deferred to a background job (cron).
 *
 * @template-implements IEventListener<MetadataLiveEvent|MetadataBackgroundEvent>
 */
class MetadataListener implements IEventListener {
	public function __construct(
		private Scanner $scanner,
		private CredentialService $credentials,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!($event instanceof MetadataLiveEvent) && !($event instanceof MetadataBackgroundEvent)) {
			return;
		}

		$node = $event->getNode();
		if (!$node instanceof File) {
			return;
		}

		try {
			$metadata = $event->getMetadata();

			if (!$this->scanner->supports($node->getMimetype())) {
				// e.g. renamed to an unsupported type: drop stale results
				$this->credentials->clear($metadata);
				return;
			}

			if ($this->credentials->isUpToDate($node, $metadata)) {
				return;
			}

			if ($event instanceof MetadataLiveEvent && $node->getSize() > $this->scanner->liveMaxSize()) {
				// drop the result for the previous content, it would show until cron gets to this file
				$this->credentials->clear($metadata);
				$event->requestBackgroundJob();
				return;
			}

			$this->credentials->scanInto($node, $metadata);
		} catch (\Throwable $e) {
			// never break uploads because of us
			$this->logger->error('Content Credentials metadata listener failed: ' . $e->getMessage(), ['exception' => $e]);
		}
	}
}

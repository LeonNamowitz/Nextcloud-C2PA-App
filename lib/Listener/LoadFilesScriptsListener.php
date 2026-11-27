<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\Listener;

use OCA\ContentCredentials\AppInfo\Application;
use OCA\ContentCredentials\Service\RemoteManifestService;
use OCA\ContentCredentials\Service\Scanner;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Loads the Files integration (DAV properties, file-row badge, sidebar tab).
 *
 * @template-implements IEventListener<LoadAdditionalScriptsEvent>
 */
class LoadFilesScriptsListener implements IEventListener {
	public function __construct(
		private IInitialState $initialState,
		private RemoteManifestService $remoteManifests,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof LoadAdditionalScriptsEvent) {
			return;
		}

		$this->initialState->provideInitialState('mimetypes', Scanner::MIMETYPES);
		$this->initialState->provideInitialState('remote_fetch', $this->remoteManifests->isEnabled());
		Util::addInitScript(Application::APP_ID, Application::APP_ID . '-init');
	}
}

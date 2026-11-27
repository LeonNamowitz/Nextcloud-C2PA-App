<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Content Credentials for Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContentCredentials\Listener;

use OCA\ContentCredentials\AppInfo\Application;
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
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof LoadAdditionalScriptsEvent) {
			return;
		}

		$this->initialState->provideInitialState('mimetypes', Scanner::MIMETYPES);
		Util::addInitScript(Application::APP_ID, Application::APP_ID . '-init');
	}
}

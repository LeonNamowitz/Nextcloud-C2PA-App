<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Content Credentials for Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContentCredentials\AppInfo;

use OCA\ContentCredentials\Listener\LoadFilesScriptsListener;
use OCA\ContentCredentials\Listener\MetadataListener;
use OCA\ContentCredentials\SetupCheck\ScannerSetupCheck;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\FilesMetadata\Event\MetadataBackgroundEvent;
use OCP\FilesMetadata\Event\MetadataLiveEvent;

class Application extends App implements IBootstrap {
	public const APP_ID = 'contentcredentials';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(MetadataLiveEvent::class, MetadataListener::class);
		$context->registerEventListener(MetadataBackgroundEvent::class, MetadataListener::class);
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadFilesScriptsListener::class);
		$context->registerSetupCheck(ScannerSetupCheck::class);
	}

	public function boot(IBootContext $context): void {
	}
}

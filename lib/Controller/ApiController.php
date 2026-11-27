<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\Controller;

use OCA\ContentCredentials\AppInfo\Application;
use OCA\ContentCredentials\Exception\RemoteFetchException;
use OCA\ContentCredentials\Service\CredentialService;
use OCA\ContentCredentials\Service\Scanner;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IRequest;

class ApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private ?string $userId,
		private IRootFolder $rootFolder,
		private Scanner $scanner,
		private CredentialService $credentials,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Content Credentials of a file (scans it first if there is no current result).
	 *
	 * @param int $fileId File ID
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/files/{fileId}', requirements: ['fileId' => '\d+'])]
	public function show(int $fileId): DataResponse {
		$file = $this->resolve($fileId);
		if ($file === null) {
			return new DataResponse(['message' => 'File not found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($this->credentials->get($file));
	}

	/**
	 * Force a re-scan of a file.
	 *
	 * @param int $fileId File ID
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/files/{fileId}/scan', requirements: ['fileId' => '\d+'])]
	public function scan(int $fileId): DataResponse {
		$file = $this->resolve($fileId);
		if ($file === null) {
			return new DataResponse(['message' => 'File not found'], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse($this->credentials->get($file, true));
	}

	/**
	 * Download the remote manifest a file references and validate it against the file.
	 * The server contacts the manifest's host, so this only runs on explicit user request.
	 *
	 * @param int $fileId File ID
	 * @return DataResponse<Http::STATUS_OK, array<string, mixed>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_NOT_FOUND, array{message: string}, array{}>
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/files/{fileId}/remote', requirements: ['fileId' => '\d+'])]
	public function fetchRemote(int $fileId): DataResponse {
		$file = $this->resolve($fileId);
		if ($file === null) {
			return new DataResponse(['message' => 'File not found'], Http::STATUS_NOT_FOUND);
		}
		try {
			return new DataResponse($this->credentials->fetchRemote($file));
		} catch (RemoteFetchException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
	}

	private function resolve(int $fileId): ?File {
		if ($this->userId === null) {
			return null;
		}
		$node = $this->rootFolder->getUserFolder($this->userId)->getFirstNodeById($fileId);
		if (!$node instanceof File || !$node->isReadable() || !$this->scanner->supports($node->getMimetype())) {
			return null;
		}
		return $node;
	}
}

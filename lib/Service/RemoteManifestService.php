<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\Service;

use OCA\ContentCredentials\AppInfo\Application;
use OCA\ContentCredentials\Exception\RemoteFetchException;
use OCP\Files\File;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;
use OCP\ITempManager;

/**
 * Downloads remote C2PA manifests on explicit user request and keeps them in app data,
 * keyed by file id + etag, so later (re)scans of the same file content can reuse them
 * without contacting the remote server again.
 *
 * Downloads go through Nextcloud's HTTP client, which refuses local/private addresses
 * (unless the admin set allow_local_remote_servers) and honours the configured proxy.
 *
 * App config:
 *  - remote_fetch           'yes' (default) / 'no': allow the "Fetch remote manifest" button
 *  - remote_fetch_max_size  bytes, default 20 MiB
 */
class RemoteManifestService {
	private const FOLDER = 'remote-manifests';

	public function __construct(
		private IAppData $appData,
		private IClientService $clientService,
		private ITempManager $tempManager,
		private IAppConfig $appConfig,
	) {
	}

	public function isEnabled(): bool {
		return $this->appConfig->getValueString(Application::APP_ID, 'remote_fetch', 'yes') !== 'no';
	}

	/**
	 * @throws RemoteFetchException
	 */
	public function download(string $url): string {
		$scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
		if (!in_array($scheme, ['https', 'http'], true) || parse_url($url, PHP_URL_HOST) === null) {
			throw new RemoteFetchException('The remote manifest URL is not an http(s) URL');
		}
		$max = $this->appConfig->getValueInt(Application::APP_ID, 'remote_fetch_max_size', 20 * 1024 * 1024);

		try {
			$response = $this->clientService->newClient()->get($url, [
				'timeout' => 20,
				'connect_timeout' => 10,
				'stream' => true,
				'allow_redirects' => ['max' => 3, 'protocols' => ['https', 'http']],
				'headers' => ['Accept' => 'application/c2pa, application/x-c2pa-manifest-store;q=0.9, */*;q=0.1'],
				'nextcloud' => ['allow_local_address' => false],
			]);
		} catch (\Throwable $e) {
			throw new RemoteFetchException('Could not download the remote manifest: ' . $e->getMessage(), 0, $e);
		}

		if ($response->getStatusCode() !== 200) {
			throw new RemoteFetchException('The remote server answered with HTTP ' . $response->getStatusCode());
		}
		$length = $response->getHeader('Content-Length');
		if ($length !== '' && (int)$length > $max) {
			throw new RemoteFetchException('The remote manifest is larger than ' . $max . ' bytes');
		}

		$body = $response->getBody();
		if (is_resource($body)) {
			$data = '';
			while (!feof($body)) {
				$data .= (string)fread($body, 65536);
				if (strlen($data) > $max) {
					fclose($body);
					throw new RemoteFetchException('The remote manifest is larger than ' . $max . ' bytes');
				}
			}
			fclose($body);
		} else {
			$data = (string)$body;
			if (strlen($data) > $max) {
				throw new RemoteFetchException('The remote manifest is larger than ' . $max . ' bytes');
			}
		}
		if ($data === '') {
			throw new RemoteFetchException('The remote manifest is empty');
		}
		return $data;
	}

	/** Write manifest bytes to a temp file for the scanner; caller deletes it. */
	public function toTempFile(string $data): string {
		$path = $this->tempManager->getTemporaryFile('.c2pa');
		if ($path === false || file_put_contents($path, $data) === false) {
			throw new \RuntimeException('Could not write temporary manifest file');
		}
		return $path;
	}

	public function store(File $file, string $url, string $data): void {
		$folder = $this->folder();
		$prefix = $file->getId() . '-';
		// drop manifests stored for older versions of this file
		foreach ($folder->getDirectoryListing() as $existing) {
			if (str_starts_with($existing->getName(), $prefix)) {
				$existing->delete();
			}
		}
		$key = $this->key($file);
		$folder->newFile($key . '.c2pa', $data);
		$folder->newFile($key . '.json', json_encode(['url' => $url, 'fetched' => time()], JSON_UNESCAPED_SLASHES));
	}

	/**
	 * Stored manifest for the current content of the file.
	 *
	 * @return array{data: string, url: string, fetched: int}|null
	 */
	public function load(File $file): ?array {
		try {
			$folder = $this->appData->getFolder(self::FOLDER);
			$key = $this->key($file);
			if (!$folder->fileExists($key . '.c2pa')) {
				return null;
			}
			$meta = json_decode($folder->getFile($key . '.json')->getContent(), true);
			return [
				'data' => $folder->getFile($key . '.c2pa')->getContent(),
				'url' => (string)($meta['url'] ?? ''),
				'fetched' => (int)($meta['fetched'] ?? 0),
			];
		} catch (NotFoundException) {
			return null;
		}
	}

	private function key(File $file): string {
		return $file->getId() . '-' . md5($file->getEtag());
	}

	private function folder(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::FOLDER);
		}
	}
}

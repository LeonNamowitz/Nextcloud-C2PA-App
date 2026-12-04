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
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IFilesMetadata;
use OCP\ICache;
use OCP\ICacheFactory;

/**
 * Stores scan results as file metadata so the Files app receives them with every PROPFIND:
 *  - nc:metadata-c2pa-state    short state string (drives the badge)
 *  - nc:metadata-c2pa-summary  compact JSON summary (tooltip / quick facts)
 *
 * The full manifest store is not persisted; it is rebuilt on demand for the sidebar and cached.
 * Remote manifests are only fetched on explicit user request (fetchRemote) and then reused
 * for the same file content.
 */
class CredentialService {
	public const KEY_STATE = 'c2pa-state';
	public const KEY_SUMMARY = 'c2pa-summary';
	/** Bumped when stored results must be redone: 3 = parse errors no longer reported as "invalid". */
	public const SUMMARY_VERSION = 3;
	/**
	 * Results that describe a failed attempt rather than the file (scanner problem, content that
	 * could not be read, e.g. caught mid-upload). Never treated as final: the next chance rescans.
	 */
	private const RETRY_STATES = ['error', 'unreadable'];
	private const REPORT_CACHE_TTL = 86400;
	private const REPORT_CACHE_MAX = 2 * 1024 * 1024;

	private ICache $cache;

	public function __construct(
		private Scanner $scanner,
		private IFilesMetadataManager $metadataManager,
		private RemoteManifestService $remoteManifests,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed(Application::APP_ID);
	}

	/**
	 * Metadata of a file, created empty if there is none yet.
	 * (IFilesMetadataManager::getMetadataForNode() only exists in newer Nextcloud versions.)
	 */
	public function metadataFor(File $file): IFilesMetadata {
		return $this->metadataManager->getMetadata($file->getId(), true);
	}

	/** True when the metadata already holds a result for the current file content. */
	public function isUpToDate(File $file, IFilesMetadata $metadata): bool {
		if (!$metadata->hasKey(self::KEY_STATE) || !$metadata->hasKey(self::KEY_SUMMARY)) {
			return false;
		}
		$summary = json_decode($metadata->getString(self::KEY_SUMMARY), true);
		return is_array($summary)
			&& ($summary['v'] ?? null) === self::SUMMARY_VERSION
			&& ($summary['etag'] ?? null) === $file->getEtag()
			&& !in_array($metadata->getString(self::KEY_STATE), self::RETRY_STATES, true);
	}

	/**
	 * Scan the file and write the result into the given metadata object (not saved).
	 *
	 * @return array<string, mixed> the full scanner report
	 */
	public function scanInto(File $file, IFilesMetadata $metadata): array {
		$report = $this->scanCurrent($file);
		$this->apply($file, $metadata, $report);
		return $report;
	}

	/**
	 * Offline scan, using a previously fetched remote manifest for this exact file content if there is one.
	 *
	 * @return array<string, mixed>
	 */
	private function scanCurrent(File $file): array {
		$stored = $this->remoteManifests->load($file);
		if ($stored === null) {
			return $this->scanner->scan($file);
		}
		return $this->scanWithManifest($file, $stored['data'], $stored['url'], $stored['fetched']);
	}

	/** @return array<string, mixed> */
	private function scanWithManifest(File $file, string $data, string $url, int $fetched): array {
		$tmp = $this->remoteManifests->toTempFile($data);
		try {
			$report = $this->scanner->scan($file, $tmp);
		} finally {
			@unlink($tmp);
		}
		$report['remote_url'] = $url;
		$report['remote_fetched'] = $fetched;
		return $report;
	}

	/**
	 * Download the remote manifest a file points to, validate it against the file and store the result.
	 * Only ever called on explicit user request.
	 *
	 * @return array{state: string, summary: array<string, mixed>, report: array<string, mixed>|null}
	 * @throws RemoteFetchException
	 */
	public function fetchRemote(File $file): array {
		if (!$this->remoteManifests->isEnabled()) {
			throw new RemoteFetchException('Fetching remote manifests is disabled by the administrator');
		}
		$offline = $this->scanner->scan($file);
		$url = $offline['remote_url'] ?? null;
		if (($offline['state'] ?? '') !== 'remote' || !is_string($url) || $url === '') {
			throw new RemoteFetchException('This file does not reference a remote manifest');
		}

		$data = $this->remoteManifests->download($url);
		$report = $this->scanWithManifest($file, $data, $url, time());
		if (in_array($report['state'], ['error', 'too_large'], true)) {
			throw new RemoteFetchException('The downloaded manifest could not be checked: ' . ($report['message'] ?? $report['state']));
		}
		$this->remoteManifests->store($file, $url, $data);

		$metadata = $this->metadataFor($file);
		$this->apply($file, $metadata, $report);
		$this->metadataManager->saveMetadata($metadata);

		return [
			'state' => $metadata->getString(self::KEY_STATE),
			'summary' => json_decode($metadata->getString(self::KEY_SUMMARY), true) ?: [],
			'report' => $report,
		];
	}

	/** @param array<string, mixed> $report */
	private function apply(File $file, IFilesMetadata $metadata, array $report): void {
		$summary = self::summarize($report, $file->getEtag());
		$metadata->setString(self::KEY_STATE, $summary['state']);
		$metadata->setString(self::KEY_SUMMARY, json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
		$this->cacheReport($file, $report);
	}

	public function clear(IFilesMetadata $metadata): void {
		if ($metadata->hasKey(self::KEY_STATE)) {
			$metadata->unset(self::KEY_STATE);
		}
		if ($metadata->hasKey(self::KEY_SUMMARY)) {
			$metadata->unset(self::KEY_SUMMARY);
		}
	}

	/**
	 * Full result for the sidebar. Scans if there is no up to date result (or if forced).
	 *
	 * @return array{state: string, summary: array<string, mixed>, report: array<string, mixed>|null}
	 */
	public function get(File $file, bool $force = false): array {
		$metadata = $this->metadataFor($file);

		if ($force || !$this->isUpToDate($file, $metadata)) {
			$report = $this->scanInto($file, $metadata);
			$this->metadataManager->saveMetadata($metadata);
		} else {
			$report = $this->cachedReport($file);
			if ($report === null) {
				$report = $this->scanCurrent($file);
				$this->cacheReport($file, $report);
			}
		}

		$summary = json_decode($metadata->getString(self::KEY_SUMMARY), true) ?: [];
		return [
			'state' => $metadata->getString(self::KEY_STATE),
			'summary' => $summary,
			'report' => $report,
		];
	}

	private function cacheKey(File $file): string {
		return 'report-' . $file->getId() . '-' . md5($file->getEtag());
	}

	/** @return array<string, mixed>|null */
	private function cachedReport(File $file): ?array {
		$raw = $this->cache->get($this->cacheKey($file));
		if (!is_string($raw)) {
			return null;
		}
		$report = json_decode($raw, true);
		return is_array($report) ? $report : null;
	}

	/** @param array<string, mixed> $report */
	private function cacheReport(File $file, array $report): void {
		if (in_array($report['state'] ?? 'error', self::RETRY_STATES, true)) {
			return;
		}
		$raw = json_encode($report, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($raw !== false && strlen($raw) <= self::REPORT_CACHE_MAX) {
			$this->cache->set($this->cacheKey($file), $raw, self::REPORT_CACHE_TTL);
		}
	}

	/**
	 * Reduce a scanner report to the few facts shown in the file list.
	 *
	 * @param array<string, mixed> $report
	 * @return array<string, mixed>
	 */
	public static function summarize(array $report, string $etag): array {
		$summary = [
			'v' => self::SUMMARY_VERSION,
			'state' => (string)($report['state'] ?? 'error'),
			'etag' => $etag,
			'scanned' => time(),
		];
		if (isset($report['sdk'])) {
			$summary['sdk'] = (string)$report['sdk'];
		}
		if (isset($report['remote_url'])) {
			$summary['remote'] = (string)$report['remote_url'];
		}
		if (!empty($report['remote_fetched'])) {
			$summary['fetched'] = (int)$report['remote_fetched'];
		}

		$store = $report['manifest_store'] ?? null;
		if (!is_array($store) || !is_array($store['manifests'] ?? null)) {
			return $summary;
		}
		$summary['manifests'] = count($store['manifests']);

		$active = $store['manifests'][$store['active_manifest'] ?? ''] ?? null;
		if (!is_array($active)) {
			return $summary;
		}

		$sig = is_array($active['signature_info'] ?? null) ? $active['signature_info'] : [];
		$summary['issuer'] = self::str($sig['issuer'] ?? null);
		$summary['signer'] = self::str($sig['common_name'] ?? null);
		$summary['signed'] = self::str($sig['time'] ?? null);
		$summary['title'] = self::str($active['title'] ?? null);
		$summary['generator'] = self::generator($active);
		$summary['ai'] = self::isAiGenerated($active);

		$failures = $store['validation_results']['activeManifest']['failure'] ?? [];
		if (is_array($failures)) {
			$codes = array_values(array_unique(array_filter(array_map(
				static fn ($f) => is_array($f) ? self::str($f['code'] ?? null) : null,
				$failures,
			))));
			$summary['failures'] = array_slice($codes, 0, 10);
		}

		return array_filter($summary, static fn ($v) => $v !== null && $v !== '');
	}

	private static function str(mixed $value): ?string {
		return is_scalar($value) ? mb_substr((string)$value, 0, 300) : null;
	}

	/** @param array<string, mixed> $manifest */
	private static function generator(array $manifest): ?string {
		$info = $manifest['claim_generator_info'] ?? null;
		if (is_array($info) && is_array($info[0] ?? null)) {
			$name = self::str($info[0]['name'] ?? null);
			$version = self::str($info[0]['version'] ?? null);
			if ($name !== null) {
				return $version !== null ? $name . ' ' . $version : $name;
			}
		}
		return self::str($manifest['claim_generator'] ?? null);
	}

	/** @param array<string, mixed> $manifest */
	public static function isAiGenerated(array $manifest): bool {
		// IPTC digital source types for generative AI (plain 'algorithmicMedia' is not AI)
		$aiTypes = ['trainedAlgorithmicMedia', 'compositeWithTrainedAlgorithmicMedia'];
		foreach ($manifest['assertions'] ?? [] as $assertion) {
			if (!is_array($assertion) || !str_starts_with((string)($assertion['label'] ?? ''), 'c2pa.actions')) {
				continue;
			}
			foreach ($assertion['data']['actions'] ?? [] as $action) {
				$type = is_array($action) ? (string)($action['digitalSourceType'] ?? '') : '';
				foreach ($aiTypes as $ai) {
					if ($type !== '' && str_ends_with($type, '/' . $ai)) {
						return true;
					}
				}
			}
		}
		return false;
	}
}

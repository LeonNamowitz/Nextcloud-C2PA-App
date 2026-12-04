<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leon Namowitz
 * SPDX-License-Identifier: MIT
 */

namespace OCA\ContentCredentials\Service;

use OCA\ContentCredentials\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\IAppConfig;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Runs the bundled, offline `c2pa-scan` binary (c2pa-rs) against a single file.
 *
 * App config keys (occ config:app:set contentcredentials <key> --value ...):
 *  - scanner_path    absolute path to a c2pa-scan binary (default: bundled bin/c2pa-scan-<arch>)
 *  - max_file_size   bytes; larger files are not scanned (default 1 GiB)
 *  - live_max_size   bytes; files up to this size are scanned during upload, larger ones by cron (default 25 MiB)
 *  - timeout         seconds per scan (default 120)
 */
class Scanner {
	/** MIME types c2pa-rs 0.92 can read; keep in sync with `c2pa-scan --formats`. */
	public const MIMETYPES = [
		'application/pdf',
		'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/tiff',
		'image/heic', 'image/heif', 'image/avif', 'image/jxl', 'image/svg+xml',
		'image/x-dcraw', 'image/dng', 'image/x-adobe-dng', 'image/x-nikon-nef', 'image/x-sony-arw',
		'video/mp4', 'video/quicktime', 'video/x-m4v', 'video/x-msvideo', 'video/avi',
		'audio/mpeg', 'audio/mp4', 'audio/wav', 'audio/x-wav', 'audio/flac',
		'application/epub+zip',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation',
		'application/vnd.oasis.opendocument.text',
		'application/vnd.oasis.opendocument.spreadsheet',
		'application/vnd.oasis.opendocument.presentation',
		'application/vnd.oasis.opendocument.graphics',
	];

	private const MAX_OUTPUT = 32 * 1024 * 1024;

	public function __construct(
		private IAppManager $appManager,
		private IAppConfig $appConfig,
		private ITempManager $tempManager,
		private LoggerInterface $logger,
	) {
	}

	public function supports(string $mimetype): bool {
		return in_array(strtolower($mimetype), self::MIMETYPES, true);
	}

	public function maxFileSize(): int {
		return $this->appConfig->getValueInt(Application::APP_ID, 'max_file_size', 1024 * 1024 * 1024);
	}

	public function liveMaxSize(): int {
		return $this->appConfig->getValueInt(Application::APP_ID, 'live_max_size', 25 * 1024 * 1024);
	}

	public function binaryPath(): string {
		$configured = $this->appConfig->getValueString(Application::APP_ID, 'scanner_path', '');
		if ($configured !== '') {
			return $configured;
		}
		$arch = strtolower(php_uname('m'));
		$arch = match ($arch) {
			'amd64' => 'x86_64',
			'arm64' => 'aarch64',
			default => $arch,
		};
		return $this->appManager->getAppPath(Application::APP_ID) . '/bin/c2pa-scan-' . $arch;
	}

	/**
	 * @return array{tool: string, version: string, sdk: string}
	 * @throws RuntimeException
	 */
	public function version(): array {
		$data = json_decode($this->run(['--version'], 15), true);
		if (!is_array($data) || !isset($data['version'])) {
			throw new RuntimeException('Unexpected output from c2pa-scan --version');
		}
		return $data;
	}

	/**
	 * Scan a file and return the decoded report of c2pa-scan.
	 *
	 * The report always contains `state`, one of
	 * trusted | valid | invalid | well_formed | none | remote | unsupported | unreadable | error | too_large.
	 *
	 * @param string|null $manifestPath detached manifest (.c2pa) to validate against the file
	 * @return array<string, mixed>
	 */
	public function scan(File $file, ?string $manifestPath = null): array {
		if ($file->getSize() > $this->maxFileSize()) {
			return ['state' => 'too_large'];
		}

		$localPath = null;
		$isCopy = false;
		try {
			[$localPath, $isCopy] = $this->localCopy($file);
			$expected = $file->getSize();
			$before = $this->fingerprint($localPath);
			if ($before['size'] !== $expected) {
				// File cache and content disagree: the upload is still being written, or the file was
				// changed outside Nextcloud. Whatever c2pa-scan would say about it is not about this version.
				return ['state' => 'unreadable', 'message' => 'The file content (' . $before['size'] . ' bytes) does not match its expected size (' . $expected . ' bytes). It is probably still being written.'];
			}

			$timeout = $this->appConfig->getValueInt(Application::APP_ID, 'timeout', 120);
			$args = [$localPath, '--format', $file->getMimetype()];
			if ($manifestPath !== null) {
				$args[] = '--manifest';
				$args[] = $manifestPath;
			}
			$output = $this->run($args, $timeout);
			$report = json_decode($output, true, 512, JSON_BIGINT_AS_STRING);
			if (!is_array($report) || !is_string($report['state'] ?? null)) {
				throw new RuntimeException('c2pa-scan returned no JSON report');
			}
			if (!$isCopy && $this->fingerprint($localPath) !== $before) {
				return ['state' => 'unreadable', 'message' => 'The file changed while it was being scanned.'];
			}
			return $report;
		} catch (\Throwable $e) {
			$this->logger->warning('Content Credentials scan failed for file ' . $file->getId() . ': ' . $e->getMessage(), ['exception' => $e]);
			return ['state' => 'error', 'message' => $e->getMessage()];
		} finally {
			// drop our own copy right away, a cron run can process many files
			if ($isCopy && is_string($localPath)) {
				@unlink($localPath);
			}
		}
	}

	/**
	 * Path the scanner can read: the real file on plain local storage, otherwise a private temp copy.
	 *
	 * Storage::getLocalFile() is not used for non-local storages (object store, external storage,
	 * server-side encryption): it caches its temp copy per path for the whole request, so deleting
	 * it after one scan breaks a second scan of the same file in that request (fetchRemote scans twice).
	 *
	 * @return array{0: string, 1: bool} path, and whether it is a temp copy owned by us
	 */
	private function localCopy(File $file): array {
		$storage = $file->getStorage();
		if ($storage->isLocal() && !$storage->instanceOfStorage('\OC\Files\Storage\Wrapper\Encryption')) {
			$path = $storage->getLocalFile($file->getInternalPath());
			if (is_string($path) && is_file($path)) {
				return [$path, false];
			}
		}

		$tmp = $this->tempManager->getTemporaryFile();
		if ($tmp === false) {
			throw new RuntimeException('Could not create a temporary file');
		}
		$in = $storage->fopen($file->getInternalPath(), 'r');
		if (!is_resource($in)) {
			@unlink($tmp);
			throw new RuntimeException('File content is not readable');
		}
		$out = fopen($tmp, 'wb');
		$copied = is_resource($out) ? stream_copy_to_stream($in, $out) : false;
		fclose($in);
		if (is_resource($out)) {
			fclose($out);
		}
		if ($copied === false) {
			@unlink($tmp);
			throw new RuntimeException('Could not copy the file content for scanning');
		}
		return [$tmp, true];
	}

	/** @return array{size: int, mtime: int} */
	private function fingerprint(string $path): array {
		clearstatcache(true, $path);
		$stat = @stat($path);
		if ($stat === false) {
			throw new RuntimeException('File content is not available locally');
		}
		return ['size' => (int)$stat['size'], 'mtime' => (int)$stat['mtime']];
	}

	/**
	 * @param list<string> $args
	 * @throws RuntimeException
	 */
	private function run(array $args, int $timeout): string {
		$binary = $this->binaryPath();
		if (!is_file($binary)) {
			throw new RuntimeException('c2pa-scan binary not found at ' . $binary);
		}
		if (!is_executable($binary) && !@chmod($binary, 0755)) {
			throw new RuntimeException('c2pa-scan binary at ' . $binary . ' is not executable');
		}
		if (!function_exists('proc_open')) {
			throw new RuntimeException('proc_open() is disabled in this PHP installation');
		}

		$process = proc_open(
			array_merge([$binary], $args),
			[0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			null,
			['LANG' => 'C.UTF-8', 'PATH' => '/usr/bin:/bin'],
		);
		if (!is_resource($process)) {
			throw new RuntimeException('Could not start c2pa-scan');
		}

		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$stdout = '';
		$stderr = '';
		$deadline = microtime(true) + max(1, $timeout);

		while (true) {
			$read = [];
			foreach ([1, 2] as $i) {
				if (!feof($pipes[$i])) {
					$read[] = $pipes[$i];
				}
			}
			if ($read === []) {
				break;
			}
			$remaining = $deadline - microtime(true);
			if ($remaining <= 0) {
				proc_terminate($process, 9);
				fclose($pipes[1]);
				fclose($pipes[2]);
				proc_close($process);
				throw new RuntimeException('c2pa-scan timed out after ' . $timeout . 's');
			}
			$write = $except = null;
			if (stream_select($read, $write, $except, (int)$remaining, (int)(fmod($remaining, 1) * 1e6)) === false) {
				break;
			}
			foreach ($read as $stream) {
				$chunk = (string)fread($stream, 65536);
				if ($stream === $pipes[1]) {
					$stdout .= $chunk;
				} elseif (strlen($stderr) < 8192) {
					$stderr .= $chunk;
				}
			}
			if (strlen($stdout) > self::MAX_OUTPUT) {
				proc_terminate($process, 9);
				fclose($pipes[1]);
				fclose($pipes[2]);
				proc_close($process);
				throw new RuntimeException('c2pa-scan output exceeded ' . self::MAX_OUTPUT . ' bytes');
			}
		}

		fclose($pipes[1]);
		fclose($pipes[2]);
		$exit = proc_close($process);
		if ($exit !== 0) {
			throw new RuntimeException('c2pa-scan exited with code ' . $exit . ': ' . trim($stderr));
		}
		return $stdout;
	}
}

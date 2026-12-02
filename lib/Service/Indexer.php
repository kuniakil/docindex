<?php

declare(strict_types=1);

namespace OCA\OcrSearch\Service;

use OCA\OcrSearch\Db\IndexStore;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;

/** Decides which files are indexed and works through the queue. */
class Indexer {
	public const MAX_ATTEMPTS = 5;
	/** Putting this file into a folder keeps the folder and everything below it out of the index. */
	public const EXCLUDE_MARKER = '.noocr';

	public function __construct(
		private IndexStore $store,
		private OcrClient $client,
		private Normalizer $normalizer,
		private Settings $settings,
		private MountScope $scope,
		private IRootFolder $rootFolder,
		private LoggerInterface $logger,
	) {
	}

	/** Cheap test used on every file event: an indexed type in a user's files. */
	public function candidate(Node $node): bool {
		return $node instanceof File
			&& preg_match('#^/[^/]+/files/#', $node->getPath()) === 1
			&& in_array(strtolower($node->getMimetype()), $this->settings->mimeTypes(), true);
	}

	/** @return string|null why the file is left out, null when it is indexed */
	public function exclusion(File $file): ?string {
		if (!$this->candidate($file)) {
			return 'not an indexed file type';
		}
		// The scope check comes before any size or marker check: a file
		// outside the configured mounts must not cost any extra I/O.
		$scopeReason = $this->scope->reason($file);
		if ($scopeReason !== null) {
			return $scopeReason;
		}
		$size = $file->getSize();
		// Images have a floor of their own (icons and thumbnails are not worth
		// an OCR round trip); documents are usually small and are not held
		// back by the global minimum.
		$isImage = $this->isImage($file);
		if (!$isImage && !in_array(
			strtolower($file->getMimetype()),
			$this->settings->documentMimeTypes(),
			true,
		)) {
			// Neither the OCR engine nor the extractor can read it.
			return 'not an indexed file type';
		}
		$floor = $isImage
			? $this->settings->imageMinSize()
			: $this->settings->minSize();
		if ($size < $floor) {
			return 'smaller than the minimum size';
		}
		if ($size > $this->settings->maxSize()) {
			return 'larger than the maximum size';
		}
		try {
			for ($folder = $file->getParent(); substr_count($folder->getPath(), '/') >= 2; $folder = $folder->getParent()) {
				if ($folder->nodeExists(self::EXCLUDE_MARKER)) {
					return 'excluded by ' . self::EXCLUDE_MARKER;
				}
			}
		} catch (\Throwable) {
			// The top of a mount without a readable parent ends the walk.
		}
		return null;
	}

	/**
	 * Queues the indexed files below a folder.
	 *
	 * @param int $priority IndexStore::LIVE for files that are to be
	 *   recognised by the background job, IndexStore::BACKLOG for a bulk
	 *   load that the administrator starts by hand
	 * @return array{queued: int, unchanged: int}
	 */
	public function enqueueFolder(Folder $folder, bool $force, int $priority = IndexStore::BACKLOG): array {
		$stats = ['queued' => 0, 'unchanged' => 0];
		// Folder::searchByMime() takes a single mime type, so every type of
		// the whitelist is asked for on its own.
		foreach ($this->settings->mimeTypes() as $mimeType) {
			foreach ($folder->searchByMime($mimeType) as $node) {
				if (!$this->candidate($node)) {
					continue;
				}
				$row = $this->store->get($node->getId());
				if (!$force && $row !== null && (
					(int)$row['status'] === IndexStore::PENDING
					|| ((int)$row['status'] !== IndexStore::FAILED && $row['etag'] === $node->getEtag())
				)) {
					$stats['unchanged']++;
					continue;
				}
				$this->store->enqueue($node->getId(), $priority);
				$stats['queued']++;
			}
		}
		return $stats;
	}

	/**
	 * Works through the queue until it is empty, a limit is reached or the
	 * OCR service stops answering.
	 *
	 * @param int $maxSeconds 0 = no time limit
	 * @param int $maxFiles 0 = no limit
	 * @param callable(int, string, string): void|null $report file id, outcome, detail
	 * @return array{done: int, failed: int, skipped: int, retry: int, unavailable: ?string}
	 */
	public function process(int $maxSeconds, int $maxFiles, bool $liveOnly, ?callable $report = null): array {
		$stats = ['done' => 0, 'failed' => 0, 'skipped' => 0, 'retry' => 0, 'unavailable' => null];
		$deadline = $maxSeconds > 0 ? time() + $maxSeconds : null;
		$handled = 0;
		while (($deadline === null || time() < $deadline) && ($maxFiles === 0 || $handled < $maxFiles)) {
			$item = $this->store->claim($liveOnly, $this->leaseSeconds());
			if ($item === null) {
				break;
			}
			$handled++;
			try {
				[$outcome, $detail] = $this->handle($item);
			} catch (OcrUnavailable $e) {
				// Not this file's fault: give it back untouched and stop, so a
				// stopped service costs nothing and no attempt is used up.
				$this->store->finish($item['file_id'], $item['claim'], ['next_attempt' => 0]);
				$stats['unavailable'] = $e->getMessage();
				$this->logger->warning('OCR service unavailable: ' . $e->getMessage(), ['app' => 'docindex']);
				break;
			}
			$stats[$outcome]++;
			if ($report !== null) {
				$report($item['file_id'], $outcome, $detail);
			}
		}
		return $stats;
	}

	/**
	 * @param array{file_id: int, attempts: int, claim: int} $item
	 * @return array{0: string, 1: string} outcome and detail
	 */
	private function handle(array $item): array {
		$fileId = $item['file_id'];
		$file = $this->rootFolder->getFirstNodeById($fileId);
		if (!$file instanceof File) {
			$this->store->delete($fileId);
			return ['skipped', 'file is gone'];
		}
		$reason = $this->exclusion($file);
		if ($reason !== null) {
			$this->store->finish($fileId, $item['claim'], [
				'status' => IndexStore::SKIPPED, 'etag' => $file->getEtag(), 'last_error' => $reason,
				'text' => null, 'normalized' => null, 'lines' => null, 'next_attempt' => 0,
			]);
			return ['skipped', $reason];
		}
		$etag = $file->getEtag();
		$isImage = $this->isImage($file);
		try {
			$content = $file->getContent();
			$result = $isImage
				? $this->client->recognise($content, $file->getMimetype())
				: $this->client->extract($content, $file->getMimetype());
		} catch (OcrTooLarge $e) {
			$this->store->finish($fileId, $item['claim'], [
				'status' => IndexStore::SKIPPED, 'etag' => $etag, 'last_error' => mb_substr($e->getMessage(), 0, 1000),
				'text' => null, 'normalized' => null, 'lines' => null, 'next_attempt' => 0,
			]);
			return ['skipped', $e->getMessage()];
		} catch (OcrConnectionLost $e) {
			// The service is either down or it died on this very image. If it
			// is back a moment later, the image is to blame: count the
			// attempt, or the same image would stop every run at this point.
			if (!$this->client->recovers()) {
				throw $e;
			}
			return $this->retryLater($item, 'The OCR service stopped while processing this image');
		} catch (OcrUnavailable $e) {
			throw $e;
		} catch (\Throwable $e) {
			// Unreadable storage or an image the service refuses.
			return $this->retryLater($item, $e->getMessage());
		}
		$text = $isImage
			? implode("\n", array_filter(array_map(
				static fn (array $line): string => trim((string)($line['text'] ?? '')),
				$result['lines'],
			), static fn (string $line): bool => $line !== ''))
			: trim((string)($result['text'] ?? ''));
		$lines = $result['lines'] ?? [];
		$this->store->finish($fileId, $item['claim'], [
			'status' => IndexStore::DONE,
			'etag' => $etag,
			'attempts' => 0,
			'next_attempt' => 0,
			'last_error' => null,
			'text' => $text,
			'normalized' => $this->normalizer->normalize($text),
			// A document has no lines unless it was a scanned PDF that went
			// through the OCR engine.
			'lines' => $lines === [] ? null : json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'width' => $isImage ? $result['width'] : null,
			'height' => $isImage ? $result['height'] : null,
		]);
		return ['done', $isImage ? (string)count($lines) : (string)($result['pages'] ?? 0)];
	}

	/**
	 * @param array{file_id: int, attempts: int, claim: int} $item
	 * @return array{0: string, 1: string}
	 */
	private function retryLater(array $item, string $error): array {
		$attempts = $item['attempts'] + 1;
		$final = $attempts >= self::MAX_ATTEMPTS;
		$this->store->finish($item['file_id'], $item['claim'], [
			'status' => $final ? IndexStore::FAILED : IndexStore::PENDING,
			'attempts' => $attempts,
			'next_attempt' => $final ? 0 : time() + self::backoff($attempts),
			'last_error' => mb_substr($error, 0, 1000),
		]);
		return [$final ? 'failed' : 'retry', $error];
	}

	/** True when the file is handled by the OCR engine and not by the extractor. */
	private function isImage(File $file): bool {
		return in_array(strtolower($file->getMimetype()), $this->settings->imageMimeTypes(), true);
	}

	/**
	 * How long a claimed file may stay hidden from other workers.
	 *
	 * The lease has to outlive the OCR call, otherwise the row becomes
	 * claimable again while the first worker is still waiting for the
	 * service and the result of that worker is thrown away.
	 */
	private function leaseSeconds(): int {
		return $this->settings->ocrTimeout() + 60;
	}

	/** 5 min, 20 min, 80 min, 5 h 20 min. */
	public static function backoff(int $attempts): int {
		return 300 * (4 ** max(0, $attempts - 1));
	}
}

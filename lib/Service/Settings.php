<?php

declare(strict_types=1);

namespace OCA\OcrSearch\Service;

use OCA\OcrSearch\AppInfo\Application;
use OCP\IAppConfig;

/** Typed access to the app configuration and its defaults. */
class Settings {
	/**
	 * The types that are indexed by default.
	 *
	 * The image types are the ones the OCR engine has always handled; the
	 * document types are the ones the extractor (/v1/extract) can read.
	 * Removing an image type here would silently stop indexing it, so the
	 * list is additive.
	 */
	public const DEFAULT_MIME_TYPES = 'image/jpeg,image/png,image/webp,image/gif,image/bmp,image/tiff,image/heic,image/heif,'
		. 'application/pdf,text/plain,text/markdown,text/csv,text/html,'
		. 'application/vnd.openxmlformats-officedocument.wordprocessingml.document,'
		. 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,'
		. 'application/vnd.openxmlformats-officedocument.presentationml.presentation,'
		. 'application/vnd.oasis.opendocument.text,'
		. 'application/vnd.oasis.opendocument.spreadsheet,'
		. 'application/vnd.oasis.opendocument.presentation';
	public const DEFAULT_MAX_SIDE = 1024;
	/**
	 * Documents are often far smaller than an image (a one line note is a few
	 * hundred bytes), so the global minimum is 0. Images keep a floor of their
	 * own, see imageMinSize().
	 */
	public const DEFAULT_MIN_SIZE = 0;
	/** Icons and thumbnails are not worth an OCR round trip. */
	public const DEFAULT_IMAGE_MIN_SIZE = 4096;
	public const DEFAULT_MAX_SIZE = 31457280;
	/**
	 * How long the app waits for the OCR service.
	 *
	 * A large scanned PDF is rendered and recognised page by page and can
	 * take minutes, so the default is generous. The value is configurable
	 * because the right number depends on the size of the documents and on
	 * how much CPU the OCR service may take.
	 */
	public const DEFAULT_OCR_TIMEOUT = 600;

	public function __construct(
		private IAppConfig $config,
	) {
	}

	public function url(): string {
		return rtrim(trim($this->config->getValueString(Application::APP_ID, 'ocr_url', '')), '/');
	}

	public function token(): string {
		return trim($this->config->getValueString(Application::APP_ID, 'ocr_token', ''));
	}

	public function configured(): bool {
		return $this->url() !== '' && $this->token() !== '';
	}

	public function maxSide(): int {
		return max(256, min(4096, $this->int('max_side', self::DEFAULT_MAX_SIDE)));
	}

	/** @return string[] */
	public function mimeTypes(): array {
		$value = $this->config->getValueString(Application::APP_ID, 'mime_types', self::DEFAULT_MIME_TYPES);
		return array_values(array_filter(array_map(
			static fn (string $item): string => strtolower(trim($item)),
			explode(',', $value),
		)));
	}

	/** @return string[] the image types that go through the OCR engine */
	public function imageMimeTypes(): array {
		return array_values(array_filter(
			$this->mimeTypes(),
			static fn (string $mime): bool => str_starts_with($mime, 'image/'),
		));
	}

	/** @return string[] the document types that go through the extractor */
	public function documentMimeTypes(): array {
		return array_values(array_filter(
			$this->mimeTypes(),
			static fn (string $mime): bool => !str_starts_with($mime, 'image/'),
		));
	}

	/**
	 * The host paths whose files may be indexed, e.g. `/mnt/external`.
	 *
	 * Empty means every storage the user can reach is allowed.
	 *
	 * @return string[]
	 */
	public function mounts(): array {
		$value = $this->config->getValueString(Application::APP_ID, 'mounts', '');
		return array_values(array_filter(array_map(
			static fn (string $mount): string => rtrim(trim($mount), '/'),
			explode(',', $value),
		)));
	}

	public function minSize(): int {
		return max(0, $this->int('min_size', self::DEFAULT_MIN_SIZE));
	}

	/**
	 * The floor for images. A global min_size is honoured on top of it, so
	 * raising min_size also raises the floor for images.
	 */
	public function imageMinSize(): int {
		return max($this->minSize(), $this->int('image_min_size', self::DEFAULT_IMAGE_MIN_SIZE));
	}

	public function maxSize(): int {
		return max(1, $this->int('max_size', self::DEFAULT_MAX_SIZE));
	}

	/** The seconds the app waits for the OCR service to answer. */
	public function ocrTimeout(): int {
		return max(30, min(3600, $this->int('ocr_timeout', self::DEFAULT_OCR_TIMEOUT)));
	}

	public function set(string $key, string $value): void {
		$this->config->setValueString(Application::APP_ID, $key, $value, sensitive: $key === 'ocr_token');
	}

	/**
	 * Marks a token that was stored with `occ config:app:set` as sensitive,
	 * so that it is encrypted and left out of `occ config:list`.
	 */
	public function protectToken(): bool {
		return $this->config->hasKey(Application::APP_ID, 'ocr_token')
			&& !$this->config->isSensitive(Application::APP_ID, 'ocr_token')
			&& $this->config->updateSensitive(Application::APP_ID, 'ocr_token', true);
	}

	public function delete(string $key): void {
		$this->config->deleteKey(Application::APP_ID, $key);
	}

	public function get(string $key, string $default = ''): string {
		return $this->config->getValueString(Application::APP_ID, $key, $default);
	}

	// Values are stored as strings so that `occ config:app:set` works without
	// a type flag.
	private function int(string $key, int $default): int {
		$value = trim($this->config->getValueString(Application::APP_ID, $key, ''));
		return ctype_digit($value) ? (int)$value : $default;
	}
}

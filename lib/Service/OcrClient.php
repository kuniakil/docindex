<?php

declare(strict_types=1);

namespace OCA\OcrSearch\Service;

use OCP\Http\Client\IClientService;

/** HTTP client for the OCR service in server/. */
class OcrClient {
	public function __construct(
		private IClientService $clientService,
		private Settings $settings,
	) {
	}

	/**
	 * @return array{width: int, height: int, lines: list<array{text: string, box: array, score: float}>}
	 * @throws OcrUnavailable the service is misconfigured or overloaded
	 * @throws OcrConnectionLost the service did not answer at all
	 * @throws OcrRejected the service cannot read this image
	 * @throws OcrTooLarge the image is beyond the limits of the service
	 */
	public function recognise(string $image, string $mimeType): array {
		if (!$this->settings->configured()) {
			throw new OcrUnavailable('The OCR service is not configured');
		}
		try {
			$response = $this->clientService->newClient()->post(
				$this->settings->url() . '/v1/ocr?max_side=' . $this->settings->maxSide(),
				[
					'body' => $image,
					'headers' => [
						'Authorization' => 'Bearer ' . $this->settings->token(),
						'Content-Type' => $mimeType,
					],
					'timeout' => $this->settings->ocrTimeout(),
					'http_errors' => false,
					'nextcloud' => ['allow_local_address' => true],
				],
			);
		} catch (\Throwable $e) {
			throw new OcrConnectionLost($e->getMessage(), 0, $e);
		}
		$status = $response->getStatusCode();
		$data = json_decode((string)$response->getBody(), true);
		if (in_array($status, [400, 413, 415, 422], true)) {
			$message = is_array($data) ? (string)($data['error'] ?? "HTTP $status") : "HTTP $status";
			throw $status === 413 ? new OcrTooLarge($message) : new OcrRejected($message);
		}
		if ($status !== 200 || !is_array($data) || !is_array($data['lines'] ?? null)) {
			throw new OcrUnavailable("The OCR service answered HTTP $status");
		}
		return [
			'width' => (int)($data['width'] ?? 0),
			'height' => (int)($data['height'] ?? 0),
			'lines' => array_values($data['lines']),
		];
	}

	/**
	 * The text of a document (PDF, plain text, docx).
	 *
	 * @return array{mode: string, text: string, lines: list<array>, pages: int}
	 * @throws OcrUnavailable the service is misconfigured or overloaded
	 * @throws OcrConnectionLost the service did not answer at all
	 * @throws OcrRejected the service cannot read this file
	 * @throws OcrTooLarge the file is beyond the limits of the service
	 */
	public function extract(string $data, string $mimeType): array {
		if (!$this->settings->configured()) {
			throw new OcrUnavailable('The OCR service is not configured');
		}
		try {
			$response = $this->clientService->newClient()->post(
				$this->settings->url() . '/v1/extract',
				[
					'body' => $data,
					'headers' => [
						'Authorization' => 'Bearer ' . $this->settings->token(),
						'Content-Type' => $mimeType,
					],
					'timeout' => $this->settings->ocrTimeout(),
					'http_errors' => false,
					'nextcloud' => ['allow_local_address' => true],
				],
			);
		} catch (\Throwable $e) {
			throw new OcrConnectionLost($e->getMessage(), 0, $e);
		}
		$status = $response->getStatusCode();
		$payload = json_decode((string)$response->getBody(), true);
		if (in_array($status, [400, 413, 415, 422], true)) {
			$message = is_array($payload) ? (string)($payload['error'] ?? "HTTP $status") : "HTTP $status";
			// A file that is too large will be too large next time as well, so
			// it is skipped instead of being retried.
			throw $status === 413 ? new OcrTooLarge($message) : new OcrRejected($message);
		}
		if ($status !== 200 || !is_array($payload) || !isset($payload['text'])) {
			throw new OcrUnavailable("The OCR service answered HTTP $status");
		}
		return [
			'mode' => (string)($payload['mode'] ?? 'text'),
			'text' => (string)$payload['text'],
			'lines' => is_array($payload['lines'] ?? null) ? array_values($payload['lines']) : [],
			'pages' => (int)($payload['pages'] ?? 0),
		];
	}

	/** Gives a service that is restarting a moment to come back. */
	public function recovers(int $seconds = 30): bool {
		for ($waited = 0; $waited <= $seconds; $waited += 3) {
			if ($this->healthy()) {
				return true;
			}
			sleep(3);
		}
		return false;
	}

	public function healthy(): bool {
		if ($this->settings->url() === '') {
			return false;
		}
		try {
			$response = $this->clientService->newClient()->get($this->settings->url() . '/healthz', [
				'timeout' => 10,
				'http_errors' => false,
				'nextcloud' => ['allow_local_address' => true],
			]);
			return $response->getStatusCode() === 200;
		} catch (\Throwable) {
			return false;
		}
	}
}

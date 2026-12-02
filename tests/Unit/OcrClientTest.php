<?php

declare(strict_types=1);

namespace OCA\OcrSearch\Tests\Unit;

use OCA\OcrSearch\Service\OcrClient;
use OCA\OcrSearch\Service\Settings;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;

class OcrClientTest extends TestCase {
	/** @var array<int, array<string, mixed>> the options of every request */
	private array $requests = [];

	private function client(int $timeout): OcrClient {
		$settings = $this->createMock(Settings::class);
		$settings->method('configured')->willReturn(true);
		$settings->method('url')->willReturn('http://ocr:8080');
		$settings->method('token')->willReturn('a-token');
		$settings->method('maxSide')->willReturn(1024);
		$settings->method('ocrTimeout')->willReturn($timeout);

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(json_encode([
			'mode' => 'text',
			'text' => 'hello',
			'width' => 100,
			'height' => 200,
			'lines' => [['text' => 'hello', 'box' => [], 'score' => 1.0]],
		]));

		$http = $this->createMock(IClient::class);
		$http->method('post')->willReturnCallback(
			function (string $uri, array $options = []) use ($response): IResponse {
				$this->requests[] = ['uri' => $uri, 'options' => $options];
				return $response;
			},
		);

		$service = $this->createMock(IClientService::class);
		$service->method('newClient')->willReturn($http);

		return new OcrClient($service, $settings);
	}

	public function testTheRecognitionUsesTheConfiguredTimeout(): void {
		$this->client(900)->recognise('binary', 'image/png');
		$this->assertCount(1, $this->requests);
		$this->assertSame(900, $this->requests[0]['options']['timeout']);
	}

	public function testTheExtractionUsesTheConfiguredTimeout(): void {
		$client = $this->client(900);
		$client->extract('binary', 'application/pdf');
		$this->assertCount(1, $this->requests);
		$this->assertSame(900, $this->requests[0]['options']['timeout']);
	}
}

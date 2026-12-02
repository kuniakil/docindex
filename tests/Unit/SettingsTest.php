<?php

declare(strict_types=1);

namespace OCA\OcrSearch\Tests\Unit;

use OCA\OcrSearch\Service\Settings;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase {
	/**
	 * @param array<string, string> $values
	 */
	private function settings(array $values): Settings {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use ($values): string {
				return $values[$key] ?? $default;
			},
		);
		return new Settings($config);
	}

	public function testTheOcrTimeoutDefaultsToTenMinutes(): void {
		$this->assertSame(600, $this->settings([])->ocrTimeout());
	}

	public function testTheOcrTimeoutCanBeConfigured(): void {
		$this->assertSame(900, $this->settings(['ocr_timeout' => '900'])->ocrTimeout());
	}

	public function testAnUnusableOcrTimeoutFallsBackToTheDefault(): void {
		$this->assertSame(600, $this->settings(['ocr_timeout' => ''])->ocrTimeout());
		$this->assertSame(600, $this->settings(['ocr_timeout' => 'abc'])->ocrTimeout());
	}

	public function testTheOcrTimeoutIsKeptWithinReasonableBounds(): void {
		$this->assertSame(30, $this->settings(['ocr_timeout' => '5'])->ocrTimeout());
		$this->assertSame(3600, $this->settings(['ocr_timeout' => '99999'])->ocrTimeout());
	}
}

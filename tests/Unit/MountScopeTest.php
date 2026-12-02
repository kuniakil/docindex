<?php

declare(strict_types=1);

namespace OCA\OcrSearch\Tests\Unit;

use OCA\OcrSearch\Service\MountScope;
use OCA\OcrSearch\Service\Settings;
use OCP\IDBConnection;
use PHPUnit\Framework\TestCase;

class MountScopeTest extends TestCase {
	/**
	 * @param string[] $mounts
	 */
	private function scope(array $mounts): MountScope {
		$settings = $this->createMock(Settings::class);
		$settings->method('mounts')->willReturn($mounts);
		// The db is only used by storageIdOf(), which these tests do not call.
		return new MountScope($this->createMock(IDBConnection::class), $settings);
	}

	public function testAnEmptyWhitelistAllowsEveryStorage(): void {
		$scope = $this->scope([]);
		$this->assertTrue($scope->allowsStorageId('local::/mnt/external/'));
		$this->assertTrue($scope->allowsStorageId('local::/anything/at/all/'));
	}

	public function testOnlyTheConfiguredStorageIsAllowed(): void {
		$scope = $this->scope(['/mnt/external']);
		$this->assertTrue($scope->allowsStorageId('local::/mnt/external/'));
		$this->assertFalse($scope->allowsStorageId('local::/mnt/documents/'));
	}

	public function testASubPathOfTheConfiguredStorageIsAllowed(): void {
		$scope = $this->scope(['/mnt/documents']);
		$this->assertTrue($scope->allowsStorageId('local::/mnt/documents/'));
	}

	public function testASimilarNameIsNotAllowed(): void {
		$scope = $this->scope(['/mnt/external']);
		$this->assertFalse($scope->allowsStorageId('local::/mnt/external2/'));
	}
}

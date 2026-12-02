<?php

declare(strict_types=1);

namespace OCA\OcrSearch\Tests\Unit;

use OCA\OcrSearch\BackgroundJob\Reconcile;
use OCA\OcrSearch\Db\IndexStore;
use OCA\OcrSearch\Service\Indexer;
use OCA\OcrSearch\Service\MountScope;
use OCA\OcrSearch\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use OCP\IUserManager;
use PHPUnit\Framework\TestCase;

class ReconcileTest extends TestCase {
	private Indexer $indexer;
	private Settings $settings;
	private MountScope $scope;
	private IRootFolder $rootFolder;
	private IUserManager $userManager;
	/** @var array<string, Folder> the home folder of every user */
	private array $homes = [];
	/** @var array<string, IMountPoint[]> the mounts of every user */
	private array $mountsByUser = [];

	protected function setUp(): void {
		parent::setUp();
		$this->indexer = $this->createMock(Indexer::class);
		$this->settings = $this->createMock(Settings::class);
		$this->scope = $this->createMock(MountScope::class);
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->homes = [];
		$this->mountsByUser = [];
	}

	private function job(): Reconcile {
		return new Reconcile(
			$this->createMock(ITimeFactory::class),
			$this->indexer,
			$this->settings,
			$this->scope,
			$this->rootFolder,
			$this->userManager,
		);
	}

	/** The job is protected, so it is called the way the cron calls it. */
	private function runJob(Reconcile $job): void {
		$method = new \ReflectionMethod(Reconcile::class, 'run');
		$method->setAccessible(true);
		$method->invoke($job, null);
	}

	/**
	 * The home folder of a user. The mounts of the user are mounted below it.
	 *
	 * @param IMountPoint[] $mounts
	 */
	private function home(string $uid, array $mounts): Folder {
		$home = $this->createMock(Folder::class);
		$home->method('getPath')->willReturn('/' . $uid . '/files');
		$this->homes[$uid] = $home;
		$this->mountsByUser[$uid] = $mounts;
		return $home;
	}

	/**
	 * @param string[] $uids
	 * @param array<string, IMountPoint[]> $mountsByUser
	 */
	private function users(array $uids, array $mountsByUser): void {
		$this->userManager->method('callForSeenUsers')->willReturnCallback(
			function (callable $callback) use ($uids): void {
				foreach ($uids as $uid) {
					$user = $this->createMock(\OCP\IUser::class);
					$user->method('getUID')->willReturn($uid);
					$callback($user);
				}
			}
		);
		foreach ($uids as $uid) {
			$this->home($uid, $mountsByUser[$uid] ?? []);
		}
		$this->rootFolder->method('getUserFolder')->willReturnCallback(
			fn (string $id): Folder => $this->homes[$id]
		);
		$this->rootFolder->method('getMountsIn')->willReturnCallback(
			function (string $path): array {
				foreach ($this->homes as $uid => $home) {
					if ($path === $home->getPath()) {
						return $this->mountsByUser[$uid] ?? [];
					}
				}
				return [];
			}
		);
	}

	/**
	 * The app is configured and the whitelist holds one mount.
	 *
	 * @param string[] $mounts
	 */
	private function configured(array $mounts = ['/mnt/external']): void {
		$this->settings->method('configured')->willReturn(true);
		$this->settings->method('mounts')->willReturn($mounts);
	}

	private function mountPoint(string $storageId, string $mountPoint): IMountPoint {
		$mount = $this->createMock(IMountPoint::class);
		$mount->method('getStorageId')->willReturn($storageId);
		$mount->method('getMountPoint')->willReturn($mountPoint);
		return $mount;
	}

	/** A storage that can be scanned. */
	private function folderWithStorage(): Folder {
		$scanner = $this->createMock(\OCP\Files\Cache\IScanner::class);
		$scanner->expects($this->once())->method('scan')->with('');
		$storage = $this->createMock(IStorage::class);
		$storage->method('getScanner')->willReturn($scanner);
		$folder = $this->createMock(Folder::class);
		$folder->method('getStorage')->willReturn($storage);
		return $folder;
	}

	public function testNothingHappensWithoutAnOcrService(): void {
		$this->settings->method('configured')->willReturn(false);
		$this->userManager->expects($this->never())->method('callForSeenUsers');
		$this->runJob($this->job());
	}

	public function testNothingHappensWithoutAWhitelist(): void {
		$this->configured([]);
		$this->userManager->expects($this->never())->method('callForSeenUsers');
		$this->runJob($this->job());
	}

	public function testTheMountIsScannedAndQueued(): void {
		$this->configured();
		$this->scope->method('allowsStorageId')->with('local::/mnt/external/')->willReturn(true);
		$this->users(['admin'], [
			'admin' => [$this->mountPoint('local::/mnt/external/', '/admin/files/mnt/external/')],
		]);

		$folder = $this->folderWithStorage();
		// The mount point is a path below the home of the user.
		$this->homes['admin']->expects($this->once())
			->method('get')
			->with('mnt/external')
			->willReturn($folder);
		$this->indexer->expects($this->once())->method('enqueueFolder')->with($folder, false, IndexStore::LIVE);

		$this->runJob($this->job());
	}

	public function testAStorageOutsideTheWhitelistIsLeftAlone(): void {
		$this->configured();
		$this->scope->method('allowsStorageId')->with('local::/mnt/kuniaki/文件/')->willReturn(false);
		$this->users(['admin'], [
			'admin' => [$this->mountPoint('local::/mnt/kuniaki/文件/', '/admin/files/mnt/kuniaki/文件/')],
		]);

		$this->homes['admin']->expects($this->never())->method('get');
		$this->indexer->expects($this->never())->method('enqueueFolder');

		$this->runJob($this->job());
	}

	public function testTheSameStorageIsScannedOnlyOnce(): void {
		$this->configured();
		$this->scope->method('allowsStorageId')->willReturn(true);
		// The same storage is mounted for two users.
		$this->users(['admin', 'bob'], [
			'admin' => [$this->mountPoint('local::/mnt/external/', '/admin/files/mnt/external/')],
			'bob' => [$this->mountPoint('local::/mnt/external/', '/bob/files/mnt/external/')],
		]);

		$folder = $this->folderWithStorage();
		$this->homes['admin']->method('get')->willReturn($folder);
		$this->homes['bob']->expects($this->never())->method('get');
		$this->indexer->expects($this->once())->method('enqueueFolder');

		$this->runJob($this->job());
	}

	public function testAMountOutsideTheHomeIsSkipped(): void {
		$this->configured();
		$this->scope->method('allowsStorageId')->willReturn(true);
		// The mount does not lie below the home of the user.
		$this->users(['admin'], [
			'admin' => [$this->mountPoint('local::/mnt/external/', '/elsewhere/mnt/external/')],
		]);

		$this->homes['admin']->expects($this->never())->method('get');
		$this->indexer->expects($this->never())->method('enqueueFolder');

		$this->runJob($this->job());
	}

	public function testAnUnreadableMountIsSkipped(): void {
		$this->configured();
		$this->scope->method('allowsStorageId')->willReturn(true);
		$this->users(['admin'], [
			'admin' => [$this->mountPoint('local::/mnt/external/', '/admin/files/mnt/external/')],
		]);

		$this->homes['admin']->method('get')
			->willThrowException(new \OCP\Files\NotFoundException('gone'));
		$this->indexer->expects($this->never())->method('enqueueFolder');

		$this->runJob($this->job());
	}
}

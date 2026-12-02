<?php

declare(strict_types=1);

namespace OCA\OcrSearch\BackgroundJob;

use OCA\OcrSearch\Db\IndexStore;
use OCA\OcrSearch\Service\Indexer;
use OCA\OcrSearch\Service\MountScope;
use OCA\OcrSearch\Service\Settings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUserManager;

/**
 * Active scanner and reconciliation for the indexed mounts.
 *
 * Nextcloud's background scan never notices files that appear on the host
 * side of an external storage, and `occ files_external:scan` updates the
 * cache without emitting a file event. This job therefore scans the
 * whitelisted mounts itself and enqueues what it finds.
 *
 * The mount list of the mount manager is built lazily, so the mounts of a
 * user are asked for with `getMountsIn()` of that user's home; that call
 * builds the list and returns the mounts below the home, which is exactly
 * the set of mounts that can hold files of that user.
 */
class Reconcile extends TimedJob {
	/** 10 minutes */
	private const INTERVAL = 600;

	public function __construct(
		ITimeFactory $time,
		private Indexer $indexer,
		private Settings $settings,
		private MountScope $scope,
		private IRootFolder $rootFolder,
		private IUserManager $userManager,
	) {
		parent::__construct($time);
		$this->setInterval(self::INTERVAL);
	}

	protected function run($argument): void {
		if (!$this->settings->configured()) {
			return;
		}
		if ($this->settings->mounts() === []) {
			// Without a whitelist every mount of every user would be scanned,
			// which is far too much for a job that runs every ten minutes.
			return;
		}
		// The same storage is mounted for several users; it is scanned once.
		$done = [];
		$this->userManager->callForSeenUsers(function ($user) use (&$done): void {
			try {
				$home = $this->rootFolder->getUserFolder($user->getUID());
			} catch (\Throwable) {
				return; // no home folder
			}
			foreach ($this->rootFolder->getMountsIn($home->getPath()) as $mountPoint) {
				$storageId = (string)($mountPoint->getStorageId() ?? '');
				if ($storageId === '' || isset($done[$storageId])) {
					continue;
				}
				if (!$this->scope->allowsStorageId($storageId)) {
					continue; // outside the whitelist
				}
				$done[$storageId] = true;
				try {
					$this->reconcile($home, (string)$mountPoint->getMountPoint());
				} catch (\Throwable) {
					// an unavailable storage is skipped
				}
			}
		});
	}

	/**
	 * Scans one mount and queues what is found below it.
	 *
	 * @param Folder $home the home folder of the user the mount belongs to
	 * @param string $mountPoint the mount point, e.g. `/admin/files/mnt/external/`
	 */
	private function reconcile(Folder $home, string $mountPoint): void {
		$prefix = $home->getPath() . '/';
		if (!str_starts_with($mountPoint, $prefix)) {
			return; // the mount is not below the home of this user
		}
		$relative = trim(substr($mountPoint, strlen($prefix)), '/');
		if ($relative === '') {
			return;
		}
		$node = $home->get($relative);
		if (!$node instanceof Folder) {
			return;
		}
		// The public API rescans the storage, so files added on the host
		// enter the file cache. No typed event is emitted here, so the job
		// enqueues the results itself.
		//
		// The files are queued as LIVE: the background job only works on
		// LIVE rows, so a file that appeared on the host would never be
		// recognised otherwise.
		$node->getStorage()->getScanner()->scan('');
		$this->indexer->enqueueFolder($node, false, IndexStore::LIVE);
	}
}

<?php

declare(strict_types=1);

/**
 * Throwaway probe for Task 8 (D7 Reconcile).
 *
 * Answers three questions that must not be guessed:
 *   1. Does IMountPoint::getStorageId() return the `oc_storages.id` string?
 *   2. How does a mount point path resolve against a user folder / the root
 *      folder? Is `ltrim(getMountPoint(), '/')` a path inside the user home?
 *   3. What does IStorage::getScanner()->scan('') do on a mount root?
 */

require_once '/var/www/html/lib/base.php';

\OC_App::loadApps();

$server = \OC::$server;

$mountManager = $server->get(\OCP\Files\Mount\IMountManager::class);
$rootFolder = $server->get(\OCP\Files\IRootFolder::class);
$userManager = $server->get(\OCP\IUserManager::class);
$db = $server->get(\OCP\IDBConnection::class);

function out(string $key, $value): void {
	if (is_bool($value)) {
		$value = $value ? 'true' : 'false';
	} elseif ($value === null) {
		$value = 'null';
	} elseif (is_array($value)) {
		$value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}
	echo $key . '=' . $value . "\n";
}

echo "=== 0. environment ===\n";
out('nc_version', $server->getAppManager()->getAppVersion('files'));
out('mounts_before_any_user_folder', count($mountManager->getAll()));

// ---------------------------------------------------------------- storages
echo "=== 1. oc_storages table ===\n";
$qb = $db->getQueryBuilder();
$result = $qb->select('id', 'numeric_id')->from('storages')->executeQuery();
$storages = [];
while (($row = $result->fetch()) !== false) {
	$storages[] = ['id' => (string)$row['id'], 'numeric_id' => (int)$row['numeric_id']];
}
$result->closeCursor();
foreach ($storages as $storage) {
	out('storage', $storage['id'] . ' | numeric_id=' . $storage['numeric_id']);
}

// ------------------------------------------------------------------- users
$uids = [];
$userManager->callForSeenUsers(function ($user) use (&$uids): void {
	$uids[] = $user->getUID();
});
out('seen_users', $uids);
$uid = $uids[0] ?? 'admin';

$userFolder = $rootFolder->getUserFolder($uid);
out('user_folder_path', $userFolder->getPath());

// ------------------------------------------------------------ mount points
$mounts = $mountManager->getAll();
out('mounts_count', count($mounts));
$mounts = array_values($mounts);
foreach ($mounts as $i => $mount) {
	echo "--- mount[$i] ---\n";
	out('  mountPoint', $mount->getMountPoint());
	out('  storageId', $mount->getStorageId());
	out('  numericStorageId', $mount->getNumericStorageId());
	out('  mountType', $mount->getMountType());
	out('  mountProvider', $mount->getMountProvider());
	$storage = $mount->getStorage();
	out('  storage_class', $storage === null ? 'null' : get_class($storage));
	out('  storage_getId', $storage?->getId());
	out('  storage_cache_numeric', $storage === null ? null : $storage->getCache()->getNumericStorageId());
	out('  storage_isEnabled', $storage?->isEnabled());

	// Question 2: how does the mount point path resolve?
	$mountPoint = (string)$mount->getMountPoint();
	$ltrimmed = ltrim($mountPoint, '/');

	// Variant A: user folder + ltrim(mountPoint)
	try {
		$node = $userFolder->get($ltrimmed);
		out('  A_userFolder_get_ltrim', 'OK path=' . $node->getPath() . ' class=' . get_class($node));
	} catch (\Throwable $e) {
		out('  A_userFolder_get_ltrim', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}

	// Variant B: root folder + raw mount point
	try {
		$node = $rootFolder->get($mountPoint);
		out('  B_rootFolder_get_mountPoint', 'OK path=' . $node->getPath() . ' class=' . get_class($node));
	} catch (\Throwable $e) {
		out('  B_rootFolder_get_mountPoint', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}

	// Variant C: user folder + path relative to the user home
	$prefix = '/' . $uid . '/files/';
	if (str_starts_with($mountPoint, $prefix)) {
		$relative = substr($mountPoint, strlen($prefix));
		try {
			$node = $userFolder->get($relative);
			out('  C_userFolder_get_relative', 'OK path=' . $node->getPath() . ' class=' . get_class($node));
		} catch (\Throwable $e) {
			out('  C_userFolder_get_relative', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
		}
	} else {
		out('  C_userFolder_get_relative', 'SKIP (mount point not under ' . $prefix . ')');
	}

	// Variant D: root folder + ltrim(mountPoint)
	try {
		$node = $rootFolder->get($ltrimmed);
		out('  D_rootFolder_get_ltrim', 'OK path=' . $node->getPath() . ' class=' . get_class($node));
	} catch (\Throwable $e) {
		out('  D_rootFolder_get_ltrim', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}
}

// --------------------------------------------- Question 3: scan('') on mount
echo "=== 3. scanner on the mount root ===\n";
foreach ($mounts as $i => $mount) {
	$storage = $mount->getStorage();
	if ($storage === null) {
		continue;
	}
	try {
		$scanner = $storage->getScanner();
		out('  scanner_class', get_class($scanner));
		$scanner->scan('');
		out('  scan_empty_ok', 'OK');
	} catch (\Throwable $e) {
		out('  scan_empty_ok', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}
	try {
		$scanner = $storage->getScanner();
		$scanner->scan('/', \OCP\Files\Cache\IScanner::SCAN_RECURSIVE);
		out('  scan_slash_ok', 'OK');
	} catch (\Throwable $e) {
		out('  scan_slash_ok', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}
}

// --------------------------------------- what a mount root folder looks like
echo "=== 4. mount root folder contents ===\n";
foreach ($mounts as $i => $mount) {
	$mountPoint = (string)$mount->getMountPoint();
	try {
		$node = $rootFolder->get($mountPoint);
		if ($node instanceof \OCP\Files\Folder) {
			out('  folder', $node->getPath() . ' children=' . count($node->getDirectoryListing()));
			foreach ($node->getDirectoryListing() as $child) {
				out('    child', $child->getName() . ' size=' . $child->getSize() . ' mime=' . $child->getMimetype());
			}
		}
	} catch (\Throwable $e) {
		out('  folder', 'FAIL ' . $e->getMessage());
	}
}

echo "=== done ===\n";

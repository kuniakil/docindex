<?php

declare(strict_types=1);

/**
 * Throwaway probe for Task 8 (D7 Reconcile) — v3.
 *
 * Questions:
 *   1. Does IMountPoint::getStorageId() return the `oc_storages.id` string?
 *   2. How do mount points resolve for a user?
 *   3. Does IStorage::getScanner()->scan('') on a mount root discover files that
 *      appeared on the host side?
 */

require_once '/var/www/html/lib/base.php';

$out = fopen('/var/www/html/probe-out.txt', 'w');
if ($out === false) {
	fwrite(STDERR, "cannot open probe-out.txt\n");
	exit(1);
}
register_shutdown_function(static function () use ($out): void {
	$error = error_get_last();
	if ($error !== null) {
		fwrite($out, 'LAST_ERROR|' . $error['type'] . '|' . $error['message']
			. ' @ ' . $error['file'] . ':' . $error['line'] . "\n");
	}
	fwrite($out, "=== end ===\n");
	fclose($out);
});

function out(string $key, $value): void {
	global $out;
	if (is_bool($value)) {
		$value = $value ? 'true' : 'false';
	} elseif ($value === null) {
		$value = 'null';
	} elseif (is_array($value)) {
		$value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	}
	fwrite($out, $key . '=' . $value . "\n");
	fflush($out);
}

function section(string $title): void {
	out('---', $title);
}

function attempt(string $label, callable $fn): void {
	try {
		$result = $fn();
		if ($result !== null) {
			out($label, $result);
		}
	} catch (\Throwable $e) {
		out($label, 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}
}

$server = \OC::$server;

$mountManager = $server->get(\OCP\Files\Mount\IMountManager::class);
$rootFolder = $server->get(\OCP\Files\IRootFolder::class);
$userManager = $server->get(\OCP\IUserManager::class);
$db = $server->get(\OCP\IDBConnection::class);

section('0. environment');
attempt('nc_version', static fn () => (string)$server->getAppManager()->getAppVersion('files'));
attempt('mounts_before_setup', static fn () => count($mountManager->getAll()));

// ---------------------------------------------------------------- storages
section('1. oc_storages table');
attempt('storages', static function () use ($db): string {
	$qb = $db->getQueryBuilder();
	$result = $qb->select('id', 'numeric_id')->from('storages')->executeQuery();
	$lines = [];
	while (($row = $result->fetch()) !== false) {
		$lines[] = (string)$row['id'] . ' | numeric_id=' . (int)$row['numeric_id'];
	}
	$result->closeCursor();
	return implode(' ;; ', $lines);
});

// ------------------------------------------------------------------- users
$uids = [];
attempt('callForSeenUsers', static function () use ($userManager, &$uids): string {
	$userManager->callForSeenUsers(static function ($user) use (&$uids): void {
		$uids[] = $user->getUID();
	});
	return implode(',', $uids);
});
$uid = $uids[0] ?? 'admin';

$userFolder = null;
attempt('user_folder', static function () use ($rootFolder, $uid, &$userFolder): string {
	$userFolder = $rootFolder->getUserFolder($uid);
	return $userFolder->getPath();
});
if (!($userFolder instanceof \OCP\Files\Folder)) {
	out('FATAL', 'no user folder');
	exit(3);
}

// --------------------------------------------------- mounts of that user
section('2. mounts');
$mountsIn = [];
attempt('getMountsIn_count', static function () use ($rootFolder, $userFolder, &$mountsIn): string {
	$mountsIn = $rootFolder->getMountsIn($userFolder->getPath());
	return (string)count($mountsIn);
});
$all = [];
attempt('getAll_count', static function () use ($mountManager, &$all): string {
	$all = $mountManager->getAll();
	return (string)count($all);
});

$printed = [];
foreach ([['getMountsIn', $mountsIn], ['getAll', $all]] as [$source, $list]) {
	foreach ($list as $i => $mount) {
		if (!($mount instanceof \OCP\Files\Mount\IMountPoint)) {
			continue;
		}
		$key = $source . ':' . $mount->getMountPoint();
		if (isset($printed[$key])) {
			continue;
		}
		$printed[$key] = true;
		out('mount', $source . ' | mountPoint=' . $mount->getMountPoint()
			. ' | storageId=' . var_export($mount->getStorageId(), true)
			. ' | numericStorageId=' . var_export($mount->getNumericStorageId(), true)
			. ' | mountType=' . $mount->getMountType()
			. ' | provider=' . $mount->getMountProvider());
		attempt('mount_storage', static function () use ($mount, $source): string {
			$storage = $mount->getStorage();
			return $source . ' | class=' . ($storage === null ? 'null' : get_class($storage))
				. ' | getId=' . ($storage?->getId() ?? 'null')
				. ' | cacheNumeric=' . ($storage === null ? 'null' : $storage->getCache()->getNumericStorageId());
		});
	}
}

// --------------------------------------------------- path resolution ways
section('3. path resolution');
$externalMount = null;
foreach ($mountsIn as $mount) {
	if (!($mount instanceof \OCP\Files\Mount\IMountPoint)) {
		continue;
	}
	$mountPoint = (string)$mount->getMountPoint();
	$prefix = $userFolder->getPath() . '/';
	$relative = str_starts_with($mountPoint, $prefix)
		? substr($mountPoint, strlen($prefix))
		: null;
	out('mount_rel', $mountPoint . ' | relative=' . var_export($relative, true));

	attempt('A_userFolder_ltrim', static function () use ($userFolder, $mountPoint): string {
		$node = $userFolder->get(ltrim($mountPoint, '/'));
		return 'OK ' . $node->getPath();
	});
	attempt('B_rootFolder_mountPoint', static function () use ($rootFolder, $mountPoint): string {
		$node = $rootFolder->get($mountPoint);
		return 'OK ' . $node->getPath();
	});
	if ($relative !== null) {
		attempt('C_userFolder_relative', static function () use ($userFolder, $relative): string {
			$node = $userFolder->get($relative);
			return 'OK ' . $node->getPath() . ' class=' . get_class($node);
		});
	}
	attempt('D_rootFolder_ltrim', static function () use ($rootFolder, $mountPoint): string {
		$node = $rootFolder->get(ltrim($mountPoint, '/'));
		return 'OK ' . $node->getPath();
	});
	attempt('E_findByStorageId', static function () use ($mountManager, $mount): string {
		$byId = $mountManager->findByStorageId((string)$mount->getStorageId());
		return 'count=' . count($byId) . ' points=' . implode(',', array_map(
			static fn ($m) => (string)$m->getMountPoint(),
			$byId,
		));
	});

	// the external mount is the one whose storage id is not a home storage
	$storageId = (string)$mount->getStorageId();
	if ($relative !== null && str_starts_with($storageId, 'local::')) {
		$externalMount = $mount;
	}
}
out('external_mount_found', $externalMount === null ? 'no' : $externalMount->getMountPoint());

// --------------------------------------------- Question 3: scan('') on mount
section('4. scan on the mount root');
$cacheBefore = [];
attempt('filecache_before', static function () use ($db, &$cacheBefore): string {
	$qb = $db->getQueryBuilder();
	$result = $qb->select('fc.name', 'fc.path')->from('filecache')->executeQuery();
	$lines = [];
	while (($row = $result->fetch()) !== false) {
		$lines[] = (string)$row['name'] . '@' . (string)$row['path'];
		$cacheBefore[] = (string)$row['name'];
	}
	$result->closeCursor();
	return implode(' ;; ', $lines);
});

if ($externalMount !== null) {
	$prefix = $userFolder->getPath() . '/';
	$relative = substr((string)$externalMount->getMountPoint(), strlen($prefix));
	$node = null;
	attempt('resolve_mount_node', static function () use ($userFolder, $relative, &$node): string {
		$node = $userFolder->get($relative);
		return 'OK ' . $node->getPath() . ' class=' . get_class($node);
	});
	if ($node instanceof \OCP\Files\Folder) {
		attempt('scan_storage', static function () use ($node): string {
			$storage = $node->getStorage();
			return get_class($storage) . ' | getId=' . $storage->getId()
				. ' | cacheNumeric=' . $storage->getCache()->getNumericStorageId();
		});
		attempt('scanner_class', static function () use ($node): string {
			return get_class($node->getStorage()->getScanner());
		});
		attempt('scan_empty', static function () use ($node): string {
			$node->getStorage()->getScanner()->scan('');
			return 'OK';
		});
		attempt('scan_slash', static function () use ($node): string {
			$node->getStorage()->getScanner()->scan('/', \OCP\Files\Cache\IScanner::SCAN_RECURSIVE);
			return 'OK';
		});
	}
}

attempt('filecache_after', static function () use ($db): string {
	$qb = $db->getQueryBuilder();
	$result = $qb->select('fc.name', 'fc.path')->from('filecache')->executeQuery();
	$lines = [];
	while (($row = $result->fetch()) !== false) {
		$lines[] = (string)$row['name'] . '@' . (string)$row['path'];
	}
	$result->closeCursor();
	return implode(' ;; ', $lines);
});

section('5. mount root listing after the scan');
if ($externalMount !== null) {
	$prefix = $userFolder->getPath() . '/';
	$relative = substr((string)$externalMount->getMountPoint(), strlen($prefix));
	attempt('listing', static function () use ($userFolder, $relative): string {
		$node = $userFolder->get($relative);
		if (!($node instanceof \OCP\Files\Folder)) {
			return 'not a folder';
		}
		$lines = [];
		foreach ($node->getDirectoryListing() as $child) {
			$lines[] = $child->getName() . ' size=' . $child->getSize() . ' mime=' . $child->getMimetype();
		}
		return implode(' ;; ', $lines);
	});
}

section('done');

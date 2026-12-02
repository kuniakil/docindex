<?php

declare(strict_types=1);

/**
 * Throwaway probe for Task 8 (D7 Reconcile) — v2.
 *
 * Questions:
 *   1. Does IMountPoint::getStorageId() return the `oc_storages.id` string?
 *      And what does IMountPoint::getNumericStorageId() give?
 *   2. How do mount points resolve for a user?
 *      (getMountsIn / getAll / userFolder->get / rootFolder->get)
 *   3. What does IStorage::getScanner()->scan('') do on a mount root — does it
 *      discover files that appeared on the host side?
 */

require_once '/var/www/html/lib/base.php';

\OC_App::loadApps();

$out = fopen('/var/www/html/probe-out.txt', 'w');
if ($out === false) {
	fwrite(STDERR, "cannot open probe-out.txt\n");
	exit(1);
}
register_shutdown_function(static function () use ($out): void {
	$error = error_get_last();
	if ($error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) !== 0) {
		fwrite($out, 'FATAL|' . $error['message'] . ' @ ' . $error['file'] . ':' . $error['line'] . "\n");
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

$server = \OC::$server;

try {
	$mountManager = $server->get(\OCP\Files\Mount\IMountManager::class);
	$rootFolder = $server->get(\OCP\Files\IRootFolder::class);
	$userManager = $server->get(\OCP\IUserManager::class);
	$db = $server->get(\OCP\IDBConnection::class);
} catch (\Throwable $e) {
	out('BOOT_FAIL', get_class($e) . ': ' . $e->getMessage());
	exit(2);
}

section('0. environment');
out('nc_version', $server->getAppManager()->getAppVersion('files'));
out('mounts_before_setup', count($mountManager->getAll()));

// ---------------------------------------------------------------- storages
section('1. oc_storages table');
try {
	$qb = $db->getQueryBuilder();
	$result = $qb->select('id', 'numeric_id')->from('storages')->executeQuery();
	while (($row = $result->fetch()) !== false) {
		out('storage', (string)$row['id'] . ' | numeric_id=' . (int)$row['numeric_id']);
	}
	$result->closeCursor();
} catch (\Throwable $e) {
	out('storages_fail', get_class($e) . ': ' . $e->getMessage());
}

// ------------------------------------------------------------------- users
$uids = [];
try {
	$userManager->callForSeenUsers(function ($user) use (&$uids): void {
		$uids[] = $user->getUID();
	});
} catch (\Throwable $e) {
	out('callForSeenUsers_fail', get_class($e) . ': ' . $e->getMessage());
}
out('seen_users', $uids);
$uid = $uids[0] ?? 'admin';

try {
	$userFolder = $rootFolder->getUserFolder($uid);
	out('user_folder_path', $userFolder->getPath());
} catch (\Throwable $e) {
	out('user_folder_fail', get_class($e) . ': ' . $e->getMessage());
	exit(3);
}

// --------------------------------------------------- mounts of that user
section('2. mounts for the user');
$mountsIn = [];
try {
	$mountsIn = $rootFolder->getMountsIn($userFolder->getPath());
	out('getMountsIn_count', count($mountsIn));
} catch (\Throwable $e) {
	out('getMountsIn_fail', get_class($e) . ': ' . $e->getMessage());
}
try {
	$all = $mountManager->getAll();
	out('getAll_count', count($all));
} catch (\Throwable $e) {
	out('getAll_fail', get_class($e) . ': ' . $e->getMessage());
	$all = [];
}

// print every mount we know about, with all the id flavours
$printed = [];
foreach ([['getMountsIn', $mountsIn], ['getAll', $all]] as [$source, $list]) {
	foreach ($list as $i => $mount) {
		if (!($mount instanceof \OCP\Files\Mount\IMountPoint)) {
			continue;
		}
		$key = $source . ':' . $i . ':' . $mount->getMountPoint();
		if (isset($printed[$key])) {
			continue;
		}
		$printed[$key] = true;
		out('mount', $source . ' | mountPoint=' . $mount->getMountPoint()
			. ' | storageId=' . var_export($mount->getStorageId(), true)
			. ' | numericStorageId=' . var_export($mount->getNumericStorageId(), true)
			. ' | mountType=' . $mount->getMountType()
			. ' | provider=' . $mount->getMountProvider());
		try {
			$storage = $mount->getStorage();
			out('mount_storage', $source . ' | class=' . ($storage === null ? 'null' : get_class($storage))
				. ' | getId=' . ($storage?->getId() ?? 'null')
				. ' | cacheNumeric=' . ($storage === null ? 'null' : $storage->getCache()->getNumericStorageId()));
		} catch (\Throwable $e) {
			out('mount_storage_fail', $source . ' | ' . get_class($e) . ': ' . $e->getMessage());
		}
	}
}

// --------------------------------------------------- path resolution ways
section('3. path resolution');
foreach ($mountsIn as $i => $mount) {
	if (!($mount instanceof \OCP\Files\Mount\IMountPoint)) {
		continue;
	}
	$mountPoint = (string)$mount->getMountPoint();
	$prefix = $userFolder->getPath() . '/';   // e.g. /admin/files/
	$relative = str_starts_with($mountPoint, $prefix)
		? substr($mountPoint, strlen($prefix))
		: null;
	out('mount_rel', $mountPoint . ' | relative=' . var_export($relative, true));

	// A: user folder + ltrim(mountPoint)  <- the plan's original写法
	try {
		$node = $userFolder->get(ltrim($mountPoint, '/'));
		out('A_userFolder_ltrim', 'OK ' . $node->getPath());
	} catch (\Throwable $e) {
		out('A_userFolder_ltrim', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}

	// B: root folder + raw mount point
	try {
		$node = $rootFolder->get($mountPoint);
		out('B_rootFolder_mountPoint', 'OK ' . $node->getPath());
	} catch (\Throwable $e) {
		out('B_rootFolder_mountPoint', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}

	// C: user folder + path relative to the user home
	if ($relative !== null) {
		try {
			$node = $userFolder->get($relative);
			out('C_userFolder_relative', 'OK ' . $node->getPath() . ' class=' . get_class($node));
		} catch (\Throwable $e) {
			out('C_userFolder_relative', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
		}
	}

	// D: root folder + ltrim(mountPoint)
	try {
		$node = $rootFolder->get(ltrim($mountPoint, '/'));
		out('D_rootFolder_ltrim', 'OK ' . $node->getPath());
	} catch (\Throwable $e) {
		out('D_rootFolder_ltrim', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}

	// E: findByStorageId round trip
	try {
		$byId = $mountManager->findByStorageId((string)$mount->getStorageId());
		out('E_findByStorageId', 'count=' . count($byId) . ' points=' . implode(',', array_map(
			static fn ($m) => (string)$m->getMountPoint(),
			$byId,
		)));
	} catch (\Throwable $e) {
		out('E_findByStorageId', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}
}

// --------------------------------------------- Question 3: scan('') on mount
section('4. scan on the mount root');
foreach ($mountsIn as $i => $mount) {
	if (!($mount instanceof \OCP\Files\Mount\IMountPoint)) {
		continue;
	}
	$mountPoint = (string)$mount->getMountPoint();
	$prefix = $userFolder->getPath() . '/';
	$relative = str_starts_with($mountPoint, $prefix)
		? substr($mountPoint, strlen($prefix))
		: null;
	if ($relative === null) {
		continue;
	}
	try {
		$node = $userFolder->get($relative);
	} catch (\Throwable $e) {
		out('scan_skip', $mountPoint . ' | ' . $e->getMessage());
		continue;
	}
	if (!($node instanceof \OCP\Files\Folder)) {
		out('scan_skip', $mountPoint . ' | not a folder (' . get_class($node) . ')');
		continue;
	}
	out('scan_target', $node->getPath());
	try {
		$storage = $node->getStorage();
		out('scan_storage', get_class($storage) . ' | getId=' . $storage->getId()
			. ' | cacheNumeric=' . $storage->getCache()->getNumericStorageId());
		$scanner = $storage->getScanner();
		out('scanner_class', get_class($scanner));
	} catch (\Throwable $e) {
		out('scan_prep_fail', get_class($e) . ': ' . $e->getMessage());
		continue;
	}
	try {
		$scanner->scan('');
		out('scan_empty', 'OK');
	} catch (\Throwable $e) {
		out('scan_empty', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}
	try {
		$scanner->scan('/', \OCP\Files\Cache\IScanner::SCAN_RECURSIVE);
		out('scan_slash', 'OK');
	} catch (\Throwable $e) {
		out('scan_slash', 'FAIL ' . get_class($e) . ': ' . $e->getMessage());
	}
}

// ------------------------------ what does the mount root folder list now?
section('5. mount root listing after the scan');
foreach ($mountsIn as $i => $mount) {
	if (!($mount instanceof \OCP\Files\Mount\IMountPoint)) {
		continue;
	}
	$mountPoint = (string)$mount->getMountPoint();
	$prefix = $userFolder->getPath() . '/';
	$relative = str_starts_with($mountPoint, $prefix)
		? substr($mountPoint, strlen($prefix))
		: null;
	if ($relative === null) {
		continue;
	}
	try {
		$node = $userFolder->get($relative);
		if (!($node instanceof \OCP\Files\Folder)) {
			continue;
		}
		foreach ($node->getDirectoryListing() as $child) {
			out('child', $child->getName() . ' | size=' . $child->getSize() . ' | mime=' . $child->getMimetype());
		}
	} catch (\Throwable $e) {
		out('listing_fail', get_class($e) . ': ' . $e->getMessage());
	}
}

section('done');

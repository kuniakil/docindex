<?php

declare(strict_types=1);

/**
 * Throwaway probe for Task 8 (D7 Reconcile) — v5.
 *
 * v3 answered the mount/scanner questions, v4 showed that `getAll()` does not
 * necessarily contain the external mount. v5 asks:
 *
 *   4. When does the external mount appear: in `getAll()` or only in
 *      `getMountsIn($userFolder->getPath())`?
 *   5. Does `Folder::searchByMime()` on the mount root find the files that an
 *      active `scan('')` has just put into the file cache?
 *
 * The second question is the one the whole job stands on: the job scans the
 * storage and then calls `Indexer::enqueueFolder()`, which uses
 * `searchByMime()`. If that returns nothing, the job finds nothing.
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

/** The mounts of one source, one line each. */
function describe(string $source, array $mounts): string {
	$lines = [];
	foreach ($mounts as $mount) {
		if (!($mount instanceof \OCP\Files\Mount\IMountPoint)) {
			continue;
		}
		$lines[] = $source . ' | mountPoint=' . $mount->getMountPoint()
			. ' | storageId=' . var_export($mount->getStorageId(), true)
			. ' | mountType=' . var_export($mount->getMountType(), true);
	}
	return implode(' ;; ', $lines);
}

$server = \OC::$server;

$mountManager = $server->get(\OCP\Files\Mount\IMountManager::class);
$rootFolder = $server->get(\OCP\Files\IRootFolder::class);
$userManager = $server->get(\OCP\IUserManager::class);

section('0. environment');
attempt('nc_version', static fn () => (string)$server->getAppManager()->getAppVersion('files'));

// ------------------------------------------------------------------- users
$uids = [];
attempt('seen_users', static function () use ($userManager, &$uids): string {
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

// ------------------------------------------ when does the mount show up?
section('1. getAll() before any mount setup');
attempt('getAll_count_before', static function () use ($mountManager): string {
	return (string)count($mountManager->getAll());
});
attempt('getAll_before', static function () use ($mountManager): string {
	return describe('getAll', $mountManager->getAll());
});

section('2. getMountsIn() of the user home');
$mountsIn = [];
attempt('getMountsIn_count', static function () use ($rootFolder, $userFolder, &$mountsIn): string {
	$mountsIn = $rootFolder->getMountsIn($userFolder->getPath());
	return (string)count($mountsIn);
});
attempt('getMountsIn', static fn () => describe('getMountsIn', $mountsIn));

section('3. getAll() after the mount setup');
attempt('getAll_count_after', static function () use ($mountManager): string {
	return (string)count($mountManager->getAll());
});
attempt('getAll_after', static function () use ($mountManager): string {
	return describe('getAll', $mountManager->getAll());
});

// --------------------------------------------------- the external mount
$external = null;
foreach ($mountsIn as $mount) {
	if ($mount instanceof \OCP\Files\Mount\IMountPoint
		&& $mount->getMountType() === 'external') {
		$external = $mount;
		break;
	}
}
if ($external === null) {
	out('FATAL', 'no external mount in getMountsIn');
	exit(4);
}
out('external_mount', 'mountPoint=' . $external->getMountPoint()
	. ' | storageId=' . var_export($external->getStorageId(), true)
	. ' | numericStorageId=' . var_export($external->getNumericStorageId(), true));

section('4. findByStorageId()');
attempt('findByStorageId', static function () use ($mountManager, $external): string {
	return describe('findByStorageId', $mountManager->findByStorageId((string)$external->getStorageId()));
});

// ------------------------------------------------- how to resolve a node
section('5. resolving the mount node');
$prefix = $userFolder->getPath() . '/';
$relative = str_starts_with((string)$external->getMountPoint(), $prefix)
	? substr((string)$external->getMountPoint(), strlen($prefix))
	: '';
out('relative_path', $relative);

$node = null;
attempt('resolve_via_userFolder', static function () use ($userFolder, $relative, &$node): string {
	$node = $userFolder->get($relative);
	return 'OK path=' . $node->getPath() . ' class=' . get_class($node);
});
if (!($node instanceof \OCP\Files\Folder)) {
	out('FATAL', 'the mount root is not a folder');
	exit(5);
}

// ------------------------------------------------- what is known already
section('6. before the scan');
attempt('searchByMime_before', static function () use ($node): string {
	$names = [];
	foreach ($node->searchByMime('text/plain') as $child) {
		$names[] = $child->getName();
	}
	return implode(',', $names);
});
attempt('listing_before', static function () use ($node): string {
	$names = [];
	foreach ($node->getDirectoryListing() as $child) {
		$names[] = $child->getName();
	}
	return implode(',', $names);
});

// ------------------------------------------------------------- the scan
section('7. the active scan');
attempt('scanner_class', static function () use ($node): string {
	return get_class($node->getStorage()->getScanner());
});
attempt('scan_empty', static function () use ($node): string {
	$node->getStorage()->getScanner()->scan('');
	return 'OK';
});

// ------------------------------------------------- what the scan brought
section('8. after the scan');
attempt('searchByMime_after', static function () use ($node): string {
	$names = [];
	foreach ($node->searchByMime('text/plain') as $child) {
		$names[] = $child->getName();
	}
	return implode(',', $names);
});
attempt('listing_after', static function () use ($node): string {
	$names = [];
	foreach ($node->getDirectoryListing() as $child) {
		$names[] = $child->getName();
	}
	return implode(',', $names);
});
attempt('node_ids_after', static function () use ($node): string {
	$ids = [];
	foreach ($node->searchByMime('text/plain') as $child) {
		$ids[] = $child->getName() . '#' . $child->getId() . '@' . $child->getPath();
	}
	return implode(' ;; ', $ids);
});

// The find: the file that appeared on the host side must be findable now.
attempt('FIND_new_file_is_searchable', static function () use ($node): string {
	foreach ($node->searchByMime('text/plain') as $child) {
		if ($child->getName() === 'added-after-scan.txt') {
			return 'true';
		}
	}
	return 'false';
});

// The mime types the app indexes, one by one, the way Indexer does it.
section('9. the mime types of the app');
attempt('searchByMime_all', static function () use ($node): string {
	$all = [];
	foreach (['text/plain', 'image/jpeg', 'application/pdf'] as $mime) {
		$names = [];
		foreach ($node->searchByMime($mime) as $child) {
			$names[] = $child->getName();
		}
		$all[] = $mime . '=[' . implode(',', $names) . ']';
	}
	return implode(' ', $all);
});

// The candidate() test of the Indexer: the path must look like a user file.
section('10. the path shape');
attempt('paths', static function () use ($node): string {
	$paths = [];
	foreach ($node->searchByMime('text/plain') as $child) {
		$paths[] = $child->getPath();
	}
	return implode(' ;; ', $paths);
});

section('done');

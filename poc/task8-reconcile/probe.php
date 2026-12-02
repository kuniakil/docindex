<?php

declare(strict_types=1);

/**
 * Throwaway probe for Task 8 (D7 Reconcile) — v4.
 *
 * v3 answered the mount and scanner questions. v4 answers the question that
 * the rest of the job depends on:
 *
 *   4. Does `Folder::searchByMime()` on a mount root find the files that an
 *      active `scan('')` has just put into the file cache?
 *
 * This is the path the real job takes: scan the storage, then enqueue the
 * folder. If searchByMime() does not see the mount root, the job would find
 * nothing and the whole thing would be pointless.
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

// ---------------------------------------------------- the external mount
section('1. the external mount');
$mount = null;
attempt('find_external_mount', static function () use ($mountManager, &$mount): string {
	foreach ($mountManager->getAll() as $candidate) {
		if (!($candidate instanceof \OCP\Files\Mount\IMountPoint)) {
			continue;
		}
		if ($candidate->getMountType() === 'external') {
			$mount = $candidate;
			return 'mountPoint=' . $candidate->getMountPoint()
				. ' | storageId=' . var_export($candidate->getStorageId(), true)
				. ' | numericStorageId=' . var_export($candidate->getNumericStorageId(), true);
		}
	}
	return 'none found';
});
if ($mount === null) {
	out('FATAL', 'no external mount');
	exit(4);
}

// The path the real job uses: the mount point is a path in the root of the
// file system, so it is trimmed and resolved against the root folder.
$relative = trim((string)$mount->getMountPoint(), '/');
out('relative_path', $relative);

$node = null;
attempt('resolve_mount_node', static function () use ($rootFolder, $relative, &$node): string {
	$node = $rootFolder->get($relative);
	return 'OK path=' . $node->getPath() . ' class=' . get_class($node);
});
if (!($node instanceof \OCP\Files\Folder)) {
	out('FATAL', 'the mount root is not a folder');
	exit(5);
}

// ------------------------------------------------- what is known already
section('2. before the scan');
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
section('3. the active scan');
attempt('scanner_class', static function () use ($node): string {
	return get_class($node->getStorage()->getScanner());
});
attempt('scan_empty', static function () use ($node): string {
	$node->getStorage()->getScanner()->scan('');
	return 'OK';
});

// ------------------------------------------------- what the scan brought
section('4. after the scan');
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
section('5. the mime types of the app');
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

section('done');

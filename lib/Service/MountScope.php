<?php

declare(strict_types=1);

namespace OCA\OcrSearch\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\IDBConnection;

/**
 * Which storages may be indexed.
 *
 * The administrator lists the host paths that are allowed, for example
 * `/mnt/external,/mnt/kuniaki/文件`. A Nextcloud storage that serves such a
 * path is listed in the `storages` table with an id like
 * `local::/mnt/external/`; the file cache refers to it by `numeric_id`.
 *
 * An empty list means: every storage the user can reach is allowed.
 */
class MountScope {
	public function __construct(
		private IDBConnection $db,
		private Settings $settings,
	) {
	}

	/**
	 * @return string|null why the file is out of scope, null when it is allowed
	 */
	public function reason(File $file): ?string {
		$mounts = $this->settings->mounts();
		if ($mounts === []) {
			return null;
		}
		$storageId = $this->storageIdOf($file);
		if ($storageId === '') {
			return 'the storage of the file is unknown';
		}
		return $this->allowsStorageId($storageId) ? null : 'outside the configured mounts';
	}

	/**
	 * Whether a storage id (e.g. `local::/mnt/external/`) is in the whitelist.
	 *
	 * The whitelist holds host paths, so the storage id is matched as
	 * `local::<host path>`. An empty whitelist allows every storage.
	 *
	 * @param string $storageId the id from `oc_storages.id`
	 */
	public function allowsStorageId(string $storageId): bool {
		$mounts = $this->settings->mounts();
		if ($mounts === []) {
			return true;
		}
		foreach ($mounts as $mount) {
			if ($storageId === 'local::' . $mount
				|| str_starts_with($storageId, 'local::' . $mount . '/')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The storage id of a file, e.g. `local::/mnt/external/`.
	 *
	 * The file cache knows the numeric id of the storage; the `storages`
	 * table turns it into the readable id.
	 */
	private function storageIdOf(File $file): string {
		$cache = $file->getStorage()->getCache();
		$numericId = $cache->getNumericStorageId();
		if ($numericId < 0) {
			return '';
		}
		$qb = $this->db->getQueryBuilder();
		$result = $qb->select('id')->from('storages')
			->where($qb->expr()->eq('numeric_id', $qb->createNamedParameter($numericId, IQueryBuilder::PARAM_INT)))
			->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();
		return $row === false ? '' : (string)$row['id'];
	}
}

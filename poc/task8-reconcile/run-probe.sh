#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Throwaway probe for Task 8 (D7 Reconcile) — GitHub Actions cloud runner only.
#
# Answers:
#   1. IMountPoint::getStorageId() == oc_storages.id ?
#   2. How does a mount point path resolve (user folder vs root folder)?
#   3. What does IStorage::getScanner()->scan('') do on a mount root?
#
# Never run this locally (no OrbStack) and never on N100 (production).
# ---------------------------------------------------------------------------
set -uo pipefail

NC=nc
DB=nc-db
EXT_DIR=/mnt/external
HOST_EXT="${RUNNER_TEMP}/ncext"
RESULTS="${RUNNER_TEMP}/probe-results.txt"

: > "$RESULTS"
log() { echo "[probe] $*"; }

occ() { docker exec -u www-data -w /var/www/html "$NC" php occ "$@"; }
db()  { docker exec "$DB" mariadb -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" -N -B -e "$1" 2>&1 | grep -v "Using a password"; }

mkdir -p "$HOST_EXT"
chmod 777 "$HOST_EXT" || true

log "starting mariadb"
docker network create pocnet >/dev/null 2>&1 || true
docker rm -f "$NC" "$DB" >/dev/null 2>&1 || true
docker run -d --name "$DB" --network pocnet --network-alias nc-db \
  -e MYSQL_DATABASE="$DB_NAME" -e MYSQL_USER="$DB_USER" \
  -e MYSQL_PASSWORD="$DB_PASS" -e MYSQL_ROOT_PASSWORD="$DB_ROOT" \
  "$DB_TAG" >/dev/null
for i in $(seq 1 90); do
  if docker exec "$DB" mariadb-admin ping -uroot -p"$DB_ROOT" --silent >/dev/null 2>&1; then break; fi
  sleep 2
done
docker exec "$DB" mariadb-admin ping -uroot -p"$DB_ROOT" || { log "DB not ready"; exit 1; }

log "starting nextcloud ($NC_TAG)"
docker run -d --name "$NC" --network pocnet \
  -e MYSQL_HOST=nc-db -e MYSQL_DATABASE="$DB_NAME" \
  -e MYSQL_USER="$DB_USER" -e MYSQL_PASSWORD="$DB_PASS" \
  -e NEXTCLOUD_ADMIN_USER="$NC_ADMIN_USER" -e NEXTCLOUD_ADMIN_PASSWORD="$NC_ADMIN_PASS" \
  -e NEXTCLOUD_TRUSTED_DOMAINS=localhost \
  -v "$HOST_EXT":"$EXT_DIR" \
  "$NC_TAG" >/dev/null

log "waiting for nextcloud install"
for i in $(seq 1 120); do
  if docker exec -u root "$NC" grep -q "installed" /var/www/html/config/config.php 2>/dev/null; then break; fi
  sleep 5
done
docker exec -u root "$NC" grep -n "installed" /var/www/html/config/config.php || {
  log "nextcloud install failed"; docker logs "$NC" | tail -50; exit 1; }
for i in $(seq 1 60); do occ status >/dev/null 2>&1 && break; sleep 5; done

# --------------------------------------------------- external storage setup
log "enabling files_external"
occ app:enable files_external 2>&1 | tail -2 || true

EXT_NS=""
CMDS=$(occ list --raw 2>&1)
for ns in files_external files:external; do
  if printf '%s\n' "$CMDS" | grep -cE "^[[:space:]]*${ns}:create" >/dev/null; then EXT_NS="$ns"; break; fi
done
log "external storage command namespace = '$EXT_NS'"
[ -n "$EXT_NS" ] || { log "no external storage namespace"; exit 1; }

CREATED=0
for auth in 'null::null' 'null' 'none'; do
  if occ "$EXT_NS:create" /mnt/external local "$auth" -c datadir="$EXT_DIR" \
      --applicable-user="$NC_ADMIN_USER" > "${RUNNER_TEMP}/occ-create.log" 2>&1; then
    log "external storage created with auth identifier '$auth'"
    CREATED=1
    break
  fi
done
[ "$CREATED" -eq 1 ] || { log "external storage create failed"; cat "${RUNNER_TEMP}/occ-create.log"; exit 1; }

occ "$EXT_NS:list" 2>&1 | tee "${RUNNER_TEMP}/mounts-list.txt" || true

# ------------------------------------------------------- host side content
log "seeding host side content"
printf '繁體中文測試：種子檔案\n' > "$HOST_EXT/seed.txt"
printf 'probe host side file\n' > "$HOST_EXT/probe-host-file.txt"
ls -l "$HOST_EXT"

# Baseline: scan the external mount explicitly so the storage is known to the
# file cache, then add a NEW host file that only an active scanner can find.
occ files:scan --path=/admin/files/mnt/external > "${RUNNER_TEMP}/occ-scan-mount.log" 2>&1 || true
printf 'added after the initial scan\n' > "$HOST_EXT/added-after-scan.txt"
ls -l "$HOST_EXT"

log "storages before the probe"
db "select id, numeric_id from oc_storages" | tee "${RUNNER_TEMP}/storages-before.txt"
log "filecache before the probe"
db "select fc.name, fc.path, fc.size, s.id from oc_filecache fc join oc_storages s on fc.storage=s.numeric_id where fc.name like '%.txt'" | tee "${RUNNER_TEMP}/filecache-before.txt"

# ----------------------------------------------------------------- the probe
log "installing the probe script"
docker cp poc/task8-reconcile/probe.php "$NC":/var/www/html/probe.php >/dev/null
docker exec -u root "$NC" chown www-data:root /var/www/html/probe.php

log "running the probe"
docker exec -u www-data -w /var/www/html "$NC" php \
  -d display_errors=1 -d error_reporting=E_ALL \
  /var/www/html/probe.php > "${RUNNER_TEMP}/probe-stderr.txt" 2>&1
RC=$?
log "probe exit code = $RC"
docker cp "$NC":/var/www/html/probe-out.txt "${RUNNER_TEMP}/probe-out.txt" >/dev/null 2>&1 \
  || echo "(no probe-out.txt)" > "${RUNNER_TEMP}/probe-out.txt"
cat "${RUNNER_TEMP}/probe-stderr.txt" | tee -a "$RESULTS"
cat "${RUNNER_TEMP}/probe-out.txt" | tee -a "$RESULTS"

# --------------------------------------------------- did scan('') find it?
log "filecache after the probe"
db "select fc.name, fc.path, fc.size, s.id from oc_filecache fc join oc_storages s on fc.storage=s.numeric_id where fc.name like '%.txt'" | tee "${RUNNER_TEMP}/filecache-after.txt" | tee -a "$RESULTS"
if db "select count(*) from oc_filecache where name='added-after-scan.txt'" | grep -qE '^1$'; then
  echo "FIND|scan_empty_discovered_the_new_host_file=true" | tee -a "$RESULTS"
else
  echo "FIND|scan_empty_discovered_the_new_host_file=false" | tee -a "$RESULTS"
fi

log "mount rows in oc_mounts"
db "select user_id, mount_point, storage_id, mount_id from oc_mounts" | tee "${RUNNER_TEMP}/oc-mounts.txt" | tee -a "$RESULTS"

log "results written to $RESULTS"
cat "$RESULTS"
exit $RC

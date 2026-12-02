#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# POC: external storage host-side change -> discovery mechanism -> FileScannedEvent
#
# 目的（工作表 §8 階段 0）：
#   P1 外部儲存（Local backend）在「主機端」新增檔案後，
#      Nextcloud 的背景掃描（ScanFiles / cron）會不會發現？會不會發出
#      OCP\Files\Events\FileScannedEvent？
#   P2 主動掃描（occ files:scan / occ files_external:scan）對照組
#   P3（選測）sidecar PP-OCRv5 繁中辨識（由 workflow 另一步執行）
#
# 全部在 GitHub Actions 雲端 runner 執行；不碰本機 OrbStack、不碰 N100。
# ---------------------------------------------------------------------------
set -uo pipefail

NC=nc
DB=nc-db
EXT_DIR=/mnt/external
HOST_EXT="${RUNNER_TEMP}/ncext"
EVENTS=/tmp/poc-events.log
RESULTS="${RUNNER_TEMP}/results.txt"
SEED_NAME=seed.txt
TEST_NAME=poc-cjk-test.png

: > "$RESULTS"

log() { echo "[poc] $*"; }
occ() { docker exec -u www-data -w /var/www/html "$NC" php occ "$@"; }
occ_timeout() { local t="$1"; shift; timeout "$t" docker exec -u www-data -w /var/www/html "$NC" php occ "$@"; }
db()  { docker exec "$DB" mariadb -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" -N -B -e "$1" 2>&1 | grep -v "Using a password"; }
events() { docker exec "$NC" sh -c "cat $EVENTS 2>/dev/null || true"; }
evcount() { events | grep -c "$1" || true; }

# 執行一個 occ 命令，完整輸出存檔；失敗時把頭尾都印出來
run_occ() {
  local label="$1"; shift
  local out="${RUNNER_TEMP}/occ-${label}.log"
  occ "$@" > "$out" 2>&1
  local rc=$?
  echo "$rc" > "${out}.rc"
  if [ $rc -ne 0 ]; then
    log "occ $label FAILED (rc=$rc) — head:"
    head -20 "$out"
    log "occ $label — tail:"
    tail -20 "$out"
  else
    tail -5 "$out"
  fi
  return $rc
}

check() {
  local label="$1"
  local cached ev evseed
  cached=$(db "select count(*) from oc_filecache where name='$TEST_NAME'")
  ev=$(evcount "$TEST_NAME")
  evseed=$(evcount "$SEED_NAME")
  echo "RESULT|$label|in_filecache=$cached|events_for_test_file=$ev|events_for_seed=$evseed" | tee -a "$RESULTS"
  echo "--- event log after $label ---" >> "$RESULTS"
  events >> "$RESULTS"
  echo "" >> "$RESULTS"
}

# ------------------------------------------------------- host 端目錄準備
mkdir -p "$HOST_EXT"
chmod 777 "$HOST_EXT" || true
ls -ld "$HOST_EXT"

# ---------------------------------------------------------------- containers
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
occ status || true

# ------------------------------------------------------------- listener app
log "installing POC listener app"
docker exec -u root "$NC" mkdir -p /var/www/html/custom_apps/poclistener/lib/AppInfo \
  /var/www/html/custom_apps/poclistener/lib/Listener
docker cp "$RUNNER_TEMP/poclistener/." "$NC":/var/www/html/custom_apps/poclistener/ >/dev/null
docker exec -u root "$NC" chown -R www-data:root /var/www/html/custom_apps/poclistener
occ app:enable poclistener || { log "app:enable failed"; docker exec "$NC" sh -c 'tail -30 /var/www/html/data/nextcloud.log'; exit 1; }

# --------------------------------------------------------- external storage
log "enabling files_external app"
occ app:enable files_external 2>&1 | tail -3 || true
occ list --raw 2>&1 | grep -i "external" | tee "${RUNNER_TEMP}/external-commands.txt" || true

# 指令命名空間：files_external:* 或 files:external:*（依版本而異）
EXT_NS=""
CMDS=$(occ list --raw 2>&1)
for ns in files_external files:external; do
  # 注意：pipefail + `grep -q` 會因 SIGPIPE 讓整條 pipeline 回傳非 0 → 用 grep -c
  if printf '%s\n' "$CMDS" | grep -cE "^[[:space:]]*${ns}:create" >/dev/null; then EXT_NS="$ns"; break; fi
done
log "external storage command namespace = '$EXT_NS'"

log "creating external storage (local backend)"
occ files_external:backends 2>&1 | tee "${RUNNER_TEMP}/backends.txt" || true
CREATED=0
for auth in 'null::null' 'null' 'none'; do
  if run_occ create-external "$EXT_NS:create" /external local "$auth" -c datadir="$EXT_DIR" \
      --applicable-user="$NC_ADMIN_USER"; then
    log "external storage created with auth identifier '$auth'"
    CREATED=1
    break
  fi
done
[ "$CREATED" -eq 1 ] || { log "external storage create failed"; exit 1; }
occ files_external:list 2>&1 | tee "${RUNNER_TEMP}/mounts-list.txt" || true
db "show tables like 'oc_external%'" | tee "${RUNNER_TEMP}/external-tables.txt"
db "describe oc_external_mounts" | tee "${RUNNER_TEMP}/mounts.txt"
MOUNT_ID=$(grep -oE "Storage created with id [0-9]+" "${RUNNER_TEMP}/occ-create-external.log" | grep -oE "[0-9]+" | head -1)
[ -z "$MOUNT_ID" ] && MOUNT_ID=$(db "select mount_id from oc_external_mounts limit 1")
echo "$MOUNT_ID" > "${RUNNER_TEMP}/mountid.txt"
log "mount id = $MOUNT_ID"

# ----------------------------------------------------------- initial state
# seed 檔案：模擬「已存在的外部儲存內容」，且讓 listener 有東西可驗證
printf '繁體中文測試：種子檔案\n' > "$HOST_EXT/$SEED_NAME" || { log "cannot write seed file"; exit 1; }
log "initial scan (files:scan --all) to reach the 'already scanned' state"
run_occ initial-scan files:scan --all || true
head -30 "${RUNNER_TEMP}/occ-initial-scan.log"

MP=$(db "select mount_point from oc_mounts where user_id='$NC_ADMIN_USER' and mount_point like '%external%' limit 1")
[ -z "$MP" ] && MP="/$NC_ADMIN_USER/files/external"
echo "$MP" > "${RUNNER_TEMP}/mountpoint.txt"
log "admin mount point = $MP"
db "select mount_point, storage_id from oc_mounts where user_id='$NC_ADMIN_USER'" | tee -a "$RESULTS"

# sanity：listener 是否真的有收到 FileScannedEvent（以 seed 檔為準）
log "sanity check: events after initial scan"
SEED_EVENTS=$(evcount "$SEED_NAME")
echo "SANITY|listener_events_for_seed_after_initial_scan=$SEED_EVENTS" | tee -a "$RESULTS"
if [ "${SEED_EVENTS:-0}" -eq 0 ]; then
  log "WARNING: listener saw no FileScannedEvent during initial scan - listener may be broken"
  events | head -20
fi

# 清空事件記錄，只觀察「主機端新增檔案」之後的事件
docker exec -u root "$NC" sh -c ": > $EVENTS"

# ------------------------------------------------------ host-side new file
log "creating host-side CJK test file in $HOST_EXT (visible as $EXT_DIR inside the container)"
FONT=$(fc-match -f '%{file}' 'Noto Sans CJK TC' 2>/dev/null || true)
log "CJK font = $FONT"
convert -size 900x400 xc:white -font "$FONT" -pointsize 56 -fill black \
  -annotate +60+200 "繁體中文測試文件 2026-12-02" "$HOST_EXT/$TEST_NAME" \
  || { log "ImageMagick failed"; exit 1; }
ls -l "$HOST_EXT"
docker exec "$NC" ls -l "$EXT_DIR"

check "T0-before-any-trigger"

# ------------------------------------------------------------ trigger matrix
log "T1: cron.php (background jobs, ScanFiles forced due)"
db "update oc_jobs set last_run=0 where class like '%ScanFiles'"
occ_timeout 900 cron.php > "${RUNNER_TEMP}/occ-cron.log" 2>&1 || true
tail -20 "${RUNNER_TEMP}/occ-cron.log"
sleep 5
check "T1-cron"

log "T2: background-job:execute ScanFiles"
occ_timeout 600 background-job:execute --class='OCA\Files\BackgroundJob\ScanFiles' \
  > "${RUNNER_TEMP}/occ-scanfiles.log" 2>&1 || true
tail -20 "${RUNNER_TEMP}/occ-scanfiles.log"
sleep 5
check "T2-scanfiles-background-job"

log "T3: $EXT_NS:scan (files_external 專用掃描)"
occ_timeout 600 "$EXT_NS:scan" "$MOUNT_ID" > "${RUNNER_TEMP}/occ-extscan.log" 2>&1 || true
tail -20 "${RUNNER_TEMP}/occ-extscan.log"
sleep 5
check "T3-files-external-scan"

log "T4: files:scan --path (Utils\\Scanner 主動掃描)"
occ_timeout 600 files:scan --path="$MP" > "${RUNNER_TEMP}/occ-filescan.log" 2>&1 || true
tail -20 "${RUNNER_TEMP}/occ-filescan.log"
sleep 5
check "T4-files-scan-path"

log "T5: files:scan --all (全域主動掃描)"
occ_timeout 900 files:scan --all > "${RUNNER_TEMP}/occ-filescanall.log" 2>&1 || true
tail -20 "${RUNNER_TEMP}/occ-filescanall.log"
sleep 5
check "T5-files-scan-all"

# --------------------------------------------------------------- conclusion
log "final filecache row"
db "select fc.name, fc.path, fc.size, s.id from oc_filecache fc join oc_storages s on fc.storage=s.id where fc.name='$TEST_NAME'" | tee -a "$RESULTS"
log "storages"
db "select id, numeric_id from oc_storages" | tee -a "$RESULTS"

echo "" | tee -a "$RESULTS"
log "results written to $RESULTS"
cat "$RESULTS"

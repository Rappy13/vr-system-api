#!/bin/bash
# 在 backup 容器內執行。
#   backup.sh loop        每天 BACKUP_HOUR 點備份一次
#   backup.sh once [標籤]  立刻備份一次，最後一行印出檔名
set -uo pipefail
umask 077
DIR=/backups

once() {
    local label="${1:-daily}" name tmp
    name="vr_$(date +%Y%m%d_%H%M%S)_${label}.sql.gz"
    tmp="$DIR/.$name.tmp"
    if mysqldump -hdb -uroot --single-transaction --quick --no-tablespaces \
            --set-gtid-purged=OFF --default-character-set=utf8mb4 vr_system | gzip > "$tmp" \
        && gunzip -c "$tmp" | tail -n 1 | grep -q 'Dump completed'; then
        mv "$tmp" "$DIR/$name"
        date '+%Y-%m-%d %H:%M:%S' > "$DIR/LAST_OK"
        prune
        echo "$name"
    else
        rm -f "$tmp"
        echo "$(date '+%F %T') 備份失敗" | tee -a "$DIR/FAILED.log" >&2
        return 1
    fi
}

# 每日備份留 KEEP_DAYS 天；每月 1 日那份留 400 天。手動和搬移前的備份不自動刪。
prune() {
    find "$DIR" -maxdepth 1 -name 'vr_*_daily.sql.gz' ! -name 'vr_??????01_*' -mtime "+$KEEP_DAYS" -delete
    find "$DIR" -maxdepth 1 -name 'vr_??????01_*_daily.sql.gz' -mtime +400 -delete
}

case "${1:-}" in
    once) once "${2:-manual}" ;;
    loop)
        while true; do
            next=$(date -d "today ${BACKUP_HOUR}:00" +%s)
            [ "$next" -le "$(date +%s)" ] && next=$(date -d "tomorrow ${BACKUP_HOUR}:00" +%s)
            sleep $(( next - $(date +%s) ))
            # 失敗就每 10 分鐘再試，最多 6 次
            for _ in 1 2 3 4 5 6; do once daily && break; sleep 600; done
        done ;;
    *) echo "用法：backup.sh once|loop" >&2; exit 2 ;;
esac

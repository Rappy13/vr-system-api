#!/bin/bash
# 檢查後台狀態
source "$(dirname "$0")/lib.sh"
need_setup
docker compose ps --format 'table {{.Service}}\t{{.Status}}'
PORT=$(get_env WEB_PORT)
echo
curl -fsS -o /dev/null "http://localhost:${PORT:-8080}/" && echo "後台：正常" || echo "後台：沒有回應"
echo "最近一次備份：$(cat backups/LAST_OK 2>/dev/null || echo 還沒有)"
echo "最近一次複製到 NAS：$(cat backups/LAST_NAS_OK 2>/dev/null || echo 還沒有設定)"
[ -s backups/FAILED.log ] && { echo "最近的備份失敗紀錄："; tail -n 3 backups/FAILED.log; }
if [ -f /etc/cron.d/firevr-autoupdate ]; then
    echo "自動更新：開啟，最近一次檢查 $(cat .autoupdate/LAST_CHECK 2>/dev/null || echo 還沒有)"
    tail -n 3 .autoupdate/log 2>/dev/null || true
else echo "自動更新：沒有開啟"; fi
echo "目前版本：$(code_rev)"
echo; df -h / | awk 'NR==2{print "硬碟剩餘：" $4 "（已用 " $5 "）"}'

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
echo; df -h / | awk 'NR==2{print "硬碟剩餘：" $4 "（已用 " $5 "）"}'

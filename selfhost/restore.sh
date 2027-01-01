#!/bin/bash
# 用備份檔還原。用法：sudo bash restore.sh backups/檔名.sql.gz
source "$(dirname "$0")/lib.sh"
need_setup
FILE="${1:-}"
[ -n "$FILE" ] || { ls -1t backups/*.sql.gz 2>/dev/null | head -n 20; die "請指定要還原的檔案，例如：sudo bash restore.sh backups/檔名.sql.gz"; }
[ -f "$FILE" ] || die "找不到 $FILE"
gunzip -c "$FILE" | tail -n 1 | grep -q 'Dump completed' || die "這份備份不完整，沒有還原"
echo "這會把這台的資料換成：$(basename "$FILE")"
read -rp "確定請輸入 YES：" a; [ "$a" = YES ] || die "已取消"
replace_db "$FILE"
column -t /tmp/firevr_counts 2>/dev/null || cat /tmp/firevr_counts
say "還原完成"

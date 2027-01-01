#!/bin/bash
# 從線上資料庫（Clever Cloud）複製資料到這台。對線上只讀取，不會修改。
# 可以重複執行，每次都會用線上的最新資料取代這台的資料。
#   migrate.sh          測試用
#   migrate.sh --final  正式切換用：筆數必須完全一致，完成後鎖住，避免之後誤蓋新資料
source "$(dirname "$0")/lib.sh"
need_setup
FINAL=0
case "${1:-}" in "") ;; --final) FINAL=1 ;; *) die "不認得的參數：$1" ;; esac

if [ -n "$(get_env WENT_LIVE)" ]; then
    die "這台已經正式上線，再搬一次會蓋掉新資料。真的需要時，先刪掉 .env 裡的 WENT_LIVE 那一行"
fi

echo "請到 Clever Cloud 的 MySQL 頁面查看連線資訊。輸入的內容只用這一次，不會存檔。"
read -rp  "Host：" SRC_HOST
read -rp  "Port（直接按 Enter 就是 3306）：" SRC_PORT; SRC_PORT=${SRC_PORT:-3306}
read -rp  "Database name：" SRC_DB
read -rp  "User：" SRC_USER
read -rsp "Password（輸入時不會顯示）：" MYSQL_PWD; echo
export MYSQL_PWD
[[ "$SRC_DB" =~ ^[A-Za-z0-9_-]+$ ]] || die "資料庫名稱格式不對"
NET=${SRC_NETWORK:-bridge}

src() {
    local prog="$1"; shift
    docker run --rm -i --network "$NET" -e MYSQL_PWD mysql:8.4 \
        "$prog" -h"$SRC_HOST" -P"$SRC_PORT" -u"$SRC_USER" --default-character-set=utf8mb4 "$@"
}

say "連線到線上資料庫"
src mysql -N -B -e "SELECT CONCAT('MySQL 版本 ', VERSION())" "$SRC_DB" </dev/null || die "連不上，請檢查 Host、User 和 Password"
SQL_MODE=$(src mysql -N -B -e "SELECT @@sql_mode" </dev/null)
OFFSET=$(src mysql -N -B -e "SELECT CONCAT(IF(NOW()<UTC_TIMESTAMP(),'-','+'), TIME_FORMAT(SEC_TO_TIME(ROUND(ABS(TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),NOW()))/900)*900),'%H:%i'))" </dev/null)
B=$(mktemp); A=$(mktemp); trap 'rm -f "$B" "$A"' EXIT
table_counts "$SRC_DB" src mysql > "$B"
grep -q '^License' "$B" || die "線上資料庫裡找不到 License 資料表，請確認資料庫名稱"

say "下載資料（只讀取）"
FILE="backups/vr_$(TZ=CST-8 date +%Y%m%d_%H%M%S)_from-online.sql.gz"
( umask 077; src mysqldump --single-transaction --quick --no-tablespaces --set-gtid-purged=OFF \
    --column-statistics=0 "$SRC_DB" </dev/null | gzip > "$FILE" )
gunzip -c "$FILE" | tail -n 1 | grep -q 'Dump completed' || die "下載不完整，這台的資料沒有動，請再試一次"
table_counts "$SRC_DB" src mysql > "$A"
echo "已存成 $FILE"

# 讓這台資料庫的行為和線上一致
if ! grep -q '^DB_SQL_MODE=' .env || [ "$(get_env DB_SQL_MODE)" != "$SQL_MODE" ] || [ "$(get_env DB_TIME_ZONE)" != "$OFFSET" ]; then
    set_env DB_SQL_MODE "$SQL_MODE"; set_env DB_TIME_ZONE "$OFFSET"
    say "套用和線上相同的資料庫設定"
    docker compose up -d --wait
fi

replace_db "$FILE"

say "核對筆數"
OK=1
while IFS=$'\t' read -r t before; do
    after=$(awk -F'\t' -v t="$t" '$1==t{print $2}' "$A")
    here=$(awk -F'\t' -v t="$t" '$1==t{print $2}' /tmp/firevr_counts)
    lo=$before; hi=${after:-$before}; [ "$lo" -le "$hi" ] || { lo=$hi; hi=$before; }
    if [ -n "$here" ] && [ "$here" -ge "$lo" ] && [ "$here" -le "$hi" ]; then r="✓"; else r="✗ 不一致"; OK=0; fi
    printf '  %-20s 線上 %-7s 這台 %-7s %s\n' "$t" "${after:-?}" "${here:-無}" "$r"
done < "$B"
[ "$OK" = 1 ] || die "筆數不一致，先不要切換"
if ! cmp -s "$B" "$A"; then
    [ "$FINAL" = 0 ] || die "搬移途中線上還有新資料寫入。請先確認 Render 已經停掉，再重新執行"
    echo "搬移途中線上有新資料寫入，測試時沒關係。"
fi
if [ "$FINAL" = 1 ]; then
    set_env WENT_LIVE "$(TZ=CST-8 date +%F)"
    say "正式搬移完成，已鎖住。現在可以把 api.gprosafety.com 切到這台"
else
    say "搬移完成"
fi

# 共用函式，由其他腳本載入
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")"

say() { printf '\n\033[1;32m▶ %s\033[0m\n' "$*"; }
die() { printf '\n\033[1;31m✗ %s\033[0m\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "請在指令前面加 sudo"

# 寫入 .env 的一個設定（值不會顯示在畫面上）
set_env() {
    local tmp; tmp=$(mktemp ./.env.XXXXXX)
    { grep -v "^$1=" .env 2>/dev/null || true; printf '%s=%s\n' "$1" "$2"; } > "$tmp"
    chmod 600 "$tmp"; mv "$tmp" .env
}
get_env() { sed -n "s/^$1=//p" .env 2>/dev/null | tail -n 1; }

need_setup() { [ -f .env ] || die "還沒安裝，請先執行 sudo bash setup.sh"; }

# 以 root 在本機資料庫執行；SQL 從參數或標準輸入
db_root() { docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql --default-character-set=utf8mb4 -uroot "$@"' sh "$@"; }

# 印出每張表的筆數：表名<TAB>筆數。$1=資料庫名稱，其餘是執行 mysql 的指令
table_counts() {
    local name="$1" t n; shift
    local tables; tables=$("$@" -N -B -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$name' AND table_type='BASE TABLE' ORDER BY 1" </dev/null)
    for t in $tables; do
        n=$("$@" -N -B -e "SELECT COUNT(*) FROM \`$name\`.\`$t\`" </dev/null)
        printf '%s\t%s\n' "$t" "$n"
    done
}

# 把備份檔匯入指定的資料庫（會先清空該資料庫）
load_into() {
    db_root -e "DROP DATABASE IF EXISTS \`$2\`; CREATE DATABASE \`$2\` CHARACTER SET utf8mb4"
    gunzip -c "$1" | db_root "$2"
}

# 先在暫存資料庫試匯入，成功才換掉正式資料。換之前會先備份目前的資料。
replace_db() {
    local file="$1" safety
    say "試匯入到暫存資料庫"
    load_into "$file" vr_import
    table_counts vr_import db_root > /tmp/firevr_counts
    grep -q '^License' /tmp/firevr_counts || die "這份檔案裡沒有 License 資料表，已停止，原本的資料沒有動"
    say "備份這台目前的資料"
    safety=$(docker compose exec -T backup bash /backup.sh once before-replace | tail -n 1)
    echo "已存成 backups/$safety"
    docker compose stop web
    load_into "$file" vr_system
    db_root -e "DROP DATABASE vr_import"
    docker compose start web
}

# 更新和自動更新不能同時執行
lock_update() { exec 9>/run/firevr-update.lock; flock "$@" 9; }

# 目前程式的版本，更新後可從 /version.txt 查看
code_rev() { git -C .. log -1 --format='%h %cs'; }

# 確認後台能正常回應、查得到資料庫，而且跑的是指定的版本
check_web() {
    local port base path body code
    port=$(get_env WEB_PORT); base="http://localhost:${port:-8080}"
    [ "$(curl -fsS -m 10 "$base/version.txt")" = "$1" ] || { echo "版本不對"; return 1; }
    for path in license.html record.html; do
        curl -fsS -m 10 -o /dev/null "$base/$path" || { echo "$path 打不開"; return 1; }
    done
    for path in 'load_license.php?serial_code=__check__' 'load_vr_record.php?user=__check__' \
                validate_license.php save_vr_record.php update_license.php login.php; do
        # 查詢不存在的資料或不完整的請求，正常時會回傳 JSON，不會寫入任何東西
        body=$(curl -sS -m 10 -w '\n%{http_code}' "$base/api/$path") || { echo "$path 沒有回應"; return 1; }
        code=${body##*$'\n'}
        if [ "$code" -ge 500 ] || [[ "$body" != '{'*'"success"'* ]]; then
            echo "$path 回應異常"; return 1
        fi
    done
}

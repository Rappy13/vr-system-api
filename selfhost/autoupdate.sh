#!/bin/bash
# 自動更新：每 5 分鐘檢查 GitHub 的 main，有新版就更新網頁和 API。
#   autoupdate.sh on | off
#   autoupdate.sh run    由排程執行
# 更新前先備份；更新後檢查不通過就退回上一版，而且不再嘗試那一版。
source "$(dirname "$0")/lib.sh"
need_setup
CRON=/etc/cron.d/firevr-autoupdate
DIR=.autoupdate
BRANCH=$(get_env AUTO_BRANCH); BRANCH=${BRANCH:-main}
mkdir -p "$DIR"

log() { echo "$(TZ=CST-8 date '+%F %T') $*" | tee -a "$DIR/log"; }
fetch() { timeout 120 git -C .. fetch -q origin "+refs/heads/$BRANCH:refs/remotes/origin/$BRANCH"; }

# 這一版有問題：記下來，不再重試
reject() { echo "$new" > "$DIR/BAD"; log "✗ $rev 沒有更新：$1"; return 1; }

run() {
    local old new rev why
    fetch 2>/dev/null || return 0     # 斷網時下次再檢查
    TZ=CST-8 date '+%F %T' > "$DIR/LAST_CHECK"
    old=$(git -C .. rev-parse HEAD); new=$(git -C .. rev-parse "origin/$BRANCH")
    [ "$old" != "$new" ] || return 0
    [ "$(cat "$DIR/BAD" 2>/dev/null || true)" != "$new" ] || return 0
    rev=$(git -C .. log -1 --format='%h %cs' "$new")
    git -C .. diff --quiet HEAD || { reject "這台的程式檔案被手動改過"; return; }
    git -C .. cat-file -e "$new:selfhost/autoupdate.sh" 2>/dev/null || { reject "這一版沒有自架檔案"; return; }
    git -C .. diff --quiet "$old" "$new" -- selfhost/docker-compose.yml || { reject "主機設定有改，請手動執行 sudo bash update.sh"; return; }

    log "開始更新到 $rev"
    docker compose exec -T backup bash /backup.sh once before-update >/dev/null || { log "✗ 備份失敗，先不更新"; return 1; }
    docker tag firevr-web:latest firevr-web:prev
    git -C .. checkout -q -B "$BRANCH" "origin/$BRANCH" || { reject "程式切換失敗"; return; }
    if GIT_REV=$rev docker compose build web >"$DIR/build.log" 2>&1; then
        if docker compose up -d --no-deps --no-build --wait --wait-timeout 120 web >>"$DIR/build.log" 2>&1 && why=$(check_web "$rev"); then
            rm -f "$DIR/BAD"; docker image prune -f >/dev/null
            log "✓ 已更新到 $rev"
            return 0
        fi
        why="更新後不正常（${why:-無法啟動}）"
    else
        why="建置失敗"
    fi
    git -C .. checkout -q -B "$BRANCH" "$old"
    docker tag firevr-web:prev firevr-web:latest
    docker compose up -d --no-deps --no-build --wait --wait-timeout 120 web >>"$DIR/build.log" 2>&1 || log "✗ 退回上一版後仍然不正常，請儘快處理"
    reject "$why，已退回上一版"
}

case "${1:-}" in
    run) lock_update -n || exit 0; run ;;
    off) rm -f "$CRON"; say "自動更新已關閉" ;;
    on)
        fetch || die "連不上 GitHub"
        git -C .. cat-file -e "origin/$BRANCH:selfhost/autoupdate.sh" 2>/dev/null \
            || die "GitHub 的 $BRANCH 還沒有自架檔案。請先合併 PR，再重新執行"
        command -v cron >/dev/null || apt-get install -y cron
        rm -f "$DIR/BAD"
        lock_update
        run || die "這一版沒有更新成功，自動更新還沒有開啟"
        echo "*/5 * * * * root bash $PWD/autoupdate.sh run >/dev/null 2>&1" > "$CRON"
        say "自動更新已開啟，每 5 分鐘檢查一次。目前版本：$(code_rev)" ;;
    *) die "用法：sudo bash autoupdate.sh on 或 off" ;;
esac

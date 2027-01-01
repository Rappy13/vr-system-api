#!/bin/bash
# 更新到 GitHub 上的最新程式。更新前會先備份。
source "$(dirname "$0")/lib.sh"
need_setup
lock_update
docker compose exec -T backup bash /backup.sh once before-update
git -C .. pull --ff-only
# 重新載入，這次抓到的新函式才會生效
source ./lib.sh
GIT_REV=$(code_rev); export GIT_REV
docker compose up -d --build --wait
check_web "$GIT_REV" || die "更新後檢查沒有通過，請截圖回報"
say "更新完成，目前版本：$GIT_REV"

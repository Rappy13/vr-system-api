#!/bin/bash
# 更新到 GitHub 上的最新程式。更新前會先備份。
source "$(dirname "$0")/lib.sh"
need_setup
docker compose exec -T backup bash /backup.sh once before-update
git -C .. pull --ff-only
docker compose up -d --build --wait
say "更新完成，目前版本：$(git -C .. log -1 --format='%h %s')"

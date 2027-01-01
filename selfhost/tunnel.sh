#!/bin/bash
# 設定 Cloudflare Tunnel，讓外面連得到這台
source "$(dirname "$0")/lib.sh"
need_setup
echo "請貼上 Cloudflare 建立 Tunnel 時顯示的指令或 token（貼上後不會顯示）："
read -rs RAW; echo
TOKEN=$(grep -oE 'eyJ[A-Za-z0-9_=+/-]{40,}' <<<"$RAW" | head -n 1 || true)
[ -n "$TOKEN" ] || die "內容裡找不到 token（應該是 eyJ 開頭的一長串）"
set_env TUNNEL_TOKEN "$TOKEN"
set_env COMPOSE_PROFILES tunnel
docker compose up -d --force-recreate tunnel
say "已啟動，等待連線"
for _ in $(seq 20); do
    docker compose logs --since 90s tunnel 2>&1 | grep -q 'Registered tunnel connection' && { say "Tunnel 已連線"; exit 0; }
    sleep 2
done
docker compose logs --tail 15 tunnel
die "40 秒內沒有連上。請檢查 token，以及公司網路是否允許對外連 7844 埠"

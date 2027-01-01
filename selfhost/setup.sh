#!/bin/bash
# 第一次安裝：裝 Docker、產生密碼、啟動後台。重複執行不會清掉資料。
source "$(dirname "$0")/lib.sh"

if ! docker compose version >/dev/null 2>&1; then
    say "安裝 Docker"
    . /etc/os-release
    [ "$ID" = ubuntu ] || die "這個腳本只支援 Ubuntu"
    apt-get update
    apt-get install -y ca-certificates curl
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    cat > /etc/apt/sources.list.d/docker.sources <<EOF
Types: deb
URIs: https://download.docker.com/linux/ubuntu
Suites: ${UBUNTU_CODENAME:-$VERSION_CODENAME}
Components: stable
Architectures: $(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/docker.asc
EOF
    apt-get update
    apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
    systemctl enable --now docker
fi

if [ -z "$(get_env DB_PASS)" ]; then
    # 資料還在、設定檔卻不見時不能重設密碼，否則後台會連不上資料庫
    if docker volume inspect firevr_db_data >/dev/null 2>&1; then
        die "找到舊的資料庫，但設定檔 .env 不見了。請先找回 .env，不要重新安裝"
    fi
    say "產生資料庫密碼（存在 selfhost/.env，不會顯示）"
    set_env DB_ROOT_PASS "$(openssl rand -hex 24)"
    set_env DB_PASS "$(openssl rand -hex 24)"
fi
install -d -m 700 backups

say "建置並啟動（第一次約需幾分鐘）"
docker compose up -d --build --wait

PORT=$(get_env WEB_PORT); PORT=${PORT:-8080}
curl -fsS "http://localhost:$PORT/" | grep -q 'VR System API' || die "後台沒有回應，請執行 sudo docker compose logs web"
IP=$(hostname -I | awk '{print $1}')
say "完成。在同一個網路的電腦打開 http://$IP:$PORT/ 應該會看到 VR System API"
db_root -N -B -e "SHOW TABLES FROM vr_system" | grep -q License || echo "資料庫還是空的，下一步請執行：sudo bash migrate.sh"

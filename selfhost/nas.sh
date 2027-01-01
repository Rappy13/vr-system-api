#!/bin/bash
# 設定每天把備份複製到公司 NAS。之後由排程執行：nas.sh sync
source "$(dirname "$0")/lib.sh"
need_setup
MNT=/mnt/firevr-nas

sync_now() {
    mountpoint -q "$MNT" || timeout 60 mount "$MNT" || { echo "$(date '+%F %T') NAS 連不上" >> backups/FAILED.log; return 1; }
    if timeout 1800 rsync -rt --include='vr_*.sql.gz' --exclude='*' backups/ "$MNT/"; then
        TZ=Asia/Taipei date '+%Y-%m-%d %H:%M:%S' > backups/LAST_NAS_OK
        # 每天的備份在 NAS 上保留約 13 個月
        find "$MNT" -maxdepth 1 -name 'vr_*_daily.sql.gz' -mtime +400 -delete
    else
        echo "$(date '+%F %T') 複製到 NAS 失敗" >> backups/FAILED.log; return 1
    fi
}

[ "${1:-}" = sync ] && { sync_now; exit; }

apt-get install -y cifs-utils rsync cron
read -rp  "NAS 的 IP：" IP
read -rp  "共用資料夾名稱：" SHARE
read -rp  "NAS 帳號：" U
read -rsp "NAS 密碼（輸入時不會顯示）：" P; echo
[[ "$IP" =~ ^[A-Za-z0-9.-]+$ ]] || die "IP 格式不對"
[[ "$SHARE" != *[[:space:]]* && -n "$SHARE" ]] || die "共用資料夾名稱不能有空白"
( umask 077; printf 'username=%s\npassword=%s\n' "$U" "$P" > /etc/firevr-nas.cred )
mkdir -p "$MNT"
if mountpoint -q "$MNT"; then umount "$MNT"; fi
sed -i "\# $MNT cifs #d" /etc/fstab
echo "//$IP/$SHARE $MNT cifs credentials=/etc/firevr-nas.cred,vers=3.0,uid=0,gid=0,file_mode=0600,dir_mode=0700,_netdev,nofail 0 0" >> /etc/fstab
systemctl daemon-reload
mount "$MNT" || die "連不上 NAS，請檢查 IP、資料夾名稱、帳號和密碼"
echo "30 * * * * root bash $PWD/nas.sh sync >/dev/null 2>&1" > /etc/cron.d/firevr-nas
docker compose exec -T backup bash /backup.sh once manual >/dev/null
sync_now || die "複製失敗，請確認這個 NAS 帳號可以寫入該資料夾"
say "完成。NAS 上的備份："
ls -lh "$MNT"

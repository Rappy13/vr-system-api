# 自架後台（舊電腦 / Ubuntu）

這個資料夾讓後台、MySQL、每日備份和 Cloudflare Tunnel 在一台 Ubuntu 主機上執行。
Render 使用的是 repo 根目錄的 `Dockerfile`，不會用到這裡的檔案。

所有指令都在主機的 `/opt/firevr/selfhost` 執行：

| 指令 | 用途 |
| --- | --- |
| `sudo bash setup.sh` | 安裝 Docker、產生密碼、啟動。可重複執行 |
| `sudo bash migrate.sh` | 從線上資料庫複製資料（對線上只讀取）。正式切換加 `--final` |
| `sudo bash nas.sh` | 設定把備份每小時同步到 NAS |
| `sudo bash tunnel.sh` | 設定 Cloudflare Tunnel（服務網址填 `http://web:80`） |
| `sudo bash status.sh` | 檢查狀態和最近的備份時間 |
| `sudo bash restore.sh backups/檔名.sql.gz` | 用備份還原 |
| `sudo bash update.sh` | 更新程式（會先備份） |

- 密碼和 token 只存在主機的 `.env`，這個檔案和 `backups/` 都不會進 git。
- 每天台灣時間 03:00 備份，留 30 天；每月 1 日的留約 13 個月。
- `.env` 可加的設定：`DOWNLOAD_URL`、`COURSE_ROSTER`、`WEB_PORT`、`BACKUP_HOUR`、`KEEP_DAYS`，改完執行 `sudo docker compose up -d`。
- 建置時會把網頁的 API 網址改成「從哪台打開就連哪台」，並移除 `debug.php`、`test_proxy.php`、`license_mgr.php`。

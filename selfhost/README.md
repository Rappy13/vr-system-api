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
| `sudo bash autoupdate.sh on` | 開啟自動更新：每 5 分鐘檢查 `main`，有新版就更新，不正常會退回。關閉用 `off` |

- 密碼和 token 只存在主機的 `.env`，這個檔案和 `backups/` 都不會進 git。
- 每天台灣時間 03:00 備份，留 30 天；每月 1 日的留約 13 個月。
- `.env` 可加的設定：`DOWNLOAD_URL`、`COURSE_ROSTER`、`WEB_PORT`、`BACKUP_HOUR`、`KEEP_DAYS`，改完執行 `sudo docker compose up -d`。
- 目前執行的版本可從 `/version.txt` 查看。
- 自動更新只會更新網頁和 API。`docker-compose.yml` 有改時會停下來，要手動執行 `update.sh`。
- 開啟自動更新後，能推送到 `main` 的 GitHub 帳號就能更新這台主機，帳號請開兩步驟驗證。
- 建置時會把網頁的 API 網址改成「從哪台打開就連哪台」，並移除 `debug.php`、`test_proxy.php`、`license_mgr.php`。

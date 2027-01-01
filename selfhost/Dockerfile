# 自架用映像（Render 仍使用 repo 根目錄的 Dockerfile，兩者互不影響）
FROM php:8.2-apache

RUN docker-php-ext-install pdo_mysql

COPY selfhost/apache.conf /etc/apache2/sites-available/000-default.conf
COPY api    /app/api
COPY public /app/public

# 網頁原本寫死連到 Render。這裡改成「從哪台打開就連哪台」，
# 這樣在舊電腦上測試時，不會誤改到線上的資料。
RUN set -e; \
    sed -i -E "s#const BASE = '[^']*'#const BASE = location.origin#" /app/public/*.html; \
    sed -i -E "s#^\\\$BASE_URL = '[^']*'#\$BASE_URL = 'http://localhost'#" /app/api/query.php; \
    rm -f /app/public/debug.php /app/api/test_proxy.php /app/api/license_mgr.php; \
    if grep -rn "vr-system-api.onrender.com" /app; then echo "還有檔案連到線上後台，停止建置"; exit 1; fi

ARG GIT_REV=
RUN echo "$GIT_REV" > /app/public/version.txt
# JS 網址帶上版本，更新後瀏覽器和 Cloudflare 才不會繼續用舊的
RUN sed -i -E "s#(<script src=\"[a-z]+\.js)(\?v=[^\"]*)?\"#\1?v=${GIT_REV%% *}\"#" /app/public/*.html

WORKDIR /app/public
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s CMD curl -fsS -o /dev/null http://localhost/ || exit 1

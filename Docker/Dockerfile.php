# The stack PHP tier — php-fpm behind the portal nginx, and nothing else.
#   docker compose -f 'APK:PODS/Server:Storage:SQL database/Docker/docker-compose.yml' up -d --build
# WHY IT EXISTS: Storage-Portal is nginx:alpine over static trees, and SCAN three
# endpoints are copied into that document root by Vite publicDir. nginx with no
# PHP handler serves a .php file as BYTES — the browser got source text back,
# JSON.parse threw, and every "is the database there" check reported offline
# while MariaDB sat healthy in the same project.
# ⚠️ THE BUILD CONTEXT IS THE REPO ROOT (`context: ../..`), so every COPY below
#    is repo-root-relative. The code could not be bind-mounted: every candidate
#    source path carries a colon and compose renders even the long form back
#    into a string the daemon rejects. So the served tree is a photograph taken
#    at build time, and editing an endpoint needs `up -d --build`.
FROM php:8.3-fpm-alpine

LABEL maintainer="Anthony P. Kuzub <4483@apkaudio.com>"
LABEL description="APK.audio — PHP-FPM tier for the SQL storage stack"

# pdo_mysql, not mysqli: every endpoint connects with `new PDO` and prepares
# with named parameters. It builds on alpine with no extra apk packages.
RUN docker-php-ext-install pdo_mysql

# Listen on TCP, not the default unix socket: nginx is a separate container, so
# a socket on this filesystem is unreachable to it. `fastcgi_pass php:9000` in
# nginx.conf is the other half.
RUN sed -i 's#^listen = .*#listen = 9000#' /usr/local/etc/php-fpm.d/www.conf

# A corpus upload is one POST carrying a chunk of peak records, and the stock
# 8M/1000-variable limits truncate it into a 500 with no message the browser can
# show.
RUN { \
        echo 'post_max_size = 64M'; \
        echo 'upload_max_filesize = 64M'; \
        echo 'max_input_vars = 10000'; \
        echo 'display_errors = Off'; \
        echo 'log_errors = On'; \
        echo 'error_log = /proc/self/fd/2'; \
    } > /usr/local/etc/php/conf.d/zz-apk.ini

EXPOSE 9000

# SCAN three corpus endpoints, and ONLY those three. `public/api/` is the whole
# of what Vite publishes; `Web_Front/tools/api/` is the nine hand-run database
# scripts, one of which drops every table in the corpus — outside publicDir on
# purpose and outside this image for the same reason. The nginx endpoint
# whitelist is the second half, and neither half is sufficient alone.
COPY APK:PODS/POD:APK_THIN/APK:Softapps/SCANALYZER_SUITE/Scanalyzer.Like.audio/Web_Front/public/api/ /srv/scan-api/

# This stack own routes — /api/db/tables and /api/db/query, behind the shell
# Database Browser — plus the lib they share and the schema applier.
COPY ["APK:PODS/POD:database/DATABASE:server:SQL/SRC/api/", "/srv/apk-api/"]

# The schemas and the one-shot that applies them. Both live outside /srv/apk-api:
# nothing under a document root should be a thing that writes DDL.
COPY ["APK:PODS/POD:database/DATABASE:server:SQL/SRC/schema.scanalyzer.mariadb.sql", "/opt/apk/schema.scanalyzer.mariadb.sql"]

# THE SECOND SCHEMA BELONGS TO ANOTHER STACK, AND THAT IS WHY IT IS COPIED HERE:
# Broker-SqlCapture opens its capture session against THIS stack database and
# exits 1 while bus_type is missing, so the delta-capture mirror has to be
# provisioned by whoever provisions the database. It was hand-applied twice and
# both times the next volume threw it away and the capture restart-looped. The
# build context is the repo root, so the BareMetal path is reachable without a
# second copy to drift.
COPY ["APK:PODS/POD:APK_THICK/APK:BareMetal/SRC/Core/DATABASE:schema:SQL/schema/delta-capture.mariadb.sql", "/opt/apk/delta-capture.mariadb.sql"]
RUN mv /srv/apk-api/bin/apply-schema.php /opt/apk/apply-schema.php && rmdir /srv/apk-api/bin

# Fail the BUILD, not the first request, on a syntax error in any endpoint:
# there is no PHP on the host this repository is developed from, so `php -l` at
# build time is the only lint these files get.
RUN set -eu; \
    for f in /srv/scan-api/*.php /srv/apk-api/db/*.php /srv/apk-api/lib/*.php /opt/apk/apply-schema.php; do \
        php -l "$f"; \
    done

# The stack PHP tier — php-fpm behind the portal nginx, and nothing else.
#   docker compose -f 'APK:PODS/Server:Storage:SQL database/Docker/docker-compose.yml' up -d --build
# WHY IT EXISTS: the shell's Database Browser (/api/db/tables, /api/db/query)
# is PHP, and Storage-Portal is nginx:alpine over static trees with no PHP of
# its own. It runs this stack's SRC/db-browser/ (db/ and lib/; its tests/ stay out) and
# nothing from any other repository.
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

# NOT SCANALYZER'S ENDPOINTS (PLAN-3424.01). db_status/get_peaks/upload_peak
# used to be COPYed here out of the Scanalyzer softapp, so this image could not
# build without that checkout and broke whenever Scanalyzer moved a folder.
# They are Scanalyzer's own stack now (SCANALYZER.Like.audio/Docker, scan-api:9000),
# reaching this database through sql-proxy:3306 like any other client.

# This stack own routes — /api/db/tables and /api/db/query, behind the shell
# Database Browser — plus the lib they share.
COPY ["PODS/POD.database/DATABASE.server.SQL/SRC/db-browser/db/", "/srv/apk-api/db/"]
COPY ["PODS/POD.database/DATABASE.server.SQL/SRC/db-browser/lib/", "/srv/apk-api/lib/"]

# NO SCHEMAS AND NO APPLIER HERE. This image used to carry both .sql files and
# apply-schema.php for a Storage-Schema-Init one-shot; the Galera cluster moved
# that job to SQL-Schema-Init (sql-cluster-node:local, SRC/tools/apply-schemas.sh,
# schemas COPYed by Dockerfile.node) and nothing ran the PHP copy any more, so it
# was deleted rather than left as a second list to drift (LOOSE-schema-union-applier).

# Fail the BUILD, not the first request, on a syntax error in any endpoint:
# there is no PHP on the host this repository is developed from, so `php -l` at
# build time is the only lint these files get.
RUN set -eu; \
    for f in /srv/apk-api/db/*.php /srv/apk-api/lib/*.php; do \
        php -l "$f"; \
    done

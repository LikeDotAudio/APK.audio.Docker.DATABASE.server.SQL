# The stack's PHP tier — php-fpm behind the portal's nginx, and nothing else.
#
#   docker compose -f 'APK:DOCKERS/Server:Storage:SQL database/Docker/docker-compose.yml' up -d --build
#
# WHY IT EXISTS. Storage-Portal is `nginx:alpine` over static trees, and SCAN's
# three endpoints (`db_status.php`, `get_peaks.php`, `upload_peak.php`) are
# copied into that document root by Vite's publicDir. nginx with no PHP handler
# serves a `.php` file as BYTES: the browser got the source text back, the
# front end's `JSON.parse` threw, and every "is the database there" check on the
# Scanalyze tab reported offline while MariaDB sat healthy in the same project.
# That is what this image fixes — the database was never unreachable, there was
# nothing on this side of the socket that could speak to it.
#
# THE BUILD CONTEXT IS THE REPO ROOT (`context: ../..` in the compose file), so
# every COPY below is repo-root-relative — the same arrangement as the portal's
# Dockerfile beside this one, and for the same forced reason. The code could not
# be bind-mounted: every candidate source path carries a colon, and compose
# renders even the long `type: bind` form back into a `source:target:ro` string
# the daemon rejects (CLAUDE.md §1). So the served tree is a photograph taken at
# build time, and editing an endpoint needs `up -d --build`, not a `restart`.
FROM php:8.3-fpm-alpine

LABEL maintainer="Anthony P. Kuzub <4483@apkaudio.com>"
LABEL description="APK.audio — PHP-FPM tier for the SQL storage stack"

# pdo_mysql, not mysqli: every endpoint in this stack connects with `new PDO`
# and prepares with named parameters. It builds on alpine with no extra apk
# packages — the mysqlnd driver ships in the base image.
RUN docker-php-ext-install pdo_mysql

# Listen on TCP, not the default unix socket: nginx is a separate container, so
# a socket on this filesystem is unreachable to it. `fastcgi_pass php:9000` in
# nginx.conf is the other half of this line.
RUN sed -i 's#^listen = .*#listen = 9000#' /usr/local/etc/php-fpm.d/www.conf

# A corpus upload is one POST carrying a chunk of peak records — UPLOAD_CHUNK_SIZE
# in `Web_Front/src/peakUpload.ts` — and the stock 8M/1000-variable limits
# truncate it into a 500 with no message the browser can show.
RUN { \
        echo 'post_max_size = 64M'; \
        echo 'upload_max_filesize = 64M'; \
        echo 'max_input_vars = 10000'; \
        echo 'display_errors = Off'; \
        echo 'log_errors = On'; \
        echo 'error_log = /proc/self/fd/2'; \
    } > /usr/local/etc/php/conf.d/zz-apk.ini

EXPOSE 9000

# SCAN's three corpus endpoints, and ONLY those three.
#
# `public/api/` is the whole of what Vite publishes; `Web_Front/tools/api/` is
# the nine hand-run database scripts, one of which drops every table in the
# corpus. Those are outside publicDir on purpose and they are outside this image
# for the same reason — nginx's endpoint whitelist is the second half of that,
# and neither half is sufficient alone.
COPY APK:DOCKERS/APK:audio:WebPortal/SRC/APK:Softapps/SCAN/Web_Front/public/api/ /srv/scan-api/

# This stack's own routes — /api/db/tables and /api/db/query, behind the shell's
# Database Browser — plus the lib they share and the schema applier.
COPY ["APK:DOCKERS/Server:Storage:SQL database/SRC/api/", "/srv/apk-api/"]

# The schemas themselves, and the one-shot that applies them. Both live outside
# /srv/apk-api: nothing under a document root should be a thing that writes DDL,
# even when the router in front of it names only two paths.
COPY ["APK:DOCKERS/Server:Storage:SQL database/SRC/schema.scanalyzer.mariadb.sql", "/opt/apk/schema.scanalyzer.mariadb.sql"]

# THE SECOND SCHEMA BELONGS TO ANOTHER STACK, AND THAT IS WHY IT IS COPIED HERE.
# `Broker-SqlCapture` (Server:Broker:MQTT) opens its capture session against THIS
# stack's database and exits 1 while `bus_type` is missing, so the delta-capture
# mirror has to be provisioned by whoever provisions the database — and that is
# this image. It was hand-applied twice, on 2026-09-06 and 2026-09-07, and both
# times the next volume threw it away and the capture restart-looped. The build
# context is the repo root, so the BareMetal path is reachable without staging a
# second copy for the two trees to drift apart in. PLAN-999.01.
COPY ["APK:DOCKERS/APK:BareMetal/SRC/Core/SQL/schema/delta-capture.mariadb.sql", "/opt/apk/delta-capture.mariadb.sql"]
RUN mv /srv/apk-api/bin/apply-schema.php /opt/apk/apply-schema.php && rmdir /srv/apk-api/bin

# Fail the BUILD, not the first request, on a syntax error in any endpoint.
# There is no PHP on the host this repository is developed from, so `php -l` at
# build time is the only lint these files get before a browser asks for one.
RUN set -eu; \
    for f in /srv/scan-api/*.php /srv/apk-api/db/*.php /srv/apk-api/lib/*.php /opt/apk/apply-schema.php; do \
        php -l "$f"; \
    done

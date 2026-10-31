#!/usr/bin/env bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
# Run the APK:API suite against a real MariaDB, in Docker.
#
# There is no PHP and no MariaDB on this workstation, and the host this code
# ships to is cPanel PHP 7.4 — so the only verification worth having is the one
# that runs the real driver against the real engine. `php -l` proves nothing
# about a BINARY(16) round trip or a foreign key firing in the right order.
#
# SKIPS rather than fails when Docker is absent, for the reason the old check.sh's
# `desktopfit` and `shots` lanes did (retired in 2240c51e5): a developer without Docker is not the
# person to tell about it.
#
#   ./PODS/POD.database/DATABASE.server.SQL/SRC/API/tests/run.sh
set -uo pipefail

API_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# SRC/API → SRC → DATABASE.server.SQL → POD.database → PODS → the APK.audio root.
REPO_ROOT="$(cd "$API_DIR/../../../../.." && pwd)"
# The single source of the delta-capture schema (NODE.BareMetal). Also what
# Dockerfile.php, Dockerfile.node and WEB.Frontend-Assets' deploy.py read.
# APK_DELTA_SCHEMA points it elsewhere (a copy of this repository outside the
# monorepo, or a schema under review) without editing this file.
SCHEMA="${APK_DELTA_SCHEMA:-$REPO_ROOT/PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/delta-capture.mariadb.sql}"
DB=apkapi-test-db

if ! command -v docker >/dev/null 2>&1; then
    echo "    docker not installed - skipped."
    exit 0
fi
if ! docker info >/dev/null 2>&1; then
    echo "    docker is installed but not running - skipped."
    exit 0
fi
if [ ! -f "$SCHEMA" ]; then
    # Never a skip. The schema is the contract this API is written against, and
    # a missing path verified by nothing is how PLAN-38.02 became an outage.
    echo "    MISSING: $SCHEMA" >&2
    exit 1
fi

cleanup() { docker rm -f "$DB" >/dev/null 2>&1 || true; rm -f "$API_DIR/config.php"; }
trap cleanup EXIT

# The installer reads the schema from beside itself; deploy.py stages it the
# same way at upload time. Copying rather than committing is what keeps this
# folder from carrying a second copy: SRC/API/schema.mariadb.sql is gitignored.
cp "$SCHEMA" "$API_DIR/schema.mariadb.sql"

cat > "$API_DIR/config.php" <<'CFG'
<?php
return array(
    'db' => array('host' => '127.0.0.1', 'port' => 3306, 'name' => 'apkcap',
                  'user' => 'root', 'pass' => 'test'),
    'api_key' => 'test-api-key',
    'install_key' => 'test-install-key',
    'cors_origins' => array('https://apk.audio'),
);
CFG

docker rm -f "$DB" >/dev/null 2>&1
docker run -d --name "$DB" -e MARIADB_ROOT_PASSWORD=test -e MARIADB_DATABASE=apkcap \
    mariadb:10.6 >/dev/null || { echo "    could not start MariaDB - skipped."; exit 0; }

for _ in $(seq 1 60); do
    docker exec "$DB" mariadb -uroot -ptest -e 'SELECT 1' apkcap >/dev/null 2>&1 && break
    sleep 1
done

# --mount, never -v: every path in this repository contains a colon, and
# `docker run -v` splits its spec on colons and rejects the result.
docker run --rm --network "container:$DB" \
    --mount "type=bind,source=$API_DIR,target=/app" -w /app \
    -e APK_API_DSN='mysql:host=127.0.0.1;port=3306;dbname=apkcap;charset=utf8mb4' \
    -e APK_API_USER=root -e APK_API_PASS=test \
    php:7.4-cli sh -c '
        docker-php-ext-install pdo_mysql >/dev/null 2>&1
        php -l index.php >/dev/null || exit 1
        for f in lib/*.php routes/*.php; do php -l "$f" >/dev/null || exit 1; done
        php tests/capture.test.php || exit 1
        php -S 127.0.0.1:8080 -t /app /app/index.php >/tmp/srv.log 2>&1 &
        for i in $(seq 1 20); do sleep 0.3; curl -sf http://127.0.0.1:8080/health >/dev/null && break; done
        sh tests/http.test.sh
    '

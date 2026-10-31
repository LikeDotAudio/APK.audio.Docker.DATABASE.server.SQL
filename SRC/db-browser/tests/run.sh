#!/usr/bin/env bash
# The Database Browser's read-only gate (db/query.php, db/tables.php) against a
# real MariaDB, inside the built storage-php image — the PHP that ships.
#     PODS/POD.database/DATABASE.server.SQL/SRC/db-browser/tests/run.sh
# Builds Docker/Dockerfile.php, starts a THROWAWAY mariadb (APK_GATE_TEST_DB,
# default mariadb:11) with the app user's posture (ALL on its database, no
# FILE), seeds a table, a view and a function that writes, and runs
# gate.test.php over HTTP. No port published; everything is
# apk-gate-test-<pid>* and removed on exit.
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../../../../../.." && pwd)"
DB_IMAGE="${APK_GATE_TEST_DB:-mariadb:11}"
IMAGE=storage-php:gate-test
ID="apk-gate-test-$$"
cleanup() { docker rm -f "$ID" >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "== build $IMAGE"
docker build -q -f "$ROOT/PODS/POD.database/DATABASE.server.SQL/Docker/Dockerfile.php" -t "$IMAGE" "$ROOT" >/dev/null || exit 1
docker run -d --name "$ID" --network none -e MARIADB_ROOT_PASSWORD=test \
    -e MARIADB_DATABASE=apkaudio -e MARIADB_USER=apkaudio -e MARIADB_PASSWORD=test "$DB_IMAGE" >/dev/null || exit 1
for _ in $(seq 90); do
    docker exec "$ID" mariadb -uapkaudio -ptest -e 'SELECT 1' apkaudio >/dev/null 2>&1 && break; sleep 1
done
docker exec -i "$ID" mariadb -uroot -ptest apkaudio <<'SQL' || exit 1
CREATE TABLE t (id INT PRIMARY KEY, label VARCHAR(20)) ENGINE=InnoDB;
INSERT INTO t VALUES (1,'a'),(2,'b'),(3,'c'),(4,'d'),(5,'e'),(6,'f'),(7,'g'),(8,'h'),(9,'i'),(10,'j');
CREATE VIEW v_t AS SELECT id, label FROM t;
SET GLOBAL log_bin_trust_function_creators = 1;
DELIMITER //
CREATE FUNCTION side_effect() RETURNS INT MODIFIES SQL DATA
BEGIN INSERT INTO t VALUES (99, 'written'); RETURN 1; END //
DELIMITER ;
GRANT EXECUTE ON apkaudio.* TO 'apkaudio'@'%';
SQL

echo "== gate.test.php"
docker run --rm --network "container:$ID" \
    --mount "type=bind,source=$HERE,target=/tests,readonly" \
    -e SCAN_DB_HOST=127.0.0.1 -e SCAN_DB_USER=apkaudio -e SCAN_DB_PASS=test -e SCAN_DB_NAME=apkaudio \
    --entrypoint sh "$IMAGE" -c '
        php -S 127.0.0.1:8099 -t /srv/apk-api >/tmp/srv.log 2>&1 &
        for i in $(seq 30); do php -r "exit(@fsockopen(\"127.0.0.1\", 8099) ? 0 : 1);" && break; sleep 0.2; done
        php /tests/gate.test.php'

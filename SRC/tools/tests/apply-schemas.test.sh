#!/usr/bin/env bash
# apply-schemas.sh against a real MariaDB 11.4 — the schemas, and the migration ledger.
#     PODS/POD.database/DATABASE.server.SQL/SRC/tools/tests/apply-schemas.test.sh
# Builds Docker/Dockerfile.node (the image SQL-Schema-Init runs), starts one
# plain mariadbd from it on a THROWAWAY internal network (no Galera, no proxy:
# the applier only needs an address), and runs the baked apply-schemas.sh
# against it five ways: first up, second up, a new migration, an edited applied
# migration, a badly named one. Publishes no port, touches nothing of the
# bench's; everything is apk-schema-test-<pid>-* and is removed on exit.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/../../../../../.." && pwd)"
IMAGE=sql-cluster-node:schema-test
ID="apk-schema-test-$$"
WORK="$(mktemp -d)"
cleanup() { docker rm -f "$ID-db" >/dev/null 2>&1; docker network rm "$ID" >/dev/null 2>&1; rm -rf "$WORK"; }
trap cleanup EXIT
pass=0; fail=0
ok()  { pass=$((pass+1)); echo "  ok   $1"; }
bad() { fail=$((fail+1)); echo "  FAIL $1"; }

echo "== build $IMAGE"
docker build -q -f "$ROOT/PODS/POD.database/DATABASE.server.SQL/Docker/Dockerfile.node" -t "$IMAGE" "$ROOT" >/dev/null || exit 1
docker network create --internal "$ID" >/dev/null
# The image's conf.d holds galera.cnf (wsrep on); a tmpfs over it makes this a
# plain single server, which is all the applier needs to talk to.
docker run -d --name "$ID-db" --network "$ID" --network-alias db \
    --entrypoint docker-entrypoint.sh --tmpfs /etc/mysql/conf.d \
    -e MARIADB_ROOT_PASSWORD=test -e MARIADB_DATABASE=apkaudio \
    -e MARIADB_USER=apkaudio -e MARIADB_PASSWORD=test \
    -e SQL_CLUSTER_SST_PASSWORD=test -e SQL_CLUSTER_MONITOR_PASSWORD=test \
    -e SQL_CLUSTER_BACKUP_PASSWORD=test -e SQL_CLUSTER_APP_PASSWORD=test "$IMAGE" mariadbd >/dev/null
up=0
for _ in $(seq 90); do
    docker exec "$ID-db" mariadb -uapkaudio -ptest -e 'SELECT 1' apkaudio >/dev/null 2>&1 && { up=1; break; }
    docker ps -q --filter "name=$ID-db" | grep -q . || break
    sleep 1
done
[ "$up" = 1 ] || { echo "MariaDB did not start:"; docker logs "$ID-db" 2>&1 | tail -5; exit 1; }

# apply [migration dir on the host] — one SQL-Schema-Init run, output in $WORK/out.
apply() {
    local mount=()
    if [ -n "${1:-}" ]; then
        mount=(--mount "type=bind,source=$1,target=/m,readonly" -e APK_MIGRATION_DIR=/m)
    fi
    docker run --rm --network "$ID" "${mount[@]}" \
        -e SQL_CLUSTER_PROXY_HOST=db -e SQL_CLUSTER_APP_USER=apkaudio -e SQL_CLUSTER_APP_PASSWORD=test \
        --entrypoint /usr/local/bin/apply-schemas.sh "$IMAGE" >"$WORK/out" 2>&1
}
sql() { docker exec "$ID-db" mariadb -uapkaudio -ptest -N -B -e "$1" apkaudio; }

echo "== first up"
if apply; then ok "applies every baked schema"; else bad "first up failed: $(cat "$WORK/out")"; fi
grep -q 'schema-ledger.mariadb 1/1' "$WORK/out" && ok "the ledger table is a promised object" || bad "ledger not proven: $(cat "$WORK/out")"
grep -q 'migration 0000-ledger-begins.sql applied' "$WORK/out" && ok "0000 applied once" || bad "0000 not applied"
[ "$(sql 'SELECT COUNT(*) FROM schema_migrations')" = 1 ] && ok "one ledger row" || bad "ledger rows: $(sql 'SELECT * FROM schema_migrations')"

echo "== second up"
if apply; then ok "idempotent"; else bad "second up failed: $(cat "$WORK/out")"; fi
grep -q '0 applied now, 1 already in the ledger' "$WORK/out" && ok "nothing re-applied" || bad "$(tail -1 "$WORK/out")"

echo "== a new migration"
mkdir -p "$WORK/m"
docker run --rm --entrypoint cat "$IMAGE" /opt/apk/migrations/0000-ledger-begins.sql > "$WORK/m/0000-ledger-begins.sql"
printf 'ALTER TABLE schema_migrations ADD COLUMN IF NOT EXISTS note VARCHAR(40) NULL;\n' > "$WORK/m/0001-test-column.sql"
if apply "$WORK/m"; then ok "0001 applies"; else bad "0001 failed: $(cat "$WORK/out")"; fi
[ "$(sql "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='apkaudio' AND TABLE_NAME='schema_migrations' AND COLUMN_NAME='note'")" = 1 ] \
    && ok "the column change landed" || bad "column missing"
apply "$WORK/m" && grep -q '0 applied now, 2 already' "$WORK/out" && ok "and only once" || bad "$(tail -1 "$WORK/out")"

echo "== an applied migration edited"
printf -- '-- edited\n' >> "$WORK/m/0001-test-column.sql"
if apply "$WORK/m"; then bad "an edited migration was accepted"; else
    grep -q 'never edit an applied migration' "$WORK/out" && ok "refused, and says why" || bad "refused without the reason: $(cat "$WORK/out")"
fi

echo "== a badly named migration"
rm -rf "$WORK/m2"; mkdir -p "$WORK/m2"; printf 'DO 0;\n' > "$WORK/m2/add-thing.sql"
if apply "$WORK/m2"; then bad "a migration without NNNN- was accepted"; else
    grep -q 'is not named NNNN-' "$WORK/out" && ok "refused by name" || bad "$(cat "$WORK/out")"
fi

echo
echo "$([ $fail -eq 0 ] && echo PASSED || echo FAILED) ($pass passed, $fail failed)"
[ $fail -eq 0 ]

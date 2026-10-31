#!/bin/bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
#
# apply-schemas.sh — SQL-Schema-Init's whole command. Applies every schema the
# cluster owes its dependants, THROUGH SQL-Proxy, then proves each object exists.
#
# WHAT IT APPLIES AND WHO OWNS IT. The files are baked into this image by
# Dockerfile.node straight from the stack that authors them, never copied into
# this folder, so there is one copy of each:
#   delta-capture.mariadb.sql   APK:BareMetal Core/DATABASE:schema:SQL — Broker-SqlCapture
#   schema.scanalyzer.mariadb.sql   DATABASE.server.SQL/SRC (until SCANALYZER.Like.audio takes it) — scan-api
#   schema.ledger.mariadb.sql   DATABASE.server.SQL/SRC — schema_migrations
#
# SAFE ON EVERY `up`: the schema files are CREATE ... IF NOT EXISTS / CREATE OR
# REPLACE VIEW throughout. They must never gain a DROP.
#
# AND THEN THE MIGRATIONS (audit 2026-10-30): every MIGRATION_DIR/NNNN-*.sql
# in name order that schema_migrations has no row for is applied ONCE and
# recorded with its sha256. A recorded file whose text changed stops the init
# (forward-only: fix with the next number). This is the path a column change
# takes — see SRC/migrations/0000-ledger-begins.sql for the rules.
#
# THE MARIADB CLIENT, NOT A `;` SPLIT. The retired apply-schema.php split on
# semicolons, which breaks on the first DELIMITER block. The client reads
# delimiters properly, and it is already in this image.
#
# THE EXPECTED OBJECTS ARE READ OUT OF THE FILES, not typed: a list written here
# is a second statement of each schema and drifts from it.
#
# THE STATIC GATE READS THIS FILE. NODE.BareMetal's check-schema-union.py takes
# SCHEMA_DIR below, the Dockerfile.node COPYs into it, and the compose service
# whose entrypoint is this script, and refuses a dependant that queries a table
# none of those files creates. Keep SCHEMA_DIR a plain assignment and the glob
# as "$SCHEMA_DIR"/*.sql, or that gate stops being able to read it.
set -uo pipefail

SCHEMA_DIR=/opt/apk/schema
MIGRATION_DIR="${APK_MIGRATION_DIR:-/opt/apk/migrations}"
db="${SQL_CLUSTER_DATABASE:-apkaudio}"

cnf="$(mktemp)"; chmod 600 "$cnf"; trap 'rm -f "$cnf"' EXIT
cat > "$cnf" <<CNF
[client]
host     = ${SQL_CLUSTER_PROXY_HOST:-sql-proxy}
port     = 3306
user     = ${SQL_CLUSTER_APP_USER:-apkaudio}
password = ${SQL_CLUSTER_APP_PASSWORD:?SQL_CLUSTER_APP_PASSWORD is not set}
# ProxySQL presents a self-signed certificate, which the 11.4 client refuses by
# default. The proxy and the nodes are on the compose bridge only.
skip-ssl
CNF
q() { mariadb --defaults-extra-file="$cnf" "$@"; }

# SQL-Proxy answers before it has a writer; SELECT 1 through it only succeeds
# once one of the nodes is ONLINE in the writer hostgroup.
for i in $(seq 1 90); do
    q -N -e "SELECT 1" "$db" >/dev/null 2>&1 && break
    [ "$i" = 90 ] && { echo "schema-init: no writer behind ${SQL_CLUSTER_PROXY_HOST:-sql-proxy} after 180 s" >&2; exit 1; }
    sleep 2
done

ok=1
report=()
for file in "$SCHEMA_DIR"/*.sql; do
    label="$(basename "$file" .sql)"
    if ! q "$db" < "$file"; then
        echo "schema-init: $label failed to apply" >&2
        exit 1
    fi
    # COMMENTS STRIPPED FIRST: the scanalyzer header says "Every statement is
    # CREATE TABLE IF NOT EXISTS, so …" in prose, and read raw that is a table
    # called `IF` (measured on the first run).
    mapfile -t want < <(sed -e 's/--.*$//' "$file" \
                        | grep -ioE 'CREATE[[:space:]]+(OR[[:space:]]+REPLACE[[:space:]]+)?(TABLE|VIEW)[[:space:]]+(IF[[:space:]]+NOT[[:space:]]+EXISTS[[:space:]]+)?`?[A-Za-z0-9_]+' \
                        | awk '{print $NF}' | tr -d '`' | sort -u)
    present=0
    for object in "${want[@]}"; do
        n="$(q -N -B -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$db' AND TABLE_NAME='$object'" 2>/dev/null)"
        if [ "$n" = 1 ]; then
            present=$((present + 1))
        else
            ok=0
            echo "schema-init: $label promises $object and it is not in $db" >&2
        fi
    done
    report+=("$label ${present}/${#want[@]}")
done

echo "schema-init: $(IFS='|'; echo "${report[*]}" | sed 's/|/ | /g') in $db"
[ "$ok" = 1 ] || exit 1

# ---- the migrations: forward-only, once each, checksummed ---------------------
applied=0; held=0
for file in "$MIGRATION_DIR"/*.sql; do
    [ -e "$file" ] || continue
    name="$(basename "$file")"
    version="${name%%-*}"
    if ! [[ "$version" =~ ^[0-9]{4}$ ]] || [ "$version" = "$name" ]; then
        echo "schema-init: migration $name is not named NNNN-<what>.sql" >&2
        exit 1
    fi
    sum="$(sha256sum "$file" | cut -d' ' -f1)"
    recorded="$(q -N -B -e "SELECT sha256 FROM schema_migrations WHERE version='$version'" "$db")" || exit 1
    if [ -n "$recorded" ]; then
        if [ "$recorded" != "$sum" ]; then
            echo "schema-init: migration $name was applied with other text (ledger $recorded, file $sum) — never edit an applied migration; fix forward with the next number" >&2
            exit 1
        fi
        held=$((held + 1))
        continue
    fi
    if ! q "$db" < "$file"; then
        echo "schema-init: migration $name failed to apply (it runs again on the next up)" >&2
        exit 1
    fi
    q -e "INSERT INTO schema_migrations (version, name, sha256) VALUES ('$version', '$name', '$sum')" "$db" || exit 1
    applied=$((applied + 1))
    echo "schema-init: migration $name applied"
done
echo "schema-init: migrations — $applied applied now, $held already in the ledger"

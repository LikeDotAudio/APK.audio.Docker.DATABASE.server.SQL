#!/bin/bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
#
# migrate-from-storage.sh — ONE-TIME copy of `apkaudio` from the single
# Storage-MariaDB into the cluster, leaving out what must never be stored.
#
#   docker compose -f …/DATABASE:cluster:SQL/Docker/docker-compose.yml \
#       run --rm sql-backup migrate-from-storage.sh
#
# STOP Broker-SqlCapture FIRST. A capture still writing to the source during the
# copy closes a session the destination never hears about. The script refuses to
# run while the source has an open session whose heartbeat is under 30 s old.
#
# WHAT IS LEFT OUT, and why it is a filter here rather than a DELETE afterwards:
#   APK.audio/Gui/Live/#                          the meters — ephemeral by
#                                                 contract, never history
#   APK.audio/System/Protocols/komand/monitor/in  a byte mirror of Gui/#, which
#                                                 is already recorded at source
# Their deltas, their topic rows and the identity rows of both are not copied.
# The same two are refused by the capture from now on (PLUGIN:protocol:SQL).
#
# THE SOURCE IS NOT CHANGED. Storage-MariaDB keeps every row, so pointing
# APK_SQL_HOST back at `mariadb` is a complete rollback.
#
# IDEMPOTENT: INSERT IGNORE throughout, keyed by the client-minted GUIDs, so a
# second run after a partial one converges rather than duplicating.
set -euo pipefail

src_host="${SQL_MIGRATE_SOURCE_HOST:-mariadb}"
db="${SQL_CLUSTER_DATABASE:-apkaudio}"
work="$(mktemp -d)"; trap 'rm -rf "$work"' EXIT
chmod 700 "$work"

cat > "$work/src.cnf" <<CNF
[client]
host     = $src_host
user     = ${SQL_MIGRATE_SOURCE_USER:-apkaudio}
password = ${SQL_MIGRATE_SOURCE_PASSWORD:?SQL_MIGRATE_SOURCE_PASSWORD is not set}
skip-ssl
CNF
cat > "$work/dst.cnf" <<CNF
[client]
host     = ${SQL_CLUSTER_PROXY_HOST:-sql-proxy}
user     = ${SQL_CLUSTER_APP_USER:-apkaudio}
password = ${SQL_CLUSTER_APP_PASSWORD:?SQL_CLUSTER_APP_PASSWORD is not set}
skip-ssl
CNF
chmod 600 "$work"/*.cnf
src() { mariadb --defaults-extra-file="$work/src.cnf" -N -B "$db" "$@"; }
dst() { mariadb --defaults-extra-file="$work/dst.cnf" -N -B "$db" "$@"; }

# ---- guard: nobody is still writing to the source ---------------------------
live="$(src -e "SELECT COUNT(*) FROM bus_session WHERE ended_at IS NULL
                AND heartbeat_at > UTC_TIMESTAMP(6) - INTERVAL 30 SECOND")"
if [ "$live" != 0 ]; then
    echo "migrate: $live capture session(s) on $src_host are still beating — stop Broker-SqlCapture first" >&2
    exit 1
fi

# ---- the exclusion, as SQL the dump can carry --------------------------------
EXCLUDED_TOPICS="SELECT topic_guid FROM bus_topic
                  WHERE path = 'APK.audio/Gui/Live' OR path LIKE 'APK.audio/Gui/Live/%'
                     OR path = 'APK.audio/System/Protocols/komand/monitor/in'"
EXCLUDED_DELTAS="SELECT delta_guid FROM bus_delta WHERE topic_guid IN ($EXCLUDED_TOPICS)"

dump() {  # dump <table> [where]
    local table="$1" where="${2:-}"
    local -a args=(--defaults-extra-file="$work/src.cnf" --single-transaction --quick
                   --no-create-info --skip-triggers --complete-insert --insert-ignore
                   --skip-add-locks --skip-disable-keys --max-allowed-packet=64M)
    [ -n "$where" ] && args+=(--where="$where")
    mariadb-dump "${args[@]}" "$db" "$table"
}

# Parents before children, so the copy is valid with FOREIGN_KEY_CHECKS on too.
declare -A WHERE=(
    [bus_identity]="guid NOT IN ($EXCLUDED_DELTAS) AND guid NOT IN ($EXCLUDED_TOPICS)"
    [bus_topic]="topic_guid NOT IN ($EXCLUDED_TOPICS)"
    [bus_delta]="topic_guid NOT IN ($EXCLUDED_TOPICS)"
)
ORDER=(bus_type bus_identity bus_session bus_topic bus_delta
       paths audio_files metadata classification spectral_features musicality envelope)

printf '%-18s %12s %12s\n' table source cluster
fail=0
for table in "${ORDER[@]}"; do
    dump "$table" "${WHERE[$table]:-}" > "$work/$table.sql"
    dst < "$work/$table.sql"
    if [ -n "${WHERE[$table]:-}" ]; then
        want="$(src -e "SELECT COUNT(*) FROM $table WHERE ${WHERE[$table]}")"
    else
        want="$(src -e "SELECT COUNT(*) FROM $table")"
    fi
    have="$(dst -e "SELECT COUNT(*) FROM $table")"
    mark=""; [ "$want" = "$have" ] || { mark="  ← MISMATCH"; fail=1; }
    printf '%-18s %12s %12s%s\n' "$table" "$want" "$have" "$mark"
    rm -f "$work/$table.sql"
done

left_out="$(src -e "SELECT COUNT(*) FROM bus_delta WHERE topic_guid IN ($EXCLUDED_TOPICS)")"
echo "migrate: left out $left_out meter/mirror deltas that must never be stored"
[ "$fail" = 0 ] && echo "migrate: OK" || { echo "migrate: counts disagree" >&2; exit 1; }

#!/bin/bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
#
# backup.sh — SQL-Backup. A hot, consistent, physical backup of the cluster,
# once a day, to a HOST directory.
#
#   backup.sh loop    the service's command: back up when due, sleep, repeat
#   backup.sh now     one backup immediately (docker exec SQL-Backup backup.sh now)
#
# WHY A HOST DIRECTORY AND NOT A NAMED VOLUME. nuke.sh and panic.sh delete every
# named volume by design, and the database this replaces was lost exactly that
# way on 2026-09-16. A backup that dies with the thing it backs up is not one.
#
# WHICH NODE. Any SYNCED node — not the writer by preference, but a backup that
# skips a night because its favourite node was down is the failure to avoid. All
# three datadirs are mounted read-only at /nodes/<node>; mariadb-backup copies
# the files of the node it is connected to, so the connection and the mount
# must name the same node, and they do.
#
# WHAT ONE BACKUP IS. `mariadb-backup --backup --galera-info --stream=mbstream`,
# zstd-compressed, written as .partial and renamed when complete, so a file
# without .partial is whole. `--galera-info` records the cluster position, which
# is what lets a restored node rejoin by IST instead of a full copy.
#
# RETENTION OF BACKUP FILES. This keeps the newest SQL_CLUSTER_BACKUP_KEEP backup
# files and deletes older FILES.
#
# RETENTION OF DATA — CHANGED 2026-09-17. The database used to keep all history
# (the owner's call then: it is how leaks are found). At the bench's write rate
# that was 1.6 GB of bus_delta in five hours, so the owner set a window instead:
# after each successful backup, rows of bus_delta older than
# SQL_CLUSTER_RETENTION_DAYS (default 7) are deleted. It runs AFTER the backup on
# purpose — the night's file still holds the day that is about to leave, so with
# 7 files kept, anything deleted stays recoverable for another week.
# SQL_CLUSTER_RETENTION_DAYS=0 turns the window off (keep everything).
set -uo pipefail

OUT=/backups
KEEP="${SQL_CLUSTER_BACKUP_KEEP:-7}"
AT="${SQL_CLUSTER_BACKUP_AT_UTC:-07:30}"   # 03:30 EDT
NODES="${SQL_CLUSTER_PEERS:-}"
if [ -z "$NODES" ]; then
    case "${SQL_CLUSTER_MODE:-single}" in
        cluster|3|ha) NODES="sql-node-1,sql-node-2,sql-node-3" ;;
        *) NODES="sql-node-1" ;;
    esac
fi
RETENTION_DAYS="${SQL_CLUSTER_RETENTION_DAYS:-7}"
PROXY="${SQL_CLUSTER_PROXY_HOST:-sql-proxy}"
log_dir="${APKAUDIO_LOG_DIR:-}"

say() {
    local line
    line="$(date -u '+%Y-%m-%dT%H:%M:%SZ') backup: $*"
    echo "$line"
    if [ -n "$log_dir" ] && mkdir -p "$log_dir" 2>/dev/null; then
        echo "$line" >> "$log_dir/backup.log" 2>/dev/null || true
    fi
}

cnf() {
    local host="$1" file
    file="$(mktemp)"; chmod 600 "$file"
    cat > "$file" <<CNF
[client]
host     = $host
port     = 3306
user     = backup
password = ${SQL_CLUSTER_BACKUP_PASSWORD:?SQL_CLUSTER_BACKUP_PASSWORD is not set}
skip-ssl
CNF
    echo "$file"
}

# Prefer the node with the lowest ProxySQL weight (the last in the list), so the
# copy leans on a reader rather than the writer.
pick_node() {
    local node file state
    for node in $(echo "${NODES//,/ }" | tr ' ' '\n' | tac); do
        [ -e "/nodes/$node/grastate.dat" ] || continue
        file="$(cnf "$node")"
        state="$(mariadb --defaults-extra-file="$file" --connect-timeout=3 -N -B \
                    -e "SHOW STATUS LIKE 'wsrep_local_state_comment'" 2>/dev/null | awk '{print $2}')"
        rm -f "$file"
        if [ "$state" = "Synced" ]; then echo "$node"; return 0; fi
    done
    return 1
}

backup_now() {
    local node stamp name file rc
    if ! node="$(pick_node)"; then
        say "FAILED — no Synced node reachable among $NODES"
        write_status failed "" ""
        return 1
    fi
    stamp="$(date -u '+%Y%m%dT%H%M%SZ')"
    name="apkaudio-$stamp-$node.mbstream.zst"
    file="$(cnf "$node")"
    say "starting from $node → $OUT/$name"
    # THE PATH MUST BE THE SERVER'S OWN. mariadb-backup takes the datadir from
    # the server it connects to and ignores --datadir when they differ — the
    # first run failed with "cd to /var/lib/mysql/ … ib_logfile0 was not found".
    # So each node's datadir IS /nodes/<node> (galera-start.sh), the path this
    # container mounts it at.
    cd /
    mariadb-backup --defaults-extra-file="$file" --backup --galera-info \
        --datadir="/nodes/$node" --target-dir=/tmp/backup-work \
        --stream=mbstream 2> /tmp/backup-last.log \
      | zstd -q -3 -T0 -o "$OUT/$name.partial"
    rc=("${PIPESTATUS[@]}")
    rm -f "$file"; rm -rf /tmp/backup-work
    if [ "${rc[0]}" = 0 ] && [ "${rc[1]}" = 0 ] && grep -q 'completed OK!' /tmp/backup-last.log; then
        mv "$OUT/$name.partial" "$OUT/$name"
        say "completed $name ($(du -h "$OUT/$name" | cut -f1))"
        write_status ok "$name" "$node"
        prune
        retain_rows
        return 0
    fi
    rm -f "$OUT/$name.partial"
    say "FAILED from $node (mariadb-backup rc=${rc[0]}, zstd rc=${rc[1]}): $(tail -3 /tmp/backup-last.log | tr '\n' ' ')"
    write_status failed "" "$node"
    return 1
}

write_status() {
    printf '{\n  "at": "%s",\n  "result": "%s",\n  "file": "%s",\n  "node": "%s"\n}\n' \
        "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$1" "$2" "$3" > "$OUT/LATEST.json.tmp" \
      && mv "$OUT/LATEST.json.tmp" "$OUT/LATEST.json"
}

prune() {
    local old
    mapfile -t old < <(ls -1t "$OUT"/apkaudio-*.mbstream.zst 2>/dev/null | tail -n +"$((KEEP + 1))")
    for f in "${old[@]}"; do
        rm -f "$f" && say "pruned $(basename "$f") (keeping newest $KEEP)"
    done
}

# retain_rows — delete bus_delta rows older than the window, through the proxy
# (so the delete lands on the writer and certifies once), in batches: one
# DELETE of a day's rows is one huge Galera write-set, and a write-set larger
# than gcache forces every peer into a full SST.
retain_rows() {
    [ "$RETENTION_DAYS" -gt 0 ] 2>/dev/null || { say "retention off (SQL_CLUSTER_RETENTION_DAYS=$RETENTION_DAYS)"; return 0; }
    local file total=0 n
    file="$(mktemp)"; chmod 600 "$file"
    cat > "$file" <<CNF
[client]
host     = $PROXY
port     = 3306
user     = ${SQL_CLUSTER_APP_USER:?SQL_CLUSTER_APP_USER is not set}
password = ${SQL_CLUSTER_APP_PASSWORD:?SQL_CLUSTER_APP_PASSWORD is not set}
database = ${SQL_CLUSTER_DATABASE:-apkaudio}
skip-ssl
CNF
    while :; do
        n="$(mariadb --defaults-extra-file="$file" --connect-timeout=5 -N -B -e \
              "DELETE FROM bus_delta WHERE observed_at < UTC_TIMESTAMP() - INTERVAL $RETENTION_DAYS DAY LIMIT 5000; SELECT ROW_COUNT();" 2>/dev/null | tail -1)"
        [ -n "$n" ] && [ "$n" -gt 0 ] 2>/dev/null || break
        total=$((total + n))
    done
    rm -f "$file"
    say "retention: deleted $total bus_delta row(s) older than $RETENTION_DAYS day(s)"
}

# Seconds since the newest complete backup; a very large number when there is none.
age_of_newest() {
    local newest
    newest="$(ls -1t "$OUT"/apkaudio-*.mbstream.zst 2>/dev/null | head -1)"
    [ -n "$newest" ] || { echo 999999999; return; }
    echo $(( $(date +%s) - $(stat -c %Y "$newest") ))
}

seconds_until_next() {
    local now next
    now="$(date -u +%s)"
    next="$(date -u -d "today $AT" +%s)"
    [ "$next" -le "$now" ] && next="$(date -u -d "tomorrow $AT" +%s)"
    echo $(( next - now ))
}

case "${1:-loop}" in
    now)
        backup_now
        ;;
    loop)
        mkdir -p "$OUT"
        say "scheduler up: daily at $AT UTC, keeping $KEEP files in $OUT"
        # A bench that has never been backed up, or not in a day, is backed up
        # NOW rather than at the next 07:30. Waits for the cluster first.
        if [ "$(age_of_newest)" -gt 86400 ]; then
            for _ in $(seq 1 60); do pick_node >/dev/null && break; sleep 5; done
            # A first backup that fails retries in 15 min, not at tomorrow's slot.
            until backup_now; do sleep 900 & wait $!; done
        fi
        while :; do
            wait_s="$(seconds_until_next)"
            say "next backup in ${wait_s}s"
            sleep "$wait_s" & wait $!
            backup_now || { sleep 900 & wait $!; backup_now; }
        done
        ;;
    *)
        echo "usage: backup.sh loop|now" >&2; exit 2
        ;;
esac

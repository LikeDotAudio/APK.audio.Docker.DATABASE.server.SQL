#!/bin/bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
#
# restore-verify.sh — prove a backup file restores, without touching the cluster.
#
#   docker exec SQL-Backup restore-verify.sh                 # the newest backup
#   docker exec SQL-Backup restore-verify.sh <file>          # a named one
#
# Unpacks the stream into /tmp, runs `mariadb-backup --prepare`, starts a
# PRIVATE mariadbd on it (wsrep off, no networking, its own socket), and prints
# the row count of every table next to the Galera position the backup carries.
# Then shuts it down and deletes the copy. A backup that has never been restored
# is a hope; this is the cheap half of making it a fact.
#
# To restore the CLUSTER from one of these files, see README.md "Restore".
set -euo pipefail

file="${1:-$(ls -1t /backups/apkaudio-*.mbstream.zst 2>/dev/null | head -1)}"
[ -n "$file" ] && [ -f "$file" ] || { echo "restore-verify: no backup file found" >&2; exit 2; }

work="$(mktemp -d /tmp/restore-XXXXXX)"
cleanup() {
    if [ -S "$work.sock" ]; then
        mariadb-admin --socket="$work.sock" -uroot shutdown >/dev/null 2>&1 || true
        sleep 2
    fi
    rm -rf "$work" "$work.sock" "$work.err"
}
trap cleanup EXIT

echo "restore-verify: $(basename "$file") ($(du -h "$file" | cut -f1))"
zstd -dc "$file" | mbstream -x -C "$work"
mariadb-backup --prepare --target-dir="$work" > "$work.err" 2>&1 \
    || { tail -5 "$work.err"; exit 1; }
grep -q 'completed OK!' "$work.err" || { tail -5 "$work.err"; exit 1; }
echo "restore-verify: prepared; galera position $(cat "$work"/mariadb_backup_galera_info 2>/dev/null || echo unknown)"

chown -R mysql:mysql "$work"
# --skip-grant-tables: the restored users' passwords are not this script's to
# know, and the server is reachable only through a socket in /tmp.
mariadbd --user=mysql --datadir="$work" --socket="$work.sock" --skip-networking \
         --wsrep_on=OFF --skip-grant-tables --log-error="$work.err" >/dev/null 2>&1 &
for _ in $(seq 1 60); do
    mariadb --socket="$work.sock" -e "SELECT 1" >/dev/null 2>&1 && break
    sleep 1
done

mariadb --socket="$work.sock" -N -B apkaudio -e "
    SELECT CONCAT(RPAD(TABLE_NAME, 20, ' '), ' ', TABLE_TYPE) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = 'apkaudio' ORDER BY TABLE_NAME" | while read -r name type rest; do
    if [ "$type" = "BASE" ]; then
        printf '  %-20s %s rows\n' "$name" "$(mariadb --socket="$work.sock" -N -B apkaudio -e "SELECT COUNT(*) FROM \`$name\`")"
    else
        printf '  %-20s (view)\n' "$name"
    fi
done
echo "restore-verify: OK"

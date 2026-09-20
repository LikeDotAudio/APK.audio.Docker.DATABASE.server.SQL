#!/bin/bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
#
# cluster-status.sh — one screen that says whether the cluster is whole.
#
#   docker exec SQL-Backup cluster-status.sh
#
# Per node: reachable, wsrep state, cluster size, the last committed seqno, and
# ProxySQL's view of it (WRITER / reader / backup writer / OFFLINE). Exit 0 only
# when every node is Synced in one Primary component of the expected size AND
# ProxySQL has exactly one writer.
set -uo pipefail

nodes="${SQL_CLUSTER_PEERS:-}"
if [ -z "$nodes" ]; then
    case "${SQL_CLUSTER_MODE:-single}" in
        cluster|3|ha) nodes="sql-node-1,sql-node-2,sql-node-3" ;;
        *) nodes="sql-node-1" ;;
    esac
fi
expected="$(echo "${nodes//,/ }" | wc -w)"
cnf="$(mktemp)"; chmod 600 "$cnf"; trap 'rm -f "$cnf"' EXIT
cat > "$cnf" <<CNF
[client]
user     = monitor
password = ${SQL_CLUSTER_MONITOR_PASSWORD:?SQL_CLUSTER_MONITOR_PASSWORD is not set}
skip-ssl
CNF

# ROLES FROM ONLINE ROWS ONLY. The pool keeps a row per (hostgroup, host) it has
# ever used, so a node that was OFFLINE during a restart still has its 9999 row
# after it is the writer again — read in order, that row overwrote WRITER.
declare -A role
while read -r hg host status; do
    [ "$status" = ONLINE ] || continue
    case "$hg" in
        10) role[$host]="WRITER";;
        20) [ "${role[$host]:-}" = "WRITER" ] || role[$host]="backup-writer";;
        30) [ -n "${role[$host]:-}" ] || role[$host]="reader";;
    esac
done < <(mariadb --defaults-extra-file="$cnf" -h "${SQL_CLUSTER_PROXY_HOST:-sql-proxy}" -P 6032 \
            -u clusterstat -p"${SQL_CLUSTER_PROXY_STATS_PASSWORD:?SQL_CLUSTER_PROXY_STATS_PASSWORD is not set}" -N -B \
            -e "SELECT hostgroup, srv_host, status FROM stats_mysql_connection_pool" 2>/dev/null)

ok=1; writers=0
printf '%-12s %-8s %-10s %-5s %-10s %s\n' node state cluster size seqno proxysql
for n in ${nodes//,/ }; do
    row="$(mariadb --defaults-extra-file="$cnf" -h "$n" --connect-timeout=3 -N -B -e "
        SELECT MAX(IF(VARIABLE_NAME='WSREP_LOCAL_STATE_COMMENT', VARIABLE_VALUE, NULL)),
               MAX(IF(VARIABLE_NAME='WSREP_CLUSTER_STATUS',      VARIABLE_VALUE, NULL)),
               MAX(IF(VARIABLE_NAME='WSREP_CLUSTER_SIZE',        VARIABLE_VALUE, NULL)),
               MAX(IF(VARIABLE_NAME='WSREP_LAST_COMMITTED',      VARIABLE_VALUE, NULL))
        FROM information_schema.GLOBAL_STATUS" 2>/dev/null)"
    if [ -z "$row" ]; then
        printf '%-12s %-8s %-10s %-5s %-10s %s\n' "$n" DOWN - - - "${role[$n]:-OFFLINE}"; ok=0; continue
    fi
    read -r state cstatus size seqno <<<"$row"
    printf '%-12s %-8s %-10s %-5s %-10s %s\n' "$n" "$state" "$cstatus" "$size" "$seqno" "${role[$n]:-OFFLINE}"
    [ "$state" = Synced ] && [ "$cstatus" = Primary ] && [ "$size" = "$expected" ] || ok=0
    [ "${role[$n]:-}" = WRITER ] && writers=$((writers + 1))
done
[ "$writers" = 1 ] || { echo "proxysql writers: $writers (want 1)"; ok=0; }
[ "$ok" = 1 ] && echo "cluster: WHOLE" || echo "cluster: DEGRADED"
[ "$ok" = 1 ]

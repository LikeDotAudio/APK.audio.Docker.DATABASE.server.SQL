#!/bin/bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
#
# proxysql-start.sh — SQL-Proxy's entrypoint. Fills the template from the
# environment and starts ProxySQL from it.
#
# `--initial` IS DELIBERATE: ProxySQL otherwise reads its config file only when
# its SQLite datadir is empty and ignores the file forever after, so a password
# or weight changed here would silently not apply. With --initial the file wins
# on every start.
set -euo pipefail

esc() { printf '%s' "$1" | sed -e 's/[\/&|]/\\&/g'; }

# Resolve peers based on SQL_CLUSTER_PEERS or SQL_CLUSTER_MODE
peers="${SQL_CLUSTER_PEERS:-}"
if [ -z "$peers" ]; then
    case "${SQL_CLUSTER_MODE:-single}" in
        cluster|3|ha)
            peers="sql-node-1,sql-node-2,sql-node-3"
            ;;
        *)
            peers="sql-node-1"
            ;;
    esac
fi

servers_block=""
weights=(1000 100 10 5 1)
i=0
for peer in ${peers//,/ }; do
    w="${weights[$i]:-10}"
    if [ $i -gt 0 ]; then
        servers_block="${servers_block},\n"
    fi
    servers_block="${servers_block}    { address=\"$peer\", port=3306, hostgroup=10, weight=$w, max_connections=200 }"
    i=$((i + 1))
done

tmp_servers="$(mktemp)"
printf '%b\n' "$servers_block" > "$tmp_servers"

sed -e "s|@@ADMIN_PASSWORD@@|$(esc "${SQL_CLUSTER_PROXY_ADMIN_PASSWORD:?SQL_CLUSTER_PROXY_ADMIN_PASSWORD is not set}")|g" \
    -e "s|@@STATS_PASSWORD@@|$(esc "${SQL_CLUSTER_PROXY_STATS_PASSWORD:?SQL_CLUSTER_PROXY_STATS_PASSWORD is not set}")|g" \
    -e "s|@@MONITOR_PASSWORD@@|$(esc "${SQL_CLUSTER_MONITOR_PASSWORD:?SQL_CLUSTER_MONITOR_PASSWORD is not set}")|g" \
    -e "s|@@APP_USER@@|$(esc "${SQL_CLUSTER_APP_USER:-apkaudio}")|g" \
    -e "s|@@APP_PASSWORD@@|$(esc "${SQL_CLUSTER_APP_PASSWORD:?SQL_CLUSTER_APP_PASSWORD is not set}")|g" \
    /opt/apk/proxysql.cnf.template | sed -e "/@@MYSQL_SERVERS@@/{r $tmp_servers" -e "d;}" > /etc/proxysql.cnf
rm -f "$tmp_servers"
chmod 600 /etc/proxysql.cnf

exec proxysql -f --idle-threads --initial -c /etc/proxysql.cnf -D /var/lib/proxysql

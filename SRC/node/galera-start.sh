#!/bin/bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
#
# galera-start.sh — the ENTRYPOINT of every SQL-Node. Decides how this node
# enters the cluster, then hands over to the image's own docker-entrypoint.sh.
#
# WHO FOUNDS THE CLUSTER. Exactly one node may pass --wsrep-new-cluster, and
# only when no peer already holds a PRIMARY component. Anything looser founds a
# second cluster beside the first — measured in the proof: a seed node whose
# volume was lost did exactly that.
#
#   empty datadir       -> found only if this is the seed node AND no peer is Primary
#   safe_to_bootstrap:1 -> this was the LAST node to stop cleanly; found if no peer is Primary
#   FORCE_BOOTSTRAP     -> an operator named this node; found if no peer is Primary
#   anything else       -> join. After a crash, pc.recovery reforms the group.
#
# THREE FAILURES THIS FILE EXISTS FOR, each reproduced before it was fixed
# (APK:Documentation/🔍Audits/Cosmos DB.md §6.3):
#   · a crashed node (seqno -1) that does not recover its own position asks for
#     a FULL SST — a copy of the whole database — where an IST of the writes it
#     missed would do. So the position is recovered first.
#   · the image's own healthcheck credential lives in the datadir, and an SST
#     replaces the datadir. So the probe's credential is written OUTSIDE it.
#   · the SST password on the command line is readable in `ps` by every process
#     in the container. So it goes in a mode-600 option file.
set -uo pipefail

self="${SQL_CLUSTER_NODE:?SQL_CLUSTER_NODE is not set}"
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
seed="${SQL_CLUSTER_SEED:-sql-node-1}"
force="${SQL_CLUSTER_FORCE_BOOTSTRAP:-}"
# THE DATADIR IS /nodes/<node>, NOT /var/lib/mysql, AND THE BACKUP IS WHY.
# mariadb-backup ignores its own --datadir when the server reports a different
# one ("cd to /var/lib/mysql/" — measured), so SQL-Backup can only read a node's
# files if they sit at the SAME path in both containers. SQL-Backup mounts all
# three volumes read-only at /nodes/<node>; each node mounts its own there too.
datadir="/nodes/$self"
state="$datadir/grastate.dat"

log_dir="${APKAUDIO_LOG_DIR:-}"
say() {
    local line
    line="$(date -u '+%Y-%m-%dT%H:%M:%SZ') galera-start[$self]: $*"
    echo "$line"
    # The decision is the one thing worth keeping after the container is gone.
    if [ -n "$log_dir" ] && mkdir -p "$log_dir" 2>/dev/null; then
        echo "$line" >> "$log_dir/galera-start.log" 2>/dev/null || true
    fi
}

# ---- 1. the per-node config and the two credentials -------------------------
umask 077
cat > /etc/mysql/conf.d/70-node.cnf <<CNF
[mariadbd]
datadir                = ${datadir}
wsrep_cluster_address  = gcomm://${peers}
wsrep_node_name        = ${self}
wsrep_node_address     = ${self}
wsrep_provider_options = "pc.recovery=TRUE;gcache.size=${SQL_CLUSTER_GCACHE:-256M}"
innodb_buffer_pool_size = ${SQL_CLUSTER_BUFFER_POOL:-1G}
wsrep_sst_auth         = sst:${SQL_CLUSTER_SST_PASSWORD:?SQL_CLUSTER_SST_PASSWORD is not set}
CNF
chown mysql:mysql /etc/mysql/conf.d/70-node.cnf

# Read by healthcheck.sh (compose healthcheck), by peer_primary below, and by
# the backup service. `monitor` exists on every node because it came by SST.
cat > /etc/mysql/healthcheck.cnf <<CNF
[client]
user     = monitor
password = ${SQL_CLUSTER_MONITOR_PASSWORD:?SQL_CLUSTER_MONITOR_PASSWORD is not set}
protocol = tcp
host     = 127.0.0.1
CNF
umask 022

peer_primary() {
    local p s
    for p in ${peers//,/ }; do
        [ "$p" = "$self" ] && continue
        s="$(mariadb --defaults-extra-file=/etc/mysql/healthcheck.cnf --connect-timeout=2 \
                -h "$p" -N -B -e "SHOW STATUS LIKE 'wsrep_cluster_status'" 2>/dev/null \
             | awk '{print $2}')"
        if [ "$s" = "Primary" ]; then
            say "$p is Primary — joining it"
            return 0
        fi
    done
    return 1
}

extra=()

# ---- 2. after an unclean stop, recover our own position ---------------------
if [ -e "$state" ] && grep -q '^seqno: *-1' "$state"; then
    mariadbd --user=mysql --wsrep-recover --log-error=/tmp/wsrep-recover.log >/dev/null 2>&1 || true
    pos="$(grep -o 'Recovered position: [^ ]*' /tmp/wsrep-recover.log 2>/dev/null | tail -1 | awk '{print $3}')"
    if [ -n "$pos" ]; then
        say "recovered $pos after an unclean stop"
        extra+=("--wsrep_start_position=$pos")
    else
        say "unclean stop and no recoverable position — will take whatever state transfer the donor offers"
    fi
fi

# ---- 3. found, or join ------------------------------------------------------
found=0
if [ "${peers//,/ }" = "$self" ]; then
    # In single-node mode ('PROXY 1 server'), there are no peers; this node always founds.
    [ -e "$state" ] && sed -i 's/^safe_to_bootstrap: *0/safe_to_bootstrap: 1/' "$state"
    found=1
elif [ ! -e "$state" ]; then
    [ "$self" = "$seed" ] && found=1
elif grep -q '^safe_to_bootstrap: *1' "$state"; then
    found=1
elif [ -n "$force" ] && [ "$force" = "$self" ]; then
    say "SQL_CLUSTER_FORCE_BOOTSTRAP names this node"
    sed -i 's/^safe_to_bootstrap: *0/safe_to_bootstrap: 1/' "$state"
    found=1
fi

if [ "$found" = 1 ]; then
    # Peers may still be starting. Look for a Primary for 20 s before founding (if other peers exist).
    if [ "${peers//,/ }" != "$self" ]; then
        for _ in $(seq 1 10); do
            if peer_primary; then found=0; break; fi
            sleep 2
        done
    fi
fi

if [ "$found" = 1 ]; then
    say "no Primary peer — this node FOUNDS the cluster"
    extra+=("--wsrep-new-cluster")
else
    say "joining gcomm://$peers"
fi

exec docker-entrypoint.sh "$@" "${extra[@]}"

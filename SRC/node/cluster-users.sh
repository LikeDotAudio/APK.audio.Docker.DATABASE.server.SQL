#!/bin/bash
# Part of the APK.audio project — http://APK.audio — made by Anthony Kuzub
# MIT Licence. Free, for everyone, for ever. Full text in LICENSE at the root.
#
# /docker-entrypoint-initdb.d/10-cluster-users.sh — the cluster's service users.
#
# RUNS ON AN EMPTY DATADIR ONLY, with wsrep OFF (the image's temporary server).
# On the founding node that is the cluster's one and only copy of these users;
# a joiner runs it too and then has its datadir replaced by SST, so every node
# ends up with the founder's users. They are created in exactly one place.
#
# The application user (`apkaudio`, ALL on `apkaudio`) is the image's own
# MARIADB_USER. root is created by the image as root@localhost ONLY
# (MARIADB_ROOT_HOST=localhost) — there is no root login over the network.
set -euo pipefail

mariadb -uroot -p"${MARIADB_ROOT_PASSWORD}" <<SQL
-- State transfer donor/joiner. Local only: mariabackup runs inside the node.
CREATE USER IF NOT EXISTS 'sst'@'localhost' IDENTIFIED BY '${SQL_CLUSTER_SST_PASSWORD}';
GRANT RELOAD, PROCESS, LOCK TABLES, BINLOG MONITOR ON *.* TO 'sst'@'localhost';

-- ProxySQL's Galera monitor, every healthcheck, and galera-start's peer probe.
-- Reads status and nothing else.
CREATE USER IF NOT EXISTS 'monitor'@'%' IDENTIFIED BY '${SQL_CLUSTER_MONITOR_PASSWORD}';
GRANT USAGE, REPLICA MONITOR ON *.* TO 'monitor'@'%';

-- The nightly hot backup (SQL-Backup), which connects to a node over the
-- network and reads that node's datadir through a read-only mount.
CREATE USER IF NOT EXISTS 'backup'@'%' IDENTIFIED BY '${SQL_CLUSTER_BACKUP_PASSWORD}';
GRANT RELOAD, PROCESS, LOCK TABLES, BINLOG MONITOR, REPLICA MONITOR ON *.* TO 'backup'@'%';
SQL

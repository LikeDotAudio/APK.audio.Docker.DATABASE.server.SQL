# 🗄️ DATABASE:server:SQL — Consolidated SQL Database Server & Storage Web Tier

The consolidated MariaDB SQL database server and storage web tier for the APK.audio ecosystem.
ProxySQL is **always the front door (`sql-proxy:3306` on the Docker network, and `127.0.0.1:3306` on the host)**,
supporting two flexible operation modes:

1. **`PROXY 1 server` (Default)**: ProxySQL in front of a single MariaDB node (`SQL-Node-1`). Lightweight, fast startup for local development.
2. **`PROXY 3 cluster`**: ProxySQL in front of 3 MariaDB Galera nodes (`SQL-Node-1`, `SQL-Node-2`, `SQL-Node-3`). High-availability replication and automated failover.

It also hosts the storage web shell (`Storage-Portal` on port 8080) and FastCGI tier (`Storage-PHP`),
which connect directly through the local ProxySQL.

```
 Broker-SqlCapture ─┐                      ┌─► SQL-Node-1  (Writer / Primary)
 Storage-PHP ───────┼─► SQL-Proxy :3306 ───┼─► SQL-Node-2  ─┐  (Cluster mode:
 Host / mysql-cli ──┘   (ProxySQL)         └─► SQL-Node-3  ─┘   Galera replication)
                                                   ▲ read-only datadir mounts
                        SQL-Backup ───────────────┘ ─► /srv/apk-audio/sql-backups (HOST dir)
                        SQL-Schema-Init (one-shot, every `up`)
```

| Container | What it does |
|---|---|
| `SQL-Node-1` | Primary MariaDB server. Serves all traffic in 1-server mode; founds the Galera cluster in 3-node cluster mode. |
| `SQL-Node-2/3` | Galera cluster replicas (enabled with `--profile cluster` or `SQL_CLUSTER_MODE=cluster`). |
| `SQL-Proxy` | ProxySQL. **The one address** (`sql-proxy:3306`, host port `3306`). Directs traffic to the active writer. Healthy means "has a writer". |
| `SQL-Schema-Init` | Applies `delta-capture` and `scanalyzer` schemas through the proxy on every `up`. Idempotent; exits 0. |
| `SQL-Backup` | Daily `mariadb-backup` from an active node to a **host** directory, keeping 7 files. Shell for maintenance tools. |
| `Storage-PHP` | FastCGI backend for Scanalyzer / APK:API endpoints, querying `sql-proxy:3306`. |
| `Storage-Portal` | Nginx web portal on port 8080. |

## Run

### Mode 1: PROXY 1 server (Default)
```bash
docker compose -f 'APK:PODS/POD:database/DATABASE:server:SQL/Docker/docker-compose.yml' up -d --build
docker exec SQL-Backup cluster-status.sh
```

### Mode 2: PROXY 3 cluster (High Availability)
```bash
docker compose -f 'APK:PODS/POD:database/DATABASE:server:SQL/Docker/docker-compose.yml' --profile cluster up -d --build
docker exec SQL-Backup cluster-status.sh
```
Or set `COMPOSE_PROFILES=cluster` (and `SQL_CLUSTER_MODE=cluster`) in your environment / `.env`.

From the host, connect directly to **`mysql://apkaudio:…@127.0.0.1:3306/apkaudio`** (standard MySQL port).

## Tools (inside `SQL-Backup`)

| Command | What it does |
|---|---|
| `cluster-status.sh` | Each node's wsrep state, cluster size, seqno and ProxySQL role. Exit 0 when healthy. |
| `backup.sh now` | Take a backup immediately. |
| `restore-verify.sh [file]` | Unpack, prepare and start a **private** server on a backup to verify row counts. |
| `migrate-from-storage.sh` | One-time copy tool from legacy standalone tables. |

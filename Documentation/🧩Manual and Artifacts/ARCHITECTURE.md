# Architecture — DATABASE.server.SQL

Two things in one compose file: the **SQL cluster** (MariaDB 11.4 + Galera behind ProxySQL 2.7.3) and the **storage
web tier** (`Storage-PHP`, `Storage-Portal`). A third thing lives in `SRC/API/` but is not run here: **APK:API**, the
PHP tier deployed by FTPS to `https://apk.audio/APK:API/` — its manual is [APK-API.md](APK-API.md).

## Use

```bash
# from the APK.audio root (builds use it as context)
docker compose -f 'PODS/POD.database/DATABASE.server.SQL/Docker/docker-compose.yml' up -d --build
SQL_CLUSTER_MODE=cluster docker compose -f '…/docker-compose.yml' --profile cluster up -d --build   # 3 nodes
docker exec SQL-Backup cluster-status.sh
mariadb -h 127.0.0.1 -u apkaudio -p apkaudio                   # through SQL-Proxy
xdg-open http://127.0.0.1:8080/                              # Storage-Portal
```

`Docker/docker-compose.macvlan.yml` adds a LAN NIC per service and keeps `Storage-Portal` on loopback with
`ports: !override`.

## Containers (project `apk-audio`)

| Container | Image (Dockerfile) | Role |
|---|---|---|
| `SQL-Node-1` (`-2`, `-3` with `--profile cluster`) | `sql-cluster-node:local` (`Dockerfile.node`) | MariaDB; `galera-start.sh` bootstraps single or cluster; `cluster-users.sh` creates monitor/backup/app users on a fresh datadir |
| `SQL-Proxy` | `sql-cluster-proxy:local` (`Dockerfile.proxy`, context `SRC/proxy`) | ProxySQL; healthy means it has a writer |
| `SQL-Schema-Init` | node image | `apply-schemas.sh`: every `/opt/apk/schema/*.sql` through the proxy, then proves each object exists |
| `SQL-Backup` | node image | daily `mariadb-backup` to a host dir, retention, and the tools (`backup.sh`, `restore-verify.sh`, `cluster-status.sh`, `migrate-from-storage.sh`) |
| `Storage-PHP` | `storage-php:local` (`Dockerfile.php`) | PHP-FPM 8.3 on `:9000`, `SRC/db-browser/` (db/, lib/) at `/srv/apk-api` |
| `Storage-Portal` | `storage-portal:local` (`Dockerfile`) | nginx, `127.0.0.1:8080` |

## Data flow

```
Broker-SqlCapture ─┐                          ┌─▶ SQL-Node-1 ─┐
Storage-PHP ───────┼─▶ SQL-Proxy :3306 ───────┼─▶ SQL-Node-2  ├ Galera (cluster mode)
host 127.0.0.1 ────┘                          └─▶ SQL-Node-3 ─┘
                                                  ▲ ro datadirs
                                        SQL-Backup ┘──▶ ${SQL_CLUSTER_BACKUP_DIR:-/srv/apk-audio/sql-backups}

browser ─▶ Storage-Portal :8080 ─┬─ / → 302 /APK%3AOS/; status.html (own); Documentation/ (no LOGS/, STORAGE/, .py; source types 404); /manager* → 404 note
                                 ├─ /APK:OS/, /OS/, /APK:Softapps/, /Softapps/, /APK:FrontEnd/, /FrontEnd/, /engine/ ─▶ web-static:80
                                 ├─ /api/instrument(s), /api/device(s), /api/os/, /api/komands ─▶ os-api:8080
                                 ├─ /api/bim/* (GET only) ─▶ bim:8150 (DATABASE.server.BIM); /discovery/ ─▶ Discovery Engine relay
                                 ├─ /mqtt (WebSocket upgrade, pass-through) ─▶ Broker-Mosquitto:9001
                                 ├─ /(APK:)Softapps/TIME/TIME.gantt/*.json (GET only; writes 403) ─▶ os-api:8080 (os-gantt volume; GET 404 ─▶ web-static)
                                 ├─ /api/frames/* (GET only; writes 403) ─▶ unix:frames.sock ─▶ orchestrator
                                 ├─ /plugins/snmp/api/* (GET only; writes 403) ─▶ snmp:8140 (PLUGIN.SNMP)
                                 ├─ /api/(db_status|get_peaks|upload_peak).php ─▶ scan-api:9000 (FastCGI)
                                 ├─ /api/db/tables, /api/db/query ─▶ Storage-PHP (FastCGI)
                                 └─ any other .php ─▶ 404
```

## Files

| Path | What |
|---|---|
| `Docker/docker-compose.yml`, `docker-compose.macvlan.yml` | the stack; the LAN overlay |
| `Docker/Dockerfile.node`, `.proxy`, `.php`, `Dockerfile` | node + tools, ProxySQL, PHP-FPM, nginx portal |
| `SRC/node/` | `galera.cnf`, `galera-start.sh`, `cluster-users.sh` |
| `SRC/proxy/` | `proxysql-start.sh`, `proxysql.cnf.template` |
| `SRC/tools/` | `apply-schemas.sh`, `backup.sh`, `restore-verify.sh`, `cluster-status.sh`, `migrate-from-storage.sh` |
| `SRC/schema.ledger.mariadb.sql`, `SRC/migrations/` | `schema_migrations` and the numbered forward-only migrations apply-schemas.sh applies once each |
| `SRC/db-browser/` | `db/tables.php`, `db/query.php`, `lib/connect.php` → `/srv/apk-api`; `tests/` (gate suite) |
| `SRC/portal/status.html` | Storage-Portal's own status page |
| `SRC/portal/file-store/40-apk-file-store.sh` | start script for `/api/files/`: writes the in-network geo (`conf.d/00-apk-file-store-writers.conf`) and the gateway credential's htpasswd |
| `SRC/tests/` | `run-all.sh`, the portal route contract |
| `SRC/nginx.conf` | the portal site |
| `SRC/API/` | APK:API (cPanel host tier) and `tests/run.sh` |

## Schemas

| File | Author | Applied by |
|---|---|---|
| `delta-capture.mariadb.sql` | `PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/` | `SQL-Schema-Init` (as `10-…`), APK:API installer (staged copy) |
| `schema.scanalyzer.mariadb.sql` | SCANALYZER.Like.audio, `Docker/` | `SQL-Schema-Init` (as `20-…`); by hand: `docker exec -i SQL-Node-1 mariadb -uapkaudio -p apkaudio < PODS/POD.THIN/Softapps/SCANALYZER_SUITE/SCANALYZER.Like.audio/Docker/schema.scanalyzer.mariadb.sql` |

## The file store (`/api/files/`)

`SRC/nginx.conf` serves `GET`/`HEAD` and stores `PUT` bodies under `/api/files/{sample_conversion,voice_synth,singer,youtube_audio}/<path>` in the
volume `apk-audio_storage-files` (≤ 128 MiB, 409 on an existing name, safe segments, prefix allow-list). Two start
scripts in `/docker-entrypoint.d/` (from `SRC/portal/file-store/`) set it up before nginx:

- `40-apk-file-store.sh` writes `conf.d/00-apk-file-store-writers.conf`, a `geo $file_store_writer` that is 1 for
  this container's bridge subnets minus each bridge gateway and minus the macvlan NIC (`APK_LAN_PORTAL_IP`), and the
  htpasswd of the gateway's credential (`APK_GATEWAY_USER` / `APK_GATEWAY_PASSWORD_HASH`; unset = locked). The
  `$file_store_auth` map asks for that credential exactly when a PUT is not in-network.
- `50-apk-file-retention.sh` starts a background loop that deletes files under those four prefixes older than
  `APK_FILES_RETENTION_HOURS` (default 24, decimals allowed, `0` = keep forever) every `APK_FILES_SWEEP_SECONDS`
  (600), then the job folders left empty. Nothing else in the volume is touched.

**The model archive** (`/api/files/ifc/`, `/api/files/bcf/`) shares the volume, the door and the no-overwrite rule
but is a different kind of thing: an archive, not a hand-off. `ifc/<project>/<version>.ifc` and
`bcf/<project>/<version>.bcfzip` are immutable versions (409 on an existing name; served `immutable`), the
Content-Type of a PUT is checked per kind (`$model_type_refused`, 415), the folders list as autoindex JSON, and
the retention loop never looks at them (its `prefixes` are the hand-off ones only).

**Kept by design: in-network PUTs need no credential.** `apk-audio_default` is the stack's private bridge, the same
trust boundary the worker shares with the broker, os-api and the database; the published port and the LAN never
count as in-network. Tightening it later is a per-worker token — see PRINCIPLES.md, "Where the code bends a rule".

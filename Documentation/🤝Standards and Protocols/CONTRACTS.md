# Contracts: DATABASE.server.SQL

No container here is a bus client. The delta capture arrives from `Broker-SqlCapture`, a container of the broker stack. The portal only passes the browser WebSocket to the broker.

## Ports

| Port | Container | Bind | Kept at |
|---|---|---|---|
| 3306 (`SQL_CLUSTER_PORT`) | SQL-Proxy | `127.0.0.1` | `Docker/docker-compose.yml:133-134` |
| 8080 (`PORT`) | Storage-Portal | `STORAGE_PORTAL_BIND`, default `127.0.0.1` | `Docker/docker-compose.yml:258-259` |

## The contracts this stack keeps

| Contract | Defined in | Read / written by |
|---|---|---|
| **WebSocket `/mqtt`** on `127.0.0.1:8080` → `Broker-Mosquitto:9001` (subprotocol `mqtt`, pass-through) | `location = /mqtt` in `SRC/nginx.conf` | `FrontEnd/shared/apk-bus.js` (its same-origin `/mqtt` entry) — every softapp opened on the portal |
| **SQL on `sql-proxy:3306`** (host `127.0.0.1:3306`), database `apkaudio` | `Docker/docker-compose.yml` | `Broker-SqlCapture`, `Storage-PHP`, host clients |
| **The delta-capture schema** (`bus_identity`, deltas, sessions, the `bus_now` / `bus_coverage` views) | `PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/delta-capture.mariadb.sql` | applied by `SRC/tools/apply-schemas.sh` |
| **HTTP `GET`/`PUT /api/files/sample_conversion/<path>`** (the file store: 201 stored, 409 exists, 401 needs the credential, 404 not an allowed path, 413 over 128 MiB) | `SRC/nginx.conf`, `SRC/portal/file-store/40-apk-file-store.sh`, volume `apk-audio_storage-files` | SCANALYZER.Like.audio's convert page (PUT source, GET result), PROCESSOR.SampleConversion's worker (GET source, PUT result, in-network) |
| **HTTP `GET`/`PUT /api/files/ifc/<project>/<version>.ifc`, `/api/files/bcf/<project>/<version>.bcfzip`; `GET /api/files/{ifc,bcf}/[<project>/]`** (the model archive: immutable versions, 201 stored, 409 exists, 415 wrong Content-Type, 401 needs the credential, 404 not an allowed path, 413 over 256 MiB; listings are autoindex JSON; never swept) | `SRC/nginx.conf` (`$model_type_refused`, `$model_cache`), `SRC/portal/file-store/40-apk-file-store.sh` (makes `ifc/`, `bcf/`) | WEB.Frontend-Assets `apk-softapp.js` `APKSoftapp.storeModel` / `storedModels` (Save Model's archive copy); any IFC viewer reading a version by URL |
| **The migration ledger** | `SRC/schema.ledger.mariadb.sql` (`schema_migrations`), `SRC/migrations/NNNN-*.sql` | SQL-Schema-Init; anyone changing a table's shape |
| **The Scanalyzer schema** (applied here, authored there) | `SCANALYZER.Like.audio/Docker/schema.scanalyzer.mariadb.sql`, baked by `Docker/Dockerfile.node` | `SCANALYZER.Like.audio` PHP endpoints |
| **HTTP `GET /api/db/tables`, `POST /api/db/query`** (`{"sql","limit"}` → `{status, sql, columns, rows, rowCount, truncated, ms}`) | `SRC/db-browser/db/*.php` (`tables?kind=view` = the named views, the stable shape for readers; `kind=table`, or none for both) | `APK:OS/Data/mount-database-app` |
| **APK:API `/bus/{now,topics,deltas,sessions,types}`** on apk.audio, `X-Api-Key` | `SRC/API/` | the shell on the public site; the bridge posts deltas |

Every key in the delta capture is a UUIDv7 minted by the caller; neither PHP tier mints one
(`SRC/API/lib/guid.php` validates, does not mint).


## APK:API routes (`SRC/API/index.php`)

| Route | Key | Result |
|---|---|---|
| `GET /health` | none | tier status, no data |
| `POST /install` `{install_key}` | `X-Api-Key` and `install_key` | idempotent schema apply |
| `/bus/now`, `/bus/topics`, `/bus/deltas`, `/bus/sessions`, `/bus/types` | `X-Api-Key` | the delta capture |

The request and reply bodies are in [APK-API.md](../%F0%9F%A7%A9Manual%20and%20Artifacts/APK-API.md). Configuration is `SRC/API/config.php`, with the shape of `config.sample.php`: `db`, `api_key`, `install_key`, `cors_origins`.

## APK:API requests and replies

| Request | Parameters or body | Reply |
|---|---|---|
| `GET /health` (also `/`) | none | `{api, php, time, config, api_key, schema_file, database, server, schema, open_sessions}` (`SRC/API/routes/health.php:14-61`) |
| `POST /install` | `{install_key}` | `{statements, types}`; 403 on a wrong or unset key (`SRC/API/index.php:87-98`, `lib/installer.php:111`) |
| `GET /bus/now` | `under`, `limit` 1-5000 (500) | `{under, now[{topic,depth,value,number,observed,held_us,bus,retained}], count, limit}` (`routes/now.php`) |
| `GET /bus/topics` | `under`, `deep`, `limit` 1-5000 (500) | `{under, deep, topics[{guid,parent,segment,path,depth,is_leaf,first_seen,last_seen,deltas}], count, limit}` (`routes/topics.php:30-92`) |
| `POST /bus/topics` | `{topics:[{guid, path, parent_guid, is_leaf}]}` | `{declared, inserted}` (`lib/topics.php:28-77`) |
| `GET /bus/deltas` | `topic`, `session`, `since` (inclusive), `until` (exclusive), `limit` 1-5000 (500) | `{deltas[{guid,session,topic,observed,from,value,number,held_us,qos,retained,bus}], count, limit}`, newest first |
| `POST /bus/deltas` | `{session, topics[], deltas[{guid, topic\|topic_guid, value, from, observed, held_us, qos, retained, bus}]}`, at most 5000 | `{written, unchanged, sent}`; 409 unknown session or topic. An unchanged value only updates `last_seen_at` (`routes/deltas.php:79-203`) |
| `GET /bus/sessions` | `limit` 1-1000 (100) | rows with `state` `live`, `lost` (no heartbeat for over 120 s) or `closed` (`routes/sessions.php:35-64`) |
| `POST /bus/sessions` | `{guid, listener, broker_host, vendor, broker_port, bus}` | `{session, opened, already_open, started}` |
| `POST /bus/sessions/<guid>/heartbeat`, `/close` | close: `{reason}` | 409 if no open session (`:113-144`) |
| `GET /bus/types` | none | `{types[{guid,parent,slug,name,depth,path}], count}` |

- The key is the `X-Api-Key` header. The query parameter `?key=` is also accepted (`SRC/API/lib/http.php:37-45`). A placeholder or unset `api_key` gives 500, a wrong key 401.
- CORS echoes an `Origin` listed in `cors_origins`; methods `GET, POST, OPTIONS`; `OPTIONS` answers 204 (`lib/http.php:19-32`).
- Body cap 32 MiB (`lib/http.php:17`). The host PHP limits are in `SRC/API/.user.ini`: `post_max_size=32M`, `memory_limit=256M`, `max_execution_time=120`.
- Errors are JSON `{error, ...}`. `.htaccess` denies `config*.php`, `*.sql` and `*.cli.php`/`*.test.php`, and forwards `Authorization` (`SRC/API/.htaccess:9-45`).
- Seeded type ids are fixed UUIDs `0190a000-0000-7000-8000-0000000000NN` (`lib/identity.php:24-51`).

## Database query gate (`SRC/db-browser/db/query.php`)

- First word must be one of `SELECT SHOW DESCRIBE DESC EXPLAIN WITH` (`:72`).
- One statement only (`:66-69`).
- The statement runs in `START TRANSACTION READ ONLY` and is rolled back (`:91`).
- Locking reads (`FOR UPDATE`, `FOR SHARE`, `LOCK IN SHARE MODE`) are refused (`:77-79`).
- `limit` is 1-5000, default 200 (`:81-83`). Errors are `{status:"error", error}`; only `POST` is taken (`:51-58`).
- `GET /api/db/tables?kind=view|table` answers `{status:"online", database, kind, tables[{name, isView, rowEstimate, bytes, engine, comment, columns[{name, type, key, nullable}]}]}` (`db/tables.php:40-101`).

## Cluster contracts

- ProxySQL: MySQL port 3306, admin port 6032 (inside the network only). Hostgroups writer 10, backup writer 20, reader 30, offline 9999; one writer (`SRC/proxy/proxysql.cnf.template:19-64`). Server weights 1000, 100, 10 (`proxysql-start.sh:30`).
- Network aliases of `SQL-Proxy`: `sql-proxy`, `mariadb`, `mysql`, `sql`, `Storage-MariaDB` (`Docker/docker-compose.yml:135-142`).
- Database users: the application user, `monitor`, `backup`, `sst@localhost` (`SRC/node/cluster-users.sh:19-30`); proxy `admin` and `clusterstat`.
- Galera: cluster name `apk-sql`, SST method `mariabackup` (`SRC/node/galera.cnf:32-35`). Node data is `/nodes/<node>`; `grastate.dat` decides bootstrap (`SRC/node/galera-start.sh:48-147`). Profile `cluster` adds nodes 2 and 3.
- `cluster-status.sh` prints `node state cluster size seqno proxysql` and ends with `cluster: WHOLE` (exit 0) or `DEGRADED` (exit 1) (`SRC/tools/cluster-status.sh:47-65`).
- `apply-schemas.sh` applies `/opt/apk/schema/*.sql` in name order, then `NNNN-*.sql` migrations; the ledger `schema_migrations(version, name, sha256, applied_at)` refuses changed text (`SRC/tools/apply-schemas.sh:65-121`, `SRC/schema.ledger.mariadb.sql:17-23`).
- Backup retention also deletes `bus_delta` rows older than `SQL_CLUSTER_RETENTION_DAYS` (`SRC/tools/backup.sh:146-166`).
- Compose labels `audio.apk.purpose` and `audio.apk.endpoint.*` on `SQL-Proxy` and `Storage-Portal` (`Docker/docker-compose.yml:124-126`, `:254-257`).
- PHP tier: FastCGI port 9000, `post_max_size` and `upload_max_filesize` 64M (`Docker/Dockerfile.php:24-38`).

## Environment variables

| Name | Default | Use |
|---|---|---|
| `SQL_CLUSTER_MODE`, `SQL_CLUSTER_PEERS` | `single`, empty | cluster shape |
| `MARIADB_DATABASE`, `MARIADB_USER`, `MARIADB_PASSWORD` | `apkaudio`, `apkaudio`, a development value | application database |
| `SQL_CLUSTER_*_PASSWORD` | development values | root, monitor, backup, proxy stats, proxy admin, state transfer |
| `SQL_CLUSTER_BUFFER_POOL`, `SQL_CLUSTER_GCACHE`, `SQL_CLUSTER_FORCE_BOOTSTRAP` | `1G`, `256M`, empty | tuning and recovery |
| `SQL_CLUSTER_BACKUP_DIR`, `_BACKUP_KEEP`, `_BACKUP_AT_UTC`, `_RETENTION_DAYS` | `/srv/apk-audio/sql-backups`, 7, `07:30`, 7 | backups |
| `SCAN_DB_HOST`, `SCAN_DB_PORT`, `SCAN_DB_NAME`, `SCAN_DB_USER`, `SCAN_DB_PASS` | `sql-proxy`, 3306, from `MARIADB_*` | Storage-PHP |
| `APK_FILES_RETENTION_HOURS`, `APK_FILES_SWEEP_SECONDS` | 24, 600; 0 hours keeps all | `SRC/portal/file-store/50-apk-file-retention.sh` |

The variables are in `Docker/docker-compose.yml`.

## Volumes

`apk-audio_sql-node-{1,2,3}-data`, `apk-audio-logs`, `apk-audio_storage-files`, and a frames socket volume. Backups go to a host folder.

## Storage-Portal routes (`SRC/nginx.conf`)

| Route | Result |
|---|---|
| `GET /`, `/index.html` | 302 to `/APK%3AOS/index.html`, query kept (`:69-73`) |
| `/manager` | 404 with a note; DockTor is not served here (`:81`) |
| `/APK:FrontEnd/`, `/FrontEnd/`, `/engine/`, `/APK:OS/`, `/SPOG/`, `/APK:SPOG/`, `/spog/`, `/APK:Softapps/`, `/Softapps/` | proxy to `web-static:80` (`:158-288`); `/OS/` and `/Softapps/` carry `Deprecation` and `Sunset` headers |
| `/OS/` | rewritten to `/APK:OS/`, with `Deprecation` and `Sunset` (1 May 2027) headers (`:251`) |
| `GET /[APK:]Softapps/TIME/TIME.gantt/*.json` | `os-api:8080`; on 404 the shipped file from `web-static` (`:198-219`) |
| `/api/instrument*`, `/api/device*`, `/api/os/`, `/discovery/`, `/api/komands` | proxy to `os-api:8080` (`:434-508`) |
| `GET /plugins/snmp/api/` | proxy to `snmp:8140` (`:413`) |
| `GET /api/bim/` | proxy to `bim:8150` (`:518`) |
| `GET /api/frames/` | proxy to the Unix socket `/run/apk-frames/frames.sock` (`:547`) |
| `/api/{db_status,get_peaks,upload_peak}.php` | FastCGI to `scan-api:9000` (`:586`) |
| `/api/db/(tables\|query)` | FastCGI to `php:9000`, script `/srv/apk-api/db/<name>.php` (`:603-609`) |
| other `/api/files/*` | 404 (`:393-396`) |
| `GET /status.html`, `/status.json`, `/Documentation/`, `/README.md` | static files with autoindex (`:109-127`); `status.json` = `{builtAt, trees[]}` made at build (`Docker/Dockerfile:113-130`) |
| other `*.php`, and `*.{py,pyc,rs,toml,lock,ini,sh}` | 404 (`:616-624`) |

## File store methods

- Only `GET`, `HEAD` and `PUT` pass; other methods give 405. A `PUT` on an existing file gives 409 (`SRC/nginx.conf:331-336`, `:367-372`).
- The model archive accepts these `Content-Type` values, or none: `.ifc` `model/step`, `application/x-step`, `application/octet-stream`; `.bcfzip` `application/zip`, `application/x-bcf`, `application/vnd.buildingsmart.bcf+zip`, `application/octet-stream` (`:38-43`). A good model read is `public, max-age=31536000, immutable` (`:46-49`).
- Path segments match `[A-Za-z0-9_-][A-Za-z0-9._-]*`, so no dot files and no `..` (`:325`, `:361`).
- Inside-network writers are computed at start into `geo $file_store_writer`; the credential file is `/etc/nginx/apk/gateway.htpasswd` (`40-apk-file-store.sh:28-66`).

## File store details

- `PUT` and `GET` work under `/api/files/{sample_conversion,voice_synth,singer,youtube_audio}/<path>`, up to 128 MiB (`SRC/nginx.conf:325`).
- A `PUT` from outside the compose network needs HTTP Basic, realm `APK.audio bench`. The user is `APK_GATEWAY_USER` (default `apk`). The password is checked against the bcrypt `APK_GATEWAY_PASSWORD_HASH`. An unset hash locks outside writes (`SRC/portal/file-store/40-apk-file-store.sh:58-66`).
- `APK_LAN_PORTAL_IP` names the macvlan interface, which never counts as inside the network (`40-apk-file-store.sh:30`).

## Operator tools

| Command | Contract |
|---|---|
| `backup.sh loop\|now` | default `loop`; other words exit 2 (`SRC/tools/backup.sh:185`) |
| `<BACKUP_DIR>/apkaudio-*.mbstream.zst` | the backup files; `LATEST.json` = `{at, result, file, node}` (`backup.sh:128-132`) |
| `restore-verify.sh [file]` | default the newest backup (`SRC/tools/restore-verify.sh:19`) |
| `migrate-from-storage.sh` | one copy from the old `mariadb`; needs `SQL_MIGRATE_SOURCE_PASSWORD`; host and user from `SQL_MIGRATE_SOURCE_HOST`, `_USER`. It does not copy `APK.audio/Gui/Live/#` or `APK.audio/System/Protocols/komand/monitor/in` (`:62-64`) |

## Other environment variables

| Name | Use |
|---|---|
| `SQL_CLUSTER_NODE`, `SQL_CLUSTER_SEED`, `SQL_CLUSTER_DATABASE`, `SQL_CLUSTER_APP_USER`, `SQL_CLUSTER_APP_PASSWORD`, `SQL_CLUSTER_PROXY_HOST` | set inside the containers by the compose file; the scripts read them |
| `APKAUDIO_LOG_DIR` | log folder of each container |
| `APK_MIGRATION_DIR` | migration folder, default `/opt/apk/migrations` (`SRC/tools/apply-schemas.sh:39`) |
| `APKAUDIO_REPO` | checkout root, needed by `docker-compose.live.yml` |
| `APK_LAN_PARENT`, `_SUBNET`, `_GATEWAY`, `_RANGE`, `_SHIM_IP`, `_PORTAL_IP` | `docker-compose.macvlan.yml:68-98` |
| `APK_API_DSN`, `APK_API_USER`, `APK_API_PASS`, `APK_DELTA_SCHEMA` | `SRC/API/tests/` only |
| `APK_GATE_TEST_DB`, `APK_ROUTE_TEST_IMAGE`, `_PYTHON`, `_CADDY` | test suites only |

## External standards

ISO 10303-21 (`model/step` for IFC), BCF zip, UUIDv7 for capture keys, the MQTT WebSocket subprotocol `mqtt`.

## Audit coverage

Line-by-line audit, 2026-12-24.

Files read: `SRC/API/` (`index.php`, `config.sample.php`, `.htaccess`, `.user.ini`, `lib/*.php`, `routes/*.php`), `SRC/db-browser/db/*.php`, `SRC/db-browser/lib/connect.php`, `SRC/nginx.conf`, `SRC/node/*`, `SRC/portal/file-store/*.sh`, `SRC/proxy/*`, `SRC/tools/*.sh`, `SRC/migrations/0000-ledger-begins.sql`, `SRC/schema.ledger.mariadb.sql`, `Docker/*`. These were read with comment and blank lines filtered out, so comment text was not audited. `SRC/portal/status.html` was only searched for requests and links.

First-party files not read: `SRC/portal/status.html` (not read in full), `SRC/API/tests/` (`capture.test.php`, `http.test.sh`, `run.sh`), `SRC/db-browser/tests/` (`gate.test.php`, `run.sh`), `SRC/tests/` (`file_store_check.py`, `portal-routes.sh`, `portal_routes.tsv`, `portal_stub.py`, `run-all.sh`), `SRC/tools/tests/apply-schemas.test.sh`, `SRC/API/lib/.htaccess`, `SRC/API/routes/.htaccess`, `README.md`, `.gitignore`.

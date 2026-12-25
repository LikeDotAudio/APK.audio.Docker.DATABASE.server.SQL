# 🗄️ DATABASE.server.SQL — Consolidated SQL Database Server & Storage Web Tier

**Documentation:** [Manual](Documentation/%F0%9F%A7%A9Manual%20and%20Artifacts/MANUAL.md) · [Contracts](Documentation/%F0%9F%A4%9DStandards%20and%20Protocols/CONTRACTS.md) · [Character](Documentation/%F0%9F%8F%9BPhilosophy/CHARACTER.md) · [Ideas](Documentation/%F0%9F%92%A1Notes%20and%20Ideas/DEVELOPMENT-IDEAS.md)

The consolidated MariaDB SQL database server and storage web tier for the APK.audio ecosystem.
ProxySQL is **always the front door (`sql-proxy:3306` on the Docker network, and `127.0.0.1:3306` on the host)**,
supporting two operation modes:

1. **`PROXY 1 server` (Default)**: ProxySQL in front of a single MariaDB node (`SQL-Node-1`). Lightweight, fast startup for local development.
2. **`PROXY 3 cluster`**: ProxySQL in front of 3 MariaDB Galera nodes (`SQL-Node-1`, `SQL-Node-2`, `SQL-Node-3`). Synchronous replication and failover.

It also hosts the storage web shell (`Storage-Portal` on port 8080) and FastCGI tier (`Storage-PHP`),
which reaches the database through the same ProxySQL.
The wiki — principles, architecture, delivery, the APK:API manual — is in [Documentation/](Documentation/README.md).

| | |
|---|---|
| **Family** | DATABASE — what is stored |
| **Category** | Database server (MariaDB 11.4 + Galera, ProxySQL 2.7.3) and storage web tier (nginx + PHP-FPM 8.3) |
| **Pipeline Stage** | Storage — the sink of the DataBus capture (`Broker-SqlCapture` writes here) and the source for the shell's Database Browser and the Scanalyzer corpus |
| **Web Portal Entry** | `http://127.0.0.1:8080/` (`Storage-Portal`; loopback unless `STORAGE_PORTAL_BIND` widens it, `PORT` moves it) — the Database Browser is `APK:OS/Data/mount-database-app`, served from it |
| **Compose project** | `apk-audio` (shared with the core stacks) |
| **Pod** | `PODS/POD.database/` |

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
| `SQL-Node-2/3` | Galera cluster replicas (enabled with `--profile cluster`). |
| `SQL-Proxy` | ProxySQL. **The one address** (`sql-proxy:3306`, host `127.0.0.1:${SQL_CLUSTER_PORT:-3306}`). Healthy means "has a writer". |
| `SQL-Schema-Init` | Applies the `schema-ledger`, `delta-capture` and `scanalyzer` schemas through the proxy on every `up`, then every numbered migration in `SRC/migrations/` not yet in `schema_migrations` (`SRC/tools/apply-schemas.sh`). Idempotent; exits 0. |
| `SQL-Backup` | `mariadb-backup` once a day at `SQL_CLUSTER_BACKUP_AT_UTC` (default `07:30` UTC) to a **host** directory, keeping the newest `SQL_CLUSTER_BACKUP_KEEP` (7) files; then deletes data older than `SQL_CLUSTER_RETENTION_DAYS` (7, `0` = keep all). Shell for the maintenance tools. |
| `Storage-PHP` | PHP-FPM on `php:9000`: the Database Browser routes (`/srv/apk-api`, from `SRC/db-browser/`), and nothing from another repository. Scanalyzer's corpus endpoints are its own stack, `scan-api` (`SCANALYZER.Like.audio/Docker`, PLAN-3424.01). |
| `Storage-Portal` | nginx on `127.0.0.1:8080`: the static trees, plus the routes below. `/api/db/query` reads any table, which is why the bind is loopback. |

### What `Storage-Portal` serves (`SRC/nginx.conf`)

| Route | Goes to |
|---|---|
| `/`, `/index.html` | a 302 to `/APK%3AOS/index.html` — the landing redirect, written in `SRC/nginx.conf` rather than copied from WEB.Frontend-Assets |
| `/status.html`, `/status.json` | this image's own status page (`SRC/portal/status.html`) and the build stamp its Dockerfile writes |
| `/manager*` | `404` with a note: DockTor is `http://127.0.0.1:8765/` on the bench (this port has no door; the static copy it used to serve could not reach its own API) |
| everything else static | autoindexed: the root `README.md` and `Documentation/` (the wiki — kept here by design, see PRINCIPLES), the `APK:*` alias symlinks. `.py`/`.rs`/`.toml`/`.lock`/`.ini`/`.sh` answer 404 (source is not a page, PLAN-3422.01) |
| `/APK:OS/`, `/OS/`, `/APK:Softapps/`, `/Softapps/`, `/APK:FrontEnd/`, `/FrontEnd/`, `/engine/` | proxied to `web-static:80` (`Portal-WebStatic`, WEB.Frontend-Assets) — the bare OS/Softapps spellings rewritten onto `/APK:…` and **deprecated: `Sunset` 2027-05-01** (`Deprecation`, `Sunset`, `Link: rel=successor-version` on every answer; nginx's access log lists the callers). `/FrontEnd/` and `/engine/` are web-static's own spellings, passed through. Not in this image: `OS/`, `Softapps/` and `FrontEnd/` are empty placeholders so `status.json` and `apps.sh` still list them (PLAN-3421.01, LOOSE-storage-portal-copies). `BareMetal/` is gone: node source, no page |
| `/api/instrument(s)`, `/api/device(s)`, `/api/os/`, `/api/komands` | proxied to `os-api:8080` (`Portal-OsApi`, on the shared network) |
| `/(APK:)Softapps/TIME/TIME.gantt/<name>.json` | GET/HEAD to `os-api:8080` as `/APK:Softapps/…` — the GANTT's projects live in its `apkaudio_os-gantt` volume; a GET os-api answers 404 (never saved here) falls back to web-static's shipped copy, as the gateway does (LOOSE-time-gantt-file-save-cannot). PUT and every other write is 403: this port has no credential, so a save goes through the gateway, which asks for the bench credential (LOOSE-storage-portal-gantt-put) |
| `/api/frames/*` | GET/HEAD only, to the orchestrator through NODE.BareMetal's `frames.sock` (`apkaudio_frames-socket`, as the gateway dials it); every write 403 — save goes through the gateway, which holds the credential |
| `/plugins/snmp/api/*` | GET/HEAD only, to PLUGIN.SNMP's engine `snmp:8140`, prefix kept — the NETWORK.Switch softapp's MIB tab and Push Log MIB half (LOOSE-storage-portal-snmp-route); `POST api/set` 403 — switch writes go through the gateway. `/plugins/snmp/ui*` is a 404: PLUGIN.SNMP advertises the softapp itself as its `ui_path`. Resolved per request: 502 while the SNMP stack is down |
| `/api/(db_status\|get_peaks\|upload_peak).php` | Scanalyzer's `scan-api:9000` → `/srv/scan-api/` (its own stack; resolved per request, so 502 while it is down) |
| `/api/db/tables`, `/api/db/query` | `Storage-PHP` → `/srv/apk-api/db/`. `tables?kind=view` lists only the named views — the stable contract a reader like the Data View should use; `kind=table` the base tables; no `kind` both (read-only SQL: first word must be SELECT/SHOW/DESCRIBE/DESC/EXPLAIN/WITH, one statement, no locking reads, run inside `START TRANSACTION READ ONLY` and rolled back) |
| `/api/files/sample_conversion/<path>` | **the file store** (owner's decision 2026-10-30: SampleConversion's audio moves by URL): GET/HEAD open; PUT stores the body in the `apk-audio_storage-files` volume — 201, a 409 for a name that exists (never an overwrite), ≤ 128 MiB. Path segments `[A-Za-z0-9._-]`, never starting with a dot (no `..`, no hidden files); the prefix allow-list is the alternation in `SRC/nginx.conf`, anything else under `/api/files/` 404. **A PUT needs one of:** coming from an in-network container (the worker, `http://Storage-Portal/api/files/…`), or the gateway's write credential (basic auth, `APK_GATEWAY_USER` / `APK_GATEWAY_PASSWORD_HASH`, the same bcrypt hash WEB.Traffic-Router checks). From the host's `:8080` or the macvlan LAN without it: 401. Who counts as in-network is worked out at start by `SRC/portal/file-store/40-apk-file-store.sh` (any container on the stack's private bridge — kept by design, see PRINCIPLES). **Retention:** `sample_conversion/` files older than `APK_FILES_RETENTION_HOURS` (default 24; `0` = keep forever) are deleted by `50-apk-file-retention.sh` |
| `/api/files/ifc/<project>/<version>.ifc`, `/api/files/bcf/<project>/<version>.bcfzip` | **the model archive** (viewers-plumbing-6/7: IFC4X3 is the core data model, owner 2026-11-06): each file is **one immutable version** of a project's IFC model or its BCF issues, in the same volume and behind the same door as above (in-network, or the gateway credential; 401 otherwise). A PUT to a name that exists is 409, so a new version is a new name. Served as `model/step` / `application/zip` with `Cache-Control: public, max-age=31536000, immutable`; a PUT whose Content-Type is not the kind's (`.ifc`: `model/step`, alias `application/x-step`; `.bcfzip`: `application/zip`, `application/x-bcf`, `application/vnd.buildingsmart.bcf+zip`; `application/octet-stream` or none for either) is 415. ≤ 256 MiB. One project folder, one safe-segment version ending in its kind's extension; anything else 404. **Listed:** `GET /api/files/ifc/` (projects) and `GET /api/files/ifc/<project>/` (versions) are nginx autoindex JSON `[{name, type, mtime, size}]`, the same under `bcf/`; `ifc/` and `bcf/` are made at start by `40-apk-file-store.sh`. **Never swept** — `50-apk-file-retention.sh` retains only the hand-off prefixes. Tested by `SRC/tests/portal-routes.sh` (`APK_ROUTE_TEST_IMAGE=storage-portal:route-test` runs this checkout's nginx.conf and start scripts in an already-built image, no build) |
| any other `*.php` | `404` — never executed, never served as text |

`OS/` and `Softapps/` are web-static's: an edit there needs `up-stack.sh WEB.Frontend-Assets`, and this stack serves it
with no rebuild. With web-static down those two routes answer 502; the rest of the portal is unaffected.

`Documentation/` is this image's own copy, so a wiki edit is a rebuild of this stack — unless the portal runs with the
opt-in overlay `Docker/docker-compose.live.yml`, which binds `${APKAUDIO_REPO}/Documentation` read-only over the copy
(LOGS/ and STORAGE/ masked by empty tmpfs) so an edit is served on the next request. The default stays the COPY (Dockers law 8).

### `SRC/API/` — the apk.audio host tier (not run by this stack)

`SRC/API/` (upper case) is **APK:API**, the PHP front controller deployed by FTPS to `https://apk.audio/APK:API/`
by `.apk.scripts/deploy.py (root)`. Routes: `/health`, `/install`, `/bus/now`,
`/bus/topics`, `/bus/deltas`, `/bus/sessions`, `/bus/types`. No container here runs it; `SRC/db-browser/` is the
unrelated in-container tier above (renamed from `SRC/api/`, which collided with `API/` on a case-insensitive filesystem). See `Documentation/🧩Manual and Artifacts/APK-API.md`.

## Run

### Mode 1: PROXY 1 server (Default)
```bash
docker compose -f 'PODS/POD.database/DATABASE.server.SQL/Docker/docker-compose.yml' up -d --build
docker exec SQL-Backup cluster-status.sh
```

### Mode 2: PROXY 3 cluster
```bash
SQL_CLUSTER_MODE=cluster docker compose -f 'PODS/POD.database/DATABASE.server.SQL/Docker/docker-compose.yml' --profile cluster up -d --build
docker exec SQL-Backup cluster-status.sh
```
Or set `COMPOSE_PROFILES=cluster` and `SQL_CLUSTER_MODE=cluster` in your environment / `.env`.

### LAN overlay
`Docker/docker-compose.macvlan.yml` adds a macvlan NIC (static `44.44.44.x`) to each service while keeping its
bridge NIC; its header explains the shim and why the addresses must be reserved out of the DHCP pool.

From the host, connect to **`mysql://apkaudio:DEV.DB@127.0.0.1:3306/apkaudio`** (`MARIADB_USER`,
`MARIADB_PASSWORD`, `MARIADB_DATABASE` override). Builds use the repository root as context, so run from the
APK.audio checkout.

## Tools (inside `SQL-Backup`)

| Command | What it does |
|---|---|
| `cluster-status.sh` | Each node's wsrep state, cluster size, seqno and ProxySQL role. Exit 0 when healthy. |
| `backup.sh now` | Take a backup immediately. |
| `restore-verify.sh [file]` | Unpack, prepare and start a **private** server on a backup to verify row counts. |
| `migrate-from-storage.sh` | One-time copy tool from legacy standalone tables. |

## Files

| Path | What |
|---|---|
| `Docker/docker-compose.yml` | The stack (both modes); `Docker/docker-compose.macvlan.yml` the LAN overlay |
| `Docker/Dockerfile.node` · `Dockerfile.proxy` · `Dockerfile.php` · `Dockerfile` | MariaDB node + tools · ProxySQL · PHP-FPM · nginx portal |
| `SRC/node/` | `galera.cnf`, `galera-start.sh` (single vs cluster bootstrap), `cluster-users.sh` (monitor/backup/app users) |
| `SRC/proxy/` | `proxysql-start.sh` renders `proxysql.cnf.template` from `SQL_CLUSTER_PEERS` |
| `SRC/tools/` | `apply-schemas.sh`, `backup.sh`, `restore-verify.sh`, `cluster-status.sh`, `migrate-from-storage.sh`; `tests/apply-schemas.test.sh` |
| `SRC/schema.ledger.mariadb.sql` | `schema_migrations`, the ledger of applied migrations |
| `SRC/migrations/` | numbered, forward-only `NNNN-<what>.sql` files, applied once each (`0000-ledger-begins.sql` holds the rules) |
| `SRC/db-browser/` | `db/tables.php`, `db/query.php`, `lib/connect.php` → `/srv/apk-api`; `tests/` (the gate suite, not shipped) |
| `SRC/portal/status.html` | Storage-Portal's own status page |
| `SRC/tests/` | `run-all.sh` (every suite), `portal-routes.sh` + `portal_routes.tsv` + `portal_stub.py` (nginx route contract) |
| `SRC/API/` | APK:API for the cPanel host (see above), with `tests/` |
| `SRC/nginx.conf` | The portal site |

Two schemas are **not** authored here: `Dockerfile.node` copies the delta-capture one from
`PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/delta-capture.mariadb.sql` and the Scanalyzer corpus
one from `PODS/POD.THIN/Softapps/SCANALYZER_SUITE/SCANALYZER.Like.audio/Docker/schema.scanalyzer.mariadb.sql`.

## Testing

- Shell scripts: `bash -n` passes on every `SRC/**/*.sh` (2026-10-30); the Dockerfiles also `bash -n` /
  `php -l` what they copy, so a syntax error fails the build.
- `docker compose -f Docker/docker-compose.yml config -q` passes, with and without the macvlan overlay.
- **One command for every suite:** `PODS/POD.database/DATABASE.server.SQL/SRC/tests/run-all.sh`. Each suite builds
  the image it tests and uses throwaway containers only (no bench container is touched, no port published):
  - `SRC/tests/portal-routes.sh` — Storage-Portal's nginx: 28 routes (landing redirect, own status page,
    `/manager` 404, wiki, source/`.php` 404, proxies to web-static/os-api/snmp, GANTT overlay, write refusals,
    `Cache-Control` on every answer).
  - `SRC/tools/tests/apply-schemas.test.sh` — SQL-Schema-Init on MariaDB 11.4: schemas proven, migration applied
    once, idempotent second up, a new migration lands, an edited one is refused, a badly named one is refused (11).
  - `SRC/db-browser/tests/run.sh` — `/api/db/query`'s gate in the built storage-php image against MariaDB: every
    refusal its header promises (writes, SET/GRANT, a second statement, locking reads, a write hidden in a
    function, INTO OUTFILE), truncation, column metadata, and `tables?kind=` (28).
  - `SRC/API/tests/run.sh` — the APK:API suites against MariaDB 10.6 + php:7.4: 26 unit and 21 HTTP assertions.
  All passing on 2026-10-30. No CI: run by hand before a push, like the root's checks.

## Philosophy

What this stack actually does, and where:

- **One address for the database.** Every client — capture, PHP, host — goes through `sql-proxy:3306`; nodes
  are never addressed directly, so single and cluster mode look the same from outside —
  `Docker/docker-compose.yml` header, `SRC/proxy/proxysql-start.sh`.
- **Optional weight is a profile, not a second file** (Dockers law 5): nodes 2 and 3 are `profiles: ["cluster"]`.
- **One-shot tasks exit clean** (Dockers law 6): `SQL-Schema-Init` is `restart: "no"`, applies schemas through
  the proxy and proves each object exists — `SRC/tools/apply-schemas.sh`.
- **Schemas are idempotent and never drop; change is a numbered migration.** `CREATE … IF NOT EXISTS` / `CREATE OR
  REPLACE VIEW` only; expected objects are read out of the files, not typed. A column change is a forward-only
  `SRC/migrations/NNNN-*.sql`, applied once and checksummed in `schema_migrations` — `SRC/tools/apply-schemas.sh`.
- **One copy of each schema, baked from its author.** `Dockerfile.node` and `Dockerfile.php` copy the
  delta-capture schema straight from `NODE.BareMetal`, never into this folder; `SRC/API/schema.mariadb.sql` is
  staged by `tests/run.sh` and `deploy.py` and is gitignored.
- **One served copy of each tree.** The OS, the Softapps and FrontEnd are proxied from web-static rather than
  copied, so `:8080` and the gateway cannot serve two builds of one path — `SRC/nginx.conf` (PLAN-3421.01). No
  sibling repository's file is baked into Storage-Portal; the one baked tree is the monorepo's wiki.
- **Configuration is COPYed at build time** (Dockers law 8): every script, config and served tree this stack owns
  is in the image; the only bind mount is the backup directory on the host — `Docker/Dockerfile*`, `sql-backup` volumes.
- **State lives in volumes pinned by `name:`** (Dockers law 7): `apk-audio_sql-node-{1,2,3}-data`.
- **Backups land outside Docker.** `SQL-Backup` mounts the node datadirs read-only and writes to a host path,
  so a volume prune cannot take the backups with the data — compose `sql-backup`.
- **Another app's code is that app's stack.** The PHP image runs only this repository's `SRC/db-browser/`;
  Scanalyzer's endpoints are built and run from Scanalyzer's repository and reached by name (`scan-api`), so this
  stack builds without that checkout — `Docker/Dockerfile.php`, `SRC/nginx.conf` (PLAN-3424.01).
- **Whitelist, not blacklist.** `/api/db/query` accepts only read first-words and one statement, runs it in a read-only transaction the engine enforces, and caps rows
  in the reader; the portal executes only named PHP routes and 404s every other `.php` — `SRC/db-browser/db/query.php`,
  `SRC/nginx.conf`.
- **Say what the gate is.** Both PHP tiers state in their headers that they are not access control —
  `SRC/db-browser/db/query.php`, `SRC/API/index.php`.
- **Caches must ask first.** `Cache-Control: no-cache` on everything so a stale shell module is revalidated —
  `SRC/nginx.conf` header.

## Roadmap

No plans live here. Open work for this stack is on the ecosystem roadmap,
`Documentation/🛣Roadmap/roadmap.htm` in the APK.audio repository.

<!-- wiki:smoke -->
**Smoke test** — ✅ PASS 7/7 since 2026-10-30 12:51 EDT — [results](Documentation/%F0%9F%A7%A9Manual%20and%20Artifacts/SMOKE.md)
<!-- /wiki:smoke -->

# Principles — DATABASE.server.SQL

What this stack keeps, and where. The README's Philosophy section is the short list; this page points each rule at
its line. Ecosystem rules are cited from the root
[Dockers doctrine](../../../../../Documentation/🏛Philosophy/Dockers/readme.Dockers.md) by law number, not copied.

| Principle | Kept by |
|---|---|
| **One address for the database.** Capture, PHP and the host all go through `sql-proxy:3306`; single and cluster mode look the same from outside. | `SRC/proxy/proxysql-start.sh` (renders `proxysql.cnf.template` from `SQL_CLUSTER_PEERS`); `SQL-Proxy` is the only published DB port (`127.0.0.1:${SQL_CLUSTER_PORT:-3306}`) |
| **Optional weight is a profile** (law 5). | `profiles: ["cluster"]` on nodes 2 and 3, `Docker/docker-compose.yml:81`, `:97` |
| **One-shot tasks exit clean** (law 6). | `SQL-Schema-Init`, `restart: "no"` at `Docker/docker-compose.yml:150` |
| **Schemas are idempotent, never drop; expected objects are read from the files, not typed.** | `SRC/tools/apply-schemas.sh` header and its `sed`/`mapfile` loop |
| **A shape change is a numbered, forward-only migration**, applied once and checksummed; an edited applied migration stops schema-init. | `SRC/schema.ledger.mariadb.sql`, `SRC/migrations/0000-ledger-begins.sql`, the migrations loop in `SRC/tools/apply-schemas.sh`; `SRC/tools/tests/apply-schemas.test.sh` |
| **Views are the published shape; tables are internal.** A reader that must survive refactors lists `?kind=view`. | `SRC/db-browser/db/tables.php` header |
| **One copy of each schema, baked from its author.** delta-capture comes from NODE.BareMetal; scanalyzer from SCANALYZER.Like.audio; the APK:API's copy is staged, never tracked. | `Docker/Dockerfile.node:36-37`, `Docker/Dockerfile.php:51,60`; `.gitignore` (`SRC/API/schema.mariadb.sql`); `SRC/API/tests/run.sh` |
| **One served copy of each tree.** OS and Softapps are proxied from web-static, not baked here. | `location /APK:OS/` … `/Softapps/` at `SRC/nginx.conf:77-99` (PLAN-3421.01) |
| **Upstreams resolved per request**, so the portal starts without its neighbours. | `resolver 127.0.0.11` at `SRC/nginx.conf:69`, `set $scan_api` |
| **Configuration COPYed at build time** (law 8); the one bind mount is the host backup directory. | `Docker/Dockerfile*`; `SQL_CLUSTER_BACKUP_DIR` at `Docker/docker-compose.yml:191` |
| **State in volumes pinned by name** (law 7). | `apk-audio_sql-node-{1,2,3}-data`, `volumes:` block |
| **Backups land outside Docker**, from read-only datadir mounts. | `SQL-Backup`, `read_only: true` at `Docker/docker-compose.yml:181-189` |
| **Another app's code is that app's stack.** Scanalyzer's PHP runs in `scan-api`, reached by name. | `location ~ /api/(db_status\|get_peaks\|upload_peak)\.php$` in `SRC/nginx.conf`; `Docker/Dockerfile.php` (PLAN-3424.01) |
| **Whitelist, not blacklist.** Read-only first words, one statement, rows capped by the reader; only named `.php` routes execute. | `$allowed` at `SRC/db-browser/db/query.php:72`, semicolon refusal at `:66-69`, row cap in the fetch loop; `return 404` after the named PHP locations in `SRC/nginx.conf` |
| **Read-only is the engine's word, not the gate's.** `/api/db/query` runs inside `START TRANSACTION READ ONLY` and rolls back, and refuses locking reads; the app user has no FILE privilege, so `INTO OUTFILE` is refused too. | `SRC/db-browser/db/query.php:77-99` (LOOSE-database-server-sql-the-apidbquery-gate); every refusal tested by `SRC/db-browser/tests/run.sh` |
| **Loopback by default.** The portal that serves `/api/db/query` binds `127.0.0.1` unless widened on purpose. | `${STORAGE_PORTAL_BIND:-127.0.0.1}` in `Docker/docker-compose.yml` (LOOSE-database-server-sql-compose) |
| **No door, no writes.** Auth is the gateway's; this port has none, so the orchestrator's `/api/frames/*`, the switch engine's `/plugins/snmp/api/*` and the GANTT's project files are proxied for reads only and every write is refused. | `location /api/frames/`, `location /plugins/snmp/api/` and the `TIME.gantt/[^/]+\.json` location with `limit_except GET` in `SRC/nginx.conf` (LOOSE-database-server-sql-storageportal-8080-nginx, LOOSE-storage-portal-snmp-route, LOOSE-storage-portal-gantt-put) |
| **The file store's door is the gateway's rule.** Reads open; a PUT needs the gateway credential unless it comes from an in-network container; the published port and the macvlan LAN never count as in-network; never an overwrite. | `location ~ ^/api/files/` and the `$file_store_auth` map in `SRC/nginx.conf`; `SRC/portal/file-store/40-apk-file-store.sh`; tested by `SRC/tests/file_store_check.py` from three vantage points |
| **The bus rides the page's own origin.** A page on `:8080` reaches the broker at same-origin `/mqtt`, never a port guess, so one forwarded port carries both page and bus. | `location = /mqtt` in `SRC/nginx.conf`; row `GET /mqtt` in `SRC/tests/portal_routes.tsv` |
| **Caches must ask first.** | `add_header Cache-Control "no-cache" always` at `SRC/nginx.conf:28` |
| **Say what the gate is.** Both PHP tiers state they are not access control. | headers of `SRC/db-browser/db/query.php`, `SRC/API/index.php` |

## Where the code bends a rule

- **`/mqtt` is a door that writes.** "No door, no writes" holds for HTTP, but `/mqtt` passes a WebSocket to an
  anonymous broker, so whoever reaches this port may publish. Today that adds nothing: the port is loopback-only,
  exactly like `Broker-Mosquitto`'s own `127.0.0.1:9001`. It stops being harmless the day `STORAGE_PORTAL_BIND` is
  widened — widen it only together with broker auth, or drop the `/mqtt` location for that deployment.

- **Kept by design: an in-network PUT to `/api/files/` needs no credential.** `apk-audio_default` is the stack's
  private compose bridge: nothing reaches it from the LAN except through a published port (which arrives from the
  bridge gateway and is refused) or the macvlan NIC (excluded by name). Every container on it is one of the bench's
  own services — the same trust boundary the worker already lives in with the broker, os-api and the database, none
  of which ask each other for credentials either. So "in-network" means *any* container on that bridge, not only
  `Worker-SAMPLE_CONVERSION`. **To tighten it later:** give each writer its own token (an `X-APK-Worker-Token` header
  checked by a `map` beside `$file_store_auth` in `SRC/nginx.conf`, minted per worker into its compose env) and
  drop the in-network branch of the map; the gateway credential path stays as it is.
- **The query endpoint still connects as a user that can write.** The read-only transaction is what keeps it
  read-only, not a SELECT-only grant; a separate read-only user would need its own credential in compose. Reads are
  still unguarded — anyone who reaches the portal reads every table — so the loopback bind stays load-bearing.
- **DockTor's `endpoints.sh` still lists Storage-Portal as `http://{host}:8080`**; off the bench host that row no
  longer opens since the bind moved to loopback (DockTor's repo, not this one).
- **Kept by design: `Docker/Dockerfile` copies the APK.audio root's `README.md` and `Documentation/`** (the wiki).
  This image is the only server of the monorepo's docs, and the wiki is the monorepo's own content rather than a
  sibling module's product, so it is baked here (or bound live by `Docker/docker-compose.live.yml`). Every other
  baked sibling file is gone (audit 2026-10-30): the landing page is a redirect, the status page is this repo's own,
  and DockTor's web is not served. The portal image therefore still needs the monorepo checkout as build context.
- **Kept by design: two PHP tiers with their own helpers.** `SRC/db-browser/` runs in the Storage-PHP container
  (credentials from the environment, replies `{status, error}` that the shell's Database Browser reads), and
  `SRC/API/` is deployed alone to the cPanel host (credentials from `config.php`, replies `{error}` under an API key).
  They ship to different hosts with different config sources and reply contracts, so sharing one `lib/` would make
  each deploy carry the other's code; the case collision (`api/` vs `API/`) is fixed by the rename to `db-browser/`.
- **Two schemas are baked from their authors** (NODE.BareMetal's delta-capture, SCANALYZER.Like.audio's corpus), so
  the node image needs the monorepo checkout as build context; this repo authors only the ledger.

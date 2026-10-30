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
| **One copy of each schema, baked from its author.** delta-capture comes from NODE.BareMetal; scanalyzer is authored here; the APK:API's copy is staged, never tracked. | `Docker/Dockerfile.node:36-37`, `Docker/Dockerfile.php:51,60`; `.gitignore` (`SRC/API/schema.mariadb.sql`); `SRC/API/tests/run.sh` |
| **One served copy of each tree.** OS and Softapps are proxied from web-static, not baked here. | `location /APK:OS/` … `/Softapps/` at `SRC/nginx.conf:77-99` (PLAN-3421.01) |
| **Upstreams resolved per request**, so the portal starts without its neighbours. | `resolver 127.0.0.11` at `SRC/nginx.conf:69`, `set $scan_api` |
| **Configuration COPYed at build time** (law 8); the one bind mount is the host backup directory. | `Docker/Dockerfile*`; `SQL_CLUSTER_BACKUP_DIR` at `Docker/docker-compose.yml:191` |
| **State in volumes pinned by name** (law 7). | `apk-audio_sql-node-{1,2,3}-data`, `volumes:` block |
| **Backups land outside Docker**, from read-only datadir mounts. | `SQL-Backup`, `read_only: true` at `Docker/docker-compose.yml:181-189` |
| **Another app's code is that app's stack.** Scanalyzer's PHP runs in `scan-api`, reached by name. | `location ~ /api/(db_status\|get_peaks\|upload_peak)\.php$` in `SRC/nginx.conf`; `Docker/Dockerfile.php` (PLAN-3424.01) |
| **Whitelist, not blacklist.** Read-only first words, one statement, rows capped by the reader; only named `.php` routes execute. | `$allowed` at `SRC/api/db/query.php:72`, semicolon refusal at `:66-69`, row cap in the fetch loop; `return 404` after the named PHP locations in `SRC/nginx.conf` |
| **Read-only is the engine's word, not the gate's.** `/api/db/query` runs inside `START TRANSACTION READ ONLY` and rolls back, and refuses locking reads; the app user has no FILE privilege, so `INTO OUTFILE` is refused too. | `SRC/api/db/query.php:77-99` (LOOSE-database-server-sql-the-apidbquery-gate) |
| **Loopback by default.** The portal that serves `/api/db/query` binds `127.0.0.1` unless widened on purpose. | `${STORAGE_PORTAL_BIND:-127.0.0.1}` in `Docker/docker-compose.yml` (LOOSE-database-server-sql-compose) |
| **No door, no writes.** Auth is the gateway's; this port has none, so the orchestrator's `/api/frames/*` and the switch engine's `/plugins/snmp/api/*` are proxied for reads only and every write is refused. | `location /api/frames/` and `location /plugins/snmp/api/` with `limit_except GET` in `SRC/nginx.conf` (LOOSE-database-server-sql-storageportal-8080-nginx, LOOSE-storage-portal-snmp-route) |
| **Caches must ask first.** | `add_header Cache-Control "no-cache" always` at `SRC/nginx.conf:28` |
| **Say what the gate is.** Both PHP tiers state they are not access control. | headers of `SRC/api/db/query.php`, `SRC/API/index.php` |

## Where the code bends a rule

- **The query endpoint still connects as a user that can write.** The read-only transaction is what keeps it
  read-only, not a SELECT-only grant; a separate read-only user would need its own credential in compose. Reads are
  still unguarded — anyone who reaches the portal reads every table — so the loopback bind stays load-bearing.
- **DockTor's `endpoints.sh` still lists Storage-Portal as `http://{host}:8080`**; off the bench host that row no
  longer opens since the bind moved to loopback (DockTor's repo, not this one).
- **`Docker/Dockerfile` copies the APK.audio root's `README.md` and `Documentation/`**, so the portal image depends on
  the monorepo checkout as build context, not on this repository alone.

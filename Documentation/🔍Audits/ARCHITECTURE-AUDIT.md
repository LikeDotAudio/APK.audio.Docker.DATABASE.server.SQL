# 🔍 Architecture audit — DATABASE.server.SQL (2026-10-30)

Audited against the APK.audio multi-repo architecture standard: coupling, boundaries, duplication, contracts.
← [Audits](INDEX.md) · Improvements: [🛣Roadmap/IMPROVEMENTS.md](../%F0%9F%9B%A3Roadmap/IMPROVEMENTS.md)

## Bounded context
It owns the SQL storage tier: MariaDB 11.4 (one node, or a three-node Galera cluster) behind ProxySQL 2.7.3, schema init, backups and retention. It also owns the `Storage-Portal` nginx (:8080), the `Storage-PHP` Database Browser API (`SRC/api/`) and the public-host PHP tier APK:API (`SRC/API/`). The stack is shell, PHP, SQL and nginx, about 59 tracked files.
**What I sampled:** the 4 Dockerfiles, `Docker/docker-compose.yml`, `SRC/nginx.conf` (via the README route table), `SRC/api/db/query.php`, `SRC/api/lib/connect.php`, `SRC/API/index.php`, `SRC/API/lib/{db,http,topics}.php`, `SRC/tools/apply-schemas.sh`, `SRC/API/tests/run.sh` and `Documentation/CONTRACTS.md`.

## Context map
| Talks to | How (topic / endpoint / file / import) | Relationship |
|---|---|---|
| Broker-SqlCapture (DATABUS.Broker.MQTT) | SQL on `sql-proxy:3306`, delta-capture schema | Supplier (storage) |
| NODE.BareMetal `Core/DATABASE:schema:SQL` | `Dockerfile.node:36` COPYs `delta-capture.mariadb.sql`; `SRC/API/tests/run.sh` reads it by path | Conformist (schema owned there) |
| SCANALYZER.Like.audio (`scan-api`) | reads tables from `SRC/schema.scanalyzer.mariadb.sql`, which is owned **here** | Supplier, but holding the customer's model |
| WEB.Frontend-Assets | `Docker/Dockerfile:22,31` COPYs its `index.html` and `launcher/status.html`; nginx proxies `/APK:OS/` etc. to `web-static:80` | file coupling + reverse proxy |
| MANAGER.Docktor | `Docker/Dockerfile:54` COPYs `SRC/manager/web/` | file coupling |
| Monorepo root | `Docker/Dockerfile:33,41` COPYs `README.md` and `Documentation/` | file coupling |
| WEB.OsApi (`os-api:8080`), NODE.BareMetal `frames.sock` | nginx proxy routes | Customer |
| `APK:OS/Data/mount-database-app` | `GET /api/db/tables`, `POST /api/db/query` | Open Host |
| Public shell on apk.audio | APK:API `/bus/{now,topics,deltas,sessions,types}` with `X-Api-Key` | Open Host |

## Scorecard
| Category | Score (0–3) | Finding |
|---|---|---|
| Coupling & Cohesion | 1 | Three images are built by COPYing other repos' files: Frontend-Assets pages, DockTor's web, the BareMetal schema, the root docs. It also owns Scanalyzer's schema for it. |
| Boundary Integrity | 1 | `/api/db/query` returns raw rows of any table over HTTP (read-only, but an unguarded window onto the DB schema). APK:API, by contrast, has real route handlers. |
| Duplication Control | 1 | Two PHP tiers, each with its own PDO connect, JSON reply and error helpers (`SRC/api/lib/connect.php` vs `SRC/API/lib/db.php` + `http.php`). |
| Testing & Contracts | 1 | APK:API has a real-MariaDB suite (`SRC/API/tests/`). The Database Browser API, nginx routes and schema-apply have no tests, and there is no CI. |
| Change management | 1 | Schemas are `CREATE … IF NOT EXISTS` and "must never gain a DROP". There is no migration version or ledger, so a column change has no path, and the endpoints carry no version. |
Score key: 3 meets the standard · 2 minor gaps · 1 significant gaps · 0 absent / violated.

## Findings
1. **Good: one front door and honest security notes.** ProxySQL is the only address (`Docker/docker-compose.yml:125-126`, loopback). `SRC/api/db/query.php` enforces read-only through `START TRANSACTION READ ONLY` plus a first-word whitelist, a single statement and no locking reads, and its header says plainly "THIS IS NOT ACCESS CONTROL". `SRC/API/index.php` states that its `X-Api-Key` is a deterrent.
2. **Good: no second GUID minter.** `SRC/API/lib/topics.php` and `guid.php` validate the caller's UUIDv7s and never mint one, which keeps the three SQL mirrors as mirrors.
3. **Good: schema init proves what it applied.** `SRC/tools/apply-schemas.sh` reads the expected objects out of the `.sql` files, not from a typed list, and runs through the proxy. NODE.BareMetal's `check-schema-union.py` reads its `SCHEMA_DIR`.
4. **Coupling: Storage-Portal is a photograph of other repos.** `Docker/Dockerfile:22` (`WEB.Frontend-Assets/SRC/index.html`), `:31` (`launcher/status.html`), `:33` and `:41` (root `README.md`, `Documentation/`) and `:54` (`MANAGER.Docktor/SRC/manager/web/`) bake sibling content into this image. An edit there needs a rebuild here. PLAN-3421.01 already moved OS/Softapps to a proxy, and these remaining COPYs should follow it.
5. **Coupling: a schema owned for its consumer.** `SRC/schema.scanalyzer.mariadb.sql` (tables `paths`, `audio_files`, `metadata`, `classification`, `spectral_features`, `musicality`, `envelope`) is Scanalyzer's domain model, yet it lives in the storage tier. Since PLAN-3424.01 `scan-api` is its own stack in SCANALYZER.Like.audio, so the schema should move there and be COPYed in exactly as the delta-capture one is (`Dockerfile.node:36-37`).
6. **Boundary: raw DB over HTTP.** `POST /api/db/query` returns `{columns, rows}` from any table, which makes every internal table a public contract of the shell's Database Browser. The loopback bind (`docker-compose.yml:241-242`) is the only guard. This is acceptable for a console, but the Data View should read named views, not tables.
7. **Duplication: two PHP tiers.** `SRC/api/` (Storage-PHP) and `SRC/API/` (the public host tier) each define connect (`api/lib/connect.php:43` `apk_db()` vs `API/lib/db.php:11` `apk_connect()`) and JSON reply/error helpers (`apk_json`/`apk_error` vs `apk_send`/`apk_fail`). The two folders also differ only in case, which breaks on case-insensitive filesystems.
8. **Testing: no CI, and gaps.** `SRC/API/tests/run.sh` runs `capture.test.php` and `http.test.sh` against a real MariaDB in Docker, but it *skips* when Docker is absent and nothing runs it on push. It also reaches the schema through `REPO_ROOT/PODS/POD.THICK/NODE.BareMetal/...` (`run.sh:21-23`). `SRC/api/db/*.php` (the read-only gate is the riskiest code here) has no test.

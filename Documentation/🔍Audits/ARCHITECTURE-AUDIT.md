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
| WEB.Frontend-Assets | nginx proxies `/APK:OS/`, `/Softapps/`, `/FrontEnd/` etc. to `web-static:80` (no file COPYed since 2026-10-30) | reverse proxy |
| Monorepo root | `Docker/Dockerfile` COPYs `README.md` and `Documentation/` (the wiki; kept by design) | file coupling, deliberate |
| WEB.OsApi (`os-api:8080`), NODE.BareMetal `frames.sock` | nginx proxy routes | Customer |
| `APK:OS/Data/mount-database-app` | `GET /api/db/tables`, `POST /api/db/query` | Open Host |
| Public shell on apk.audio | APK:API `/bus/{now,topics,deltas,sessions,types}` with `X-Api-Key` | Open Host |

## Scorecard
| Category | Score (0–3) | Finding |
|---|---|---|
| Coupling & Cohesion | 2 | Delivered 2026-10-30: Storage-Portal bakes no sibling's files (redirect, own status page, no DockTor copy). Left: the Scanalyzer schema is still held here until SCANALYZER.Like.audio takes it (handoff filed); the wiki COPY is kept by design. |
| Boundary Integrity | 2 | `/api/db/query` still reads any table (a console, behind the loopback bind), but the named views are now listable as the stable contract (`tables?kind=view`); the Data View's switch to it is the OS shell's (handoff). |
| Duplication Control | 2 | Two PHP tiers keep their own helpers by design (different hosts, config and reply contracts); the case collision is gone (`SRC/db-browser/`). |
| Testing & Contracts | 3 | `SRC/tests/run-all.sh`: portal route contract, schema applier + ledger, the read-only gate, APK:API — all against real images and engines. No CI by design (run before push). |
| Change management | 2 | Forward-only numbered migrations with a checksummed ledger; endpoints still carry no version. |
Score key: 3 meets the standard · 2 minor gaps · 1 significant gaps · 0 absent / violated.

## Findings
1. **Good: one front door and honest security notes.** ProxySQL is the only address (`Docker/docker-compose.yml:125-126`, loopback). `SRC/db-browser/db/query.php` enforces read-only through `START TRANSACTION READ ONLY` plus a first-word whitelist, a single statement and no locking reads, and its header says plainly "THIS IS NOT ACCESS CONTROL". `SRC/API/index.php` states that its `X-Api-Key` is a deterrent.
2. **Good: no second GUID minter.** `SRC/API/lib/topics.php` and `guid.php` validate the caller's UUIDv7s and never mint one, which keeps the three SQL mirrors as mirrors.
3. **Good: schema init proves what it applied.** `SRC/tools/apply-schemas.sh` reads the expected objects out of the `.sql` files, not from a typed list, and runs through the proxy. NODE.BareMetal's `check-schema-union.py` reads its `SCHEMA_DIR`.
4. **Waiting on SCANALYZER.Like.audio (handoff filed): a schema owned for its consumer.** `SRC/schema.scanalyzer.mariadb.sql` (tables `paths`, `audio_files`, `metadata`, `classification`, `spectral_features`, `musicality`, `envelope`) is Scanalyzer's domain model. The handoff asks SCANALYZER.Like.audio to hold it at `Docker/schema.scanalyzer.mariadb.sql`; then `Dockerfile.node` COPYs it from there (as it does the delta-capture one) and this copy is deleted, and DATABASE.Schema's `check.py` follows.
5. **Kept by design: the wiki is baked into Storage-Portal**, and **the two PHP tiers keep their own helpers** — reasons in [PRINCIPLES.md](../%F0%9F%8F%9BPhilosophy/PRINCIPLES.md#where-the-code-bends-a-rule).

Delivered findings (Storage-Portal's sibling COPYs, raw tables as the Data View's only shape, the `api/`/`API/` collision, untested gate and routes, no migration path) are recorded in [🌍Publishing/DELIVERY.md](../%F0%9F%8C%8DPublishing/DELIVERY.md#delivered-from-the-2026-10-30-audit).

# Delivery — DATABASE.server.SQL

Two deliveries: the **containers** on the bench, and **APK:API** on the public host.

## The stack (bench)

| | |
|---|---|
| **Built by** | `docker compose … up -d --build` from the APK.audio root (build context `../../../..`), or DockTor's `up-stack.sh DATABASE.server.SQL`. Images: `sql-cluster-node:local`, `sql-cluster-proxy:local`, `storage-php:local`, `storage-portal:local`. |
| **Bakes from other repos** | `Storage-Portal`: only the root `README.md` and `Documentation/` (the wiki, kept by design); the landing page is an nginx redirect and the status page is `SRC/portal/status.html`. Node image: NODE.BareMetal's delta-capture schema. OS, Softapps and FrontEnd are **no longer** baked here (proxied to web-static, PLAN-3421.01 and LOOSE-storage-portal-copies), so an OS/softapp/FrontEnd edit needs `up-stack.sh WEB.Frontend-Assets` only; NODE.BareMetal's `SRC/` is not copied at all. A `Documentation/` edit is a rebuild of this stack, or none with the opt-in `Docker/docker-compose.live.yml` overlay (read-only bind of the wiki over the copy). |
| **Tested by** | `SRC/tests/run-all.sh` — portal routes, schema applier + migration ledger, the Database Browser's gate, and APK:API (below), each on throwaway containers; each Dockerfile runs `bash -n` / `php -l` on what it copies; `docker compose config -q` (with and without the macvlan overlay); `SQL-Schema-Init` proves every schema object exists on each `up`. Smoke: [SMOKE.md](../🧩Manual%20and%20Artifacts/SMOKE.md). |
| **Lands at** | `127.0.0.1:3306` (SQL-Proxy), `127.0.0.1:8080` (Storage-Portal); volumes `apk-audio_sql-node-{1,2,3}-data`; backups in `/srv/apk-audio/sql-backups` on the host. |

## APK:API (public host)

| | |
|---|---|
| **Built by** | nothing — PHP 7.4 source in `SRC/API/`. |
| **Tested by** | `./PODS/POD.database/DATABASE.server.SQL/SRC/API/tests/run.sh`: MariaDB 10.6 + php:7.4-cli in Docker, 26 unit + 21 HTTP assertions (all passing 2026-10-30). Skips without Docker; fails if the schema source is missing. |
| **Shipped by** | `.apk.scripts/deploy.py (root)` over FTPS: stages `schema.mariadb.sql` from NODE.BareMetal (hard-fails if missing), uploads `SRC/API` → `APK:API/`, skips `config.php` and `tests/`. |
| **Lands at** | `https://apk.audio/APK:API/` — check with `curl https://apk.audio/APK:API/health`. |

**Source**: https://github.com/LikeDotAudio/APK.audio.Docker.DATABASE.server.SQL.git (a submodule of APK.audio at `PODS/POD.database/`), pushed by
the root's `.apk.scripts/deploy_all.py`.

## Not automated

- No CI workflow; `SRC/tests/run-all.sh` is run by hand before a push (the root verifies nothing on purpose).
- `config.php` on the cPanel host (DB password, both keys) is written by hand; the first `/install` is a manual POST
  with the install key.
- Cluster mode is opt-in by environment; nothing switches it.
- Restoring a backup (`restore-verify.sh` only verifies) and widening `STORAGE_PORTAL_BIND` are manual decisions.

## Delivered 2026-11-05 – 2026-11-09

From this repository's own commits (the commit message is the record):

- portal: voice_synth file-store prefix — Worker-VOICE_SYNTH hands each spoken WAV over by URL, swept like sample_conversion (`50c4526`)
- portal: /api/bim/* reads go to DATABASE.server.BIM (GET/HEAD only) — the Simulation's bench, the BIM window and the touch panels on :8080 (ROAD-3529) (`ab0fd99`)
- portal: the model archive — /api/files/ifc/<project>/<version>.ifc (model/step, alias application/x-step) and bcf/<project>/<version>.bcfzip as immutable listed versions, never swept (viewers-plumbing-6/7) (`2ffa81d`)
- portal /mqtt: strip Cookie — the broker drops a websocket upgrade whose headers pass ~4 KB, so Chrome on localhost (every app's cookies) never got a bus while curl/node did (`37fbb79`)
- File store: the singer prefix, for Worker-SINGER's rendered songs (`342bd2e`)

## Delivered 2026-11-04: the bus on the portal's origin

- `location = /mqtt` in `SRC/nginx.conf` proxies the WebSocket upgrade to `Broker-Mosquitto:9001`. Before it, a
  softapp opened on `http://localhost:8080/` had no bus whenever the browser reached the bench through a single
  forwarded port: `:9001` was not forwarded and `:8080/mqtt` returned 404, so devices could neither be commanded
  nor read. Verified with an MQTT publish/subscribe round trip through `ws://localhost:8080/mqtt`.
- Pinned by the route contract (`GET /mqtt` → `Broker-Mosquitto`, `SRC/tests/portal_routes.tsv`; the stub answers
  as the broker on 9001). An nginx change here is a rebuild of `Storage-Portal` only.

## Delivered 2026-10-31: portable file names (no `:` `|` or case twins)

- The monorepo now checks out on Windows and macOS: no tracked name holds `<>:"|?*`, a trailing dot or space, a device name or a case-only twin. Colon folders became dot folders (the POD.x convention).
- The delta-capture schema path is now `…/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/delta-capture.mariadb.sql`: `SRC/API/tests/run.sh` default, `installer.php`, `index.php`, `apply-schemas.sh` and the docs follow.

## Delivered from the 2026-10-30 audit

Storage-Portal (`:8080`) is the bench's door-less read portal beside the gateway; Storage-PHP serves the OS shell's Database Browser (`APK:OS/Data/mount-database-app`); SQL-Schema-Init feeds Broker-SqlCapture and scan-api.

- **Storage-Portal stops photographing siblings** — `Docker/Dockerfile` no longer COPYs WEB.Frontend-Assets' `index.html` (nginx `location = /` redirects to `/APK%3AOS/index.html`) or `launcher/status.html` (moved into this repo as `SRC/portal/status.html`, the page that describes this image) or DockTor's `manager/web/` (a static copy that could only 404 on its own API; `/manager*` now answers a 404 that says where DockTor is, as the gateway does). The root wiki stays: *Kept by design* (PRINCIPLES.md — the only server of the monorepo's docs). Verified: `docker build` of `Docker/Dockerfile`, and `SRC/tests/portal-routes.sh` → 28/28.
- **Schema version ledger** — `SRC/schema.ledger.mariadb.sql` (`schema_migrations`) is applied first; `apply-schemas.sh` then applies each `SRC/migrations/NNNN-*.sql` once, records its sha256, and refuses an edited applied migration or a badly named one; `Dockerfile.node` bakes both. A column change now has a path that keeps the "never DROP in a base schema" rule. Verified: `docker build` of `Dockerfile.node`; `SRC/tools/tests/apply-schemas.test.sh` on MariaDB 11.4 → 11/11.
- **Tests for the read-only gate** — `SRC/db-browser/tests/run.sh` runs `gate.test.php` in the built storage-php image against MariaDB: writes, SET/GRANT, multi-statement, FOR UPDATE / FOR SHARE / LOCK IN SHARE MODE, a write hidden in a function (engine 1792), INTO OUTFILE, truncation, clamped limit, empty-result columns, and the `tables` roster. `SRC/tests/run-all.sh` is the one command for every suite (no CI by design — the root verifies nothing; run before push). Verified: 28/28, APK:API 21/21 HTTP + unit suite passing; `APK_DELTA_SCHEMA` lets `API/tests/run.sh` run outside the monorepo.
- **The two PHP tiers no longer collide** — `SRC/api/` is renamed `SRC/db-browser/` (Dockerfile.php COPYs `db/` and `lib/` to the same `/srv/apk-api`), so `api/` and `API/` cannot clash on a case-insensitive filesystem. The helpers stay per tier: *Kept by design* (different hosts, config sources and reply contracts — PRINCIPLES.md). Verified: `docker build` of `Dockerfile.php` (its `php -l` pass) and the gate suite. Handoff filed for NODE.BareMetal's `check-schema-union.py` root path.
- **Named views for the Data View** — `GET /api/db/tables?kind=view` lists only the named views (`bus_now`, `bus_coverage`, …), the stable shape; `kind=table` the internal tables; no `kind` both, as before; any other value 400. Verified: gate suite rows. The OS shell's Data View is asked to use it (handoff filed to POD.THIN/OS).
- **Self-described endpoints (round 2, for DockTor #4)** — `SQL-Proxy` and `Storage-Portal` carry `audio.apk.purpose` + `audio.apk.endpoint.<n>` labels (`Docker/docker-compose.yml`) for the three rows DockTor's `K8/endpoints.sh` kept by hand (SQL database, Web Portal, Portal status page); compose resolves the port variables into them. DockTor prints labelled rows and drops its own once the containers are recreated with them (owner's next `up`). Verified: `docker compose config -q`, and the resolved labels read `copy mysql://apkaudio:DEV.DB@localhost:3306/apkaudio …`, `open http://localhost:8080 …`, `open http://localhost:8080/status.html …`.
- **Scanalyzer schema moved to its owner (final round)** — `Docker/Dockerfile.node` COPYs `SCANALYZER.Like.audio/Docker/schema.scanalyzer.mariadb.sql` (committed there as b253f98, same statements) as `/opt/apk/schema/20-scanalyzer.mariadb.sql`; this repo's `SRC/` copy is deleted. Verified: `SRC/tools/tests/apply-schemas.test.sh` → 11/11 (scanalyzer 7/7 objects proven).
- **SNMP page redirect dropped (final round)** — PLUGIN.SNMP advertises the NETWORK.Switch softapp as its `ui_path` (f86b147), so `SRC/nginx.conf` no longer redirects `/plugins/snmp/ui*`; it is a 404. Verified: `portal-routes.sh` 28/28.
- **Bare URL aliases dated (final round, W01 deprecation register)** — `/OS/` and `/Softapps/` (this server's rewrites onto `/APK:OS/`, `/APK:Softapps/`) answer with `Deprecation`, `Sunset: Sat, 01 May 2027` and a `successor-version` link; nginx's access log is the caller list. `/FrontEnd/`, `/engine/` are web-static's own spellings and follow its register. Verified: `portal-routes.sh` asserts the Sunset on exactly the alias rows (28/28) and `Cache-Control` still on every answer.

## Delivered after the audit

- **The file store, `/api/files/` (owner's decision 2026-10-30; for PROCESSOR.SampleConversion and SCANALYZER.Like.audio's convert page)** — Storage-Portal serves GET/HEAD and accepts PUT at `/api/files/sample_conversion/<path>` into the named volume `apk-audio_storage-files` (`Docker/docker-compose.yml`), ≤ 128 MiB, 409 instead of an overwrite, safe segments only, a prefix allow-list (`sample_conversion/`). A PUT is accepted from an in-network container (the worker) or with the gateway's write credential (same user and bcrypt hash as WEB.Traffic-Router, passed through compose); the host's `:8080` and the macvlan LAN are refused with 401 without it (`SRC/portal/file-store/40-apk-file-store.sh` derives the in-network subnets at start, minus each bridge gateway and the LAN NIC, which `docker-compose.macvlan.yml` now names). Also: the healthcheck probes `/status.json`, since `/` became a redirect into web-static. Verified: `docker build`; `docker compose config -q` (with and without the macvlan overlay); `SRC/tests/portal-routes.sh` → 29/29 routes and 28/28 file-store checks from in-network, a stand-in LAN network and the host via a published loopback port.
- **File-store retention** — `SRC/portal/file-store/50-apk-file-retention.sh` (an entrypoint background loop, no sidecar) deletes `sample_conversion/` files older than `APK_FILES_RETENTION_HOURS` (default 24; `0` = keep forever; a non-number keeps files and says so) every `APK_FILES_SWEEP_SECONDS` (600), then empty job folders; nothing outside the prefix, never `.tmp`. Both variables pass through compose. Verified: `docker build`; `portal-routes.sh` with retention 1 h and a 2 s sweep — a back-dated file and its folder go, a fresh file and a back-dated file outside the prefix stay; default/0/invalid start lines checked.
- **Kept by design: in-network PUT trust** — any container on `apk-audio_default` may PUT to `/api/files/` without a credential: it is the stack's private bridge, the same trust boundary as the worker's other services; the published port and the macvlan LAN never count. Written down in PRINCIPLES.md and ARCHITECTURE.md with the way to tighten it (a per-worker token checked beside `$file_store_auth`).

## Delivered 2026-11-12

From this repository's own commits (the commit message is the record):

- File store takes youtube_audio: Worker-YOUTUBE_AUDIO's fetched songs for the Song Analyzer, swept like the other hand-offs (`2686d23`)

## Releases
- **Released `2.0.0`, tag `v2.0.0`** (2026-11-01, ROAD-3452, the owner's V2) — no SDK pin; every manifest says 2.0.0; GitHub release `v2.0.0`.

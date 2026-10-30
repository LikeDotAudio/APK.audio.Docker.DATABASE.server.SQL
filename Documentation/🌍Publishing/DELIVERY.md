# Delivery — DATABASE.server.SQL

Two deliveries: the **containers** on the bench, and **APK:API** on the public host.

## The stack (bench)

| | |
|---|---|
| **Built by** | `docker compose … up -d --build` from the APK.audio root (build context `../../../..`), or DockTor's `up-stack.sh DATABASE.server.SQL`. Images: `sql-cluster-node:local`, `sql-cluster-proxy:local`, `storage-php:local`, `storage-portal:local`. |
| **Bakes from other repos** | `Storage-Portal`: WEB.Frontend-Assets' `index.html`, `launcher/status.html`; MANAGER.Docktor's `manager/web/`; the root `README.md` and `Documentation/`. Node and PHP images: NODE.BareMetal's delta-capture schema. OS, Softapps and FrontEnd are **no longer** baked here (proxied to web-static, PLAN-3421.01 and LOOSE-storage-portal-copies), so an OS/softapp/FrontEnd edit needs `up-stack.sh WEB.Frontend-Assets` only; NODE.BareMetal's `SRC/` is not copied at all. A `Documentation/` edit is a rebuild of this stack, or none with the opt-in `Docker/docker-compose.live.yml` overlay (read-only bind of the wiki over the copy). |
| **Tested by** | each Dockerfile runs `bash -n` / `php -l` on what it copies; `docker compose config -q` (with and without the macvlan overlay); `SQL-Schema-Init` proves every schema object exists on each `up`; `SRC/API/tests/run.sh` (below). Smoke: [SMOKE.md](../🧩Manual%20and%20Artifacts/SMOKE.md). |
| **Lands at** | `127.0.0.1:3306` (SQL-Proxy), `127.0.0.1:8080` (Storage-Portal); volumes `apk-audio_sql-node-{1,2,3}-data`; backups in `/srv/apk-audio/sql-backups` on the host. |

## APK:API (public host)

| | |
|---|---|
| **Built by** | nothing — PHP 7.4 source in `SRC/API/`. |
| **Tested by** | `./PODS/POD.database/DATABASE.server.SQL/SRC/API/tests/run.sh`: MariaDB 10.6 + php:7.4-cli in Docker, 26 unit + 21 HTTP assertions (all passing 2026-10-30). Skips without Docker; fails if the schema source is missing. |
| **Shipped by** | `PODS/POD.THIN/WEB.Frontend-Assets/.apk.scripts/deploy.py` over FTPS: stages `schema.mariadb.sql` from NODE.BareMetal (hard-fails if missing), uploads `SRC/API` → `APK:API/`, skips `config.php` and `tests/`. |
| **Lands at** | `https://apk.audio/APK:API/` — check with `curl https://apk.audio/APK:API/health`. |

**Source**: https://github.com/LikeDotAudio/APK.audio.Docker.DATABASE.server.SQL.git (a submodule of APK.audio at `PODS/POD.database/`), pushed by
the root's `.apk.scripts/deploy_all.py`.

## Not automated

- No CI workflow; `tests/run.sh` is run by hand.
- `config.php` on the cPanel host (DB password, both keys) is written by hand; the first `/install` is a manual POST
  with the install key.
- Cluster mode is opt-in by environment; nothing switches it.
- Restoring a backup (`restore-verify.sh` only verifies) and widening `STORAGE_PORTAL_BIND` are manual decisions.

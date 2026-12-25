# Contract Bindings — `DATABASE.server.SQL`

Part of the **APK.audio** contracts framework (`contracts/` at the APK.audio repository root:
`@apkaudio/contracts` for TypeScript, `apkaudio-contracts` for Rust, `apkaudio_contracts` for Python).

The full contract page is [🤝Standards and Protocols/CONTRACTS.md](%F0%9F%A4%9DStandards%20and%20Protocols/CONTRACTS.md). This page is the short statement.

---

## This stack has no bus binding

No container here is a bus client, and there is no
`APK.audio/System/Protocols/DATABASE.server.SQL/...` mailbox. The bus reaches this database through
`Broker-SqlCapture` (stack `PODS/POD.databus/DATABUS.Broker.MQTT`), which subscribes to the broker and writes
the delta capture through `sql-proxy:3306`. `SRC/API/index.php` says the same of the host tier:
*never speak MQTT — the bridge holds the broker connection and posts here.*

The one bus path that crosses this stack is a pass-through: Storage-Portal's `/mqtt` proxies a browser's
WebSocket to `Broker-Mosquitto:9001` untouched (2026-11-04), so a page opened on `:8080` dials the bus on the same
origin, and a browser that reaches the bench through one forwarded port still has a bus. The portal reads and
writes nothing on it; the contract is the broker's (`PODS/POD.databus/DATABUS.Broker.MQTT`).

## The contracts this stack does keep

| Contract | Defined in | Read / written by |
|---|---|---|
| **WebSocket `/mqtt`** on `127.0.0.1:8080` → `Broker-Mosquitto:9001` (subprotocol `mqtt`, pass-through) | `location = /mqtt` in `SRC/nginx.conf` | `FrontEnd/shared/apk-bus.js` (its same-origin `/mqtt` entry) — every softapp opened on the portal |
| **SQL on `sql-proxy:3306`** (host `127.0.0.1:3306`), database `apkaudio` | `Docker/docker-compose.yml` | `Broker-SqlCapture`, `Storage-PHP`, host clients |
| **The delta-capture schema** (`bus_identity`, deltas, sessions, the `bus_now` / `bus_coverage` views) | `PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/delta-capture.mariadb.sql` | applied by `SRC/tools/apply-schemas.sh` |
| **HTTP `GET`/`PUT /api/files/sample_conversion/<path>`** (the file store: 201 stored, 409 exists, 401 needs the credential, 404 not an allowed path, 413 over 128 MiB) | `SRC/nginx.conf`, `SRC/portal/file-store/40-apk-file-store.sh`, volume `apk-audio_storage-files` | SCANALYZER.Like.audio's convert page (PUT source, GET result), PROCESSOR.SampleConversion's worker (GET source, PUT result, in-network) |
| **HTTP `GET`/`PUT /api/files/ifc/<project>/<version>.ifc`, `/api/files/bcf/<project>/<version>.bcfzip`; `GET /api/files/{ifc,bcf}/[<project>/]`** (the model archive: immutable versions, 201 stored, 409 exists, 415 wrong Content-Type, 401 needs the credential, 404 not an allowed path, 413 over 256 MiB; listings are autoindex JSON; never swept) | `SRC/nginx.conf` (`$model_type_refused`, `$model_cache`), `SRC/portal/file-store/40-apk-file-store.sh` (makes `ifc/`, `bcf/`) | WEB.Frontend-Assets `apk-softapp.js` `APKSoftapp.storeModel` / `storedModels` (Save Model's archive copy); any IFC viewer reading a version by URL |
| **The migration ledger** | `SRC/schema.ledger.mariadb.sql` (`schema_migrations`), `SRC/migrations/NNNN-*.sql` | SQL-Schema-Init; anyone changing a table's shape |
| **The Scanalyzer schema** (applied here, authored there) | `SCANALYZER.Like.audio/Docker/schema.scanalyzer.mariadb.sql`, baked by `Docker/Dockerfile.node` | `SCANALYZER.Like.audio` PHP endpoints |
| **HTTP `GET /api/db/tables`, `POST /api/db/query`** (`{"sql","limit"}` → `{columns, rows, rowCount, ms, sql}`) | `SRC/db-browser/db/*.php` (`tables?kind=view` = the named views, the stable shape for readers; `kind=table`, or none for both) | `APK:OS/Data/mount-database-app` |
| **APK:API `/bus/{now,topics,deltas,sessions,types}`** on apk.audio, `X-Api-Key` | `SRC/API/` | the shell on the public site; the bridge posts deltas |

Every key in the delta capture is a UUIDv7 minted by the caller; neither PHP tier mints one
(`SRC/API/lib/guid.php` validates, does not mint).

## Validation

The contracts validator runs from the repository root: `npm --prefix contracts run validate`.

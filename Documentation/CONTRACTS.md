# Contract Bindings — `DATABASE.server.SQL`

Part of the **APK.audio** contracts framework (`contracts/` at the APK.audio repository root:
`@apkaudio/contracts` for TypeScript, `apkaudio-contracts` for Rust, `apkaudio_contracts` for Python).

---

## This stack has no bus binding

No container here connects to the MQTT broker, and there is no
`APK.audio/System/Protocols/DATABASE.server.SQL/...` mailbox. The bus reaches this database through
`Broker-SqlCapture` (stack `PODS/POD.databus/DATABUS.Broker.MQTT`), which subscribes to the broker and writes
the delta capture through `sql-proxy:3306`. `SRC/API/index.php` says the same of the host tier:
*never speak MQTT — the bridge holds the broker connection and posts here.*

## The contracts this stack does keep

| Contract | Defined in | Read / written by |
|---|---|---|
| **SQL on `sql-proxy:3306`** (host `127.0.0.1:3306`), database `apkaudio` | `Docker/docker-compose.yml` | `Broker-SqlCapture`, `Storage-PHP`, host clients |
| **The delta-capture schema** (`bus_identity`, deltas, sessions, the `bus_now` / `bus_coverage` views) | `PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE:schema:SQL/schema/delta-capture.mariadb.sql` | applied by `SRC/tools/apply-schemas.sh` |
| **HTTP `GET`/`PUT /api/files/sample_conversion/<path>`** (the file store: 201 stored, 409 exists, 401 needs the credential, 404 not an allowed path, 413 over 128 MiB) | `SRC/nginx.conf`, `SRC/portal/file-store/40-apk-file-store.sh`, volume `apk-audio_storage-files` | SCANALYZER.Like.audio's convert page (PUT source, GET result), PROCESSOR.SampleConversion's worker (GET source, PUT result, in-network) |
| **The migration ledger** | `SRC/schema.ledger.mariadb.sql` (`schema_migrations`), `SRC/migrations/NNNN-*.sql` | SQL-Schema-Init; anyone changing a table's shape |
| **The Scanalyzer schema** (applied here, authored there) | `SCANALYZER.Like.audio/Docker/schema.scanalyzer.mariadb.sql`, baked by `Docker/Dockerfile.node` | `SCANALYZER.Like.audio` PHP endpoints |
| **HTTP `GET /api/db/tables`, `POST /api/db/query`** (`{"sql","limit"}` → `{columns, rows, rowCount, ms, sql}`) | `SRC/db-browser/db/*.php` (`tables?kind=view` = the named views, the stable shape for readers; `kind=table`, or none for both) | `APK:OS/Data/mount-database-app` |
| **APK:API `/bus/{now,topics,deltas,sessions,types}`** on apk.audio, `X-Api-Key` | `SRC/API/` | the shell on the public site; the bridge posts deltas |

Every key in the delta capture is a UUIDv7 minted by the caller; neither PHP tier mints one
(`SRC/API/lib/guid.php` validates, does not mint).

## Validation

The contracts validator runs from the repository root: `npm --prefix contracts run validate`.

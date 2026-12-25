# Manual: DATABASE.server.SQL

This manual is in Simplified Technical English (ASD-STE100).

## Purpose

This stack stores the data of APK.audio. It has a MariaDB database behind one proxy, a PHP container for database queries, and a web portal. It also holds the file store and the project model archive.

## Before you start

- You need Docker with Compose.
- You need the APK.audio monorepo checkout. The images copy files from other stacks.
- The backup folder must exist or be writable. The default is `/srv/apk-audio/sql-backups`.

WARNING: The default passwords in the compose file are public development values. Change them before you open any port to a network.

## Start the stack

1. Go to the APK.audio root folder.
2. Run `docker compose -f 'PODS/POD.database/DATABASE.server.SQL/Docker/docker-compose.yml' up -d`.
3. Wait until `SQL-Schema-Init` exits with code 0.
4. Open `http://localhost:8080` in a browser.

To start three database nodes, add `--profile cluster` and set `SQL_CLUSTER_MODE` and `SQL_CLUSTER_PEERS`.

## Use the portal

| Address | Function |
|---|---|
| `/` | opens the OS shell (`/APK:OS/index.html`) |
| `/status.html` | shows what the image contains and what answers now |
| `/mqtt` | the WebSocket to the broker |
| `/api/db/tables`, `/api/db/query` | the database browser |
| `/api/files/...` | the file store and model archive |

The database browser accepts one read statement. It does not change data.

## The status page

The status page has two columns. One column shows the build facts from `status.json`. The other column shows what answers now. It reports on this container only.

The picture below shows the route contract of the portal. A test checks each row.

![Portal route contract](../%F0%9F%93%B8Shots/portal-routes.png)

*The content of `SRC/tests/portal_routes.tsv`: method, path, status, upstream, and the path the upstream saw.*

## Store a file

1. Send `PUT /api/files/sample_conversion/<name>` with the file as the body.
2. Read the result code.
3. Get the file with `GET` on the same address.

The store keeps work files for 24 hours. It keeps IFC and BCF files until you delete them.

CAUTION: The store never overwrites a file. Use a new name for each new version.

## Change the database shape

1. Add a new numbered file in `SRC/migrations/`.
2. Do not edit a migration that the database already applied.
3. Run `SQL-Schema-Init` again.

## Run the tests

1. Run `SRC/tests/run-all.sh`.

## Troubleshooting

| Problem | Cause | Action |
|---|---|---|
| `SQL-Schema-Init` stops with an error | An applied migration changed | Restore the old file and add a new migration |
| `PUT` gets 401 | The request came from outside and had no credential | Use the gateway credential |
| `PUT` gets 409 | The file name exists | Use a new name |
| `PUT` gets 413 | The file is too large | Stay below 128 MiB, or 256 MiB for models |
| `PUT` gets 415 | Wrong content type for a model file | Send `model/step` for IFC, `application/zip` for BCF |
| `/api/db/query` gets 400 | Not a read statement, or more than one statement | Send one `SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN` or `WITH` |
| Paths under `/plugins/snmp/api/` get 502 | The switch engine is stopped | Start its stack |
| Paths under `/plugins/snmp/api/` get 403 on write | The portal is read only there | Write through the gateway |

## Limits

- The database port and the portal bind to 127.0.0.1 by default.
- The portal has no login for reads. Anybody who reaches it can read every table.
- The two PHP tiers are not access control.

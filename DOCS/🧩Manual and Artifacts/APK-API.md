# APK:API — the tier apk.audio actually executes

`PODS/POD.database/DATABASE.server.SQL/SRC/API/` · deployed to `https://apk.audio/APK:API/`

---

## Why this exists

`PODS/POD.THIN/WEB.OsApi/SRC/server.py` serves twenty-odd `/api/*` routes. **None of them run on
apk.audio.** The site is an FTPS drop of static files — `deploy.py` says so in
its own header — so `build_os_manifests.py` freezes the answers to
`/api/displays`, `/api/apps` and `/api/os/modules` into `APK:OS/system/*.json`
and ships them beside the shell. That is what makes the published site boot
into a working OS instead of an offline notice.

A frozen answer cannot report anything that changes. Probe the live site and
the gap is exact:

| URL | |
|---|---|
| `https://apk.audio/` | 200 |
| `https://apk.audio/APK%3AOS/` | 200 — the static shell |
| `https://apk.audio/api/displays` | **404** |
| `https://apk.audio/mqtt` | **404** |

The host runs **PHP against a co-located MariaDB**. That is the one server-side
execution available, and this folder is built on it. The browser reads the
DataBus delta capture through here; the MQTT bridge writes it here.

### Why not just connect the browser to the broker

It already tries. `PODS/POD.THIN/WEB.Frontend-Assets/SRC/FrontEnd/comMQTT/connectionPool.js` builds
`wss://<host>/mqtt` whenever the page is served over HTTPS from a real
hostname — and `https://apk.audio/mqtt` is a 404, because a `wss` endpoint
needs a reverse proxy and FTPS shared hosting cannot run one. A shell opened on
the live site therefore falls through to the public fallback brokers. This API
is the path that does not depend on a proxy nobody can install there.

---

## Quickstart

```bash
curl https://apk.audio/APK:API/health                      # no key needed
curl -H "X-Api-Key: $KEY" https://apk.audio/APK:API/bus/now # the bus, right now
```

```js
const api = (path, init) => fetch(`https://apk.audio/APK:API${path}`, {
    ...init, headers: { 'X-Api-Key': APK_API_KEY, 'Content-Type': 'application/json', ...(init||{}).headers }
}).then(r => r.json());

const { now } = await api('/bus/now?under=APK.audio/System');
```

---

## Routes

Every route answers JSON. Every route except `/health` requires
`X-Api-Key`. Errors are `{"error": "...", ...}` with a real status code.

### `GET /health`

**Answers before the key gate, on purpose** — a monitor that cannot separate
"the API is down" from "the API rejected my key" reports the wrong outage, and
the key is what is most likely wrong right after a deploy. It reports whether
each part is assembled, never a row of data and never a credential.

```json
{ "api": "up", "php": "7.4.33", "config": "present", "api_key": "set",
  "schema_file": "staged", "database": "reachable", "server": "10.6.16-MariaDB",
  "schema": "installed", "open_sessions": 1 }
```

### `GET /bus/now`

The latest value per topic — the capture's answer to what a retained message
gives you free on the wire, and what a freshly-loaded shell needs first.
Served from the `bus_now` **view**, so "latest" is defined in the schema beside
the three mirrors it must mean the same thing in.

`?under=<path>` scopes it to a subtree · `?limit=` (default 500, max 5000)

```json
{ "under": null, "count": 1, "limit": 500, "now": [
  { "topic": "APK.audio/System/ptp/offset_ns", "depth": 4, "value": "-18.5",
    "number": -18.5, "observed": "2026-08-30T02:52:12.968956Z",
    "held_us": 4021993, "bus": "local", "retained": false } ] }
```

> `number` is `null` when the payload did not parse as a number — **never
> zero**. A caller that coalesces it to `0` will plot silence as a reading.

### `GET /bus/topics`

The topic tree. `bus_topic` stores one row per **segment**, so
`APK.audio/System/Protocols/ptp/offset_ns` is five rows and four of them are
shared with every other `ptp` topic. That is what makes "everything under
`Protocols/ptp`" an indexed subtree range instead of a `LIKE` scan over every
distinct string.

`?under=<path>` direct children · `?under=<path>&deep=1` the whole subtree ·
no `under` returns the roots

### `POST /bus/topics`

Declare segments. Parents first — a nested path **must** name its
`parent_guid`, or the tree quietly forests and the subtree query that is the
whole point of the shape misses it. Re-declaring is a no-op, not an error: a
bridge that reconnects re-declares its tree and that has to be cheap.

```json
{ "topics": [
  { "guid": "0190…-0010", "path": "APK.audio" },
  { "guid": "0190…-0011", "path": "APK.audio/System", "parent_guid": "0190…-0010" },
  { "guid": "0190…-0012", "path": "APK.audio/System/ptp", "parent_guid": "0190…-0011", "is_leaf": true } ] }
```

### `GET /bus/deltas`

The timeline, read through `idx_delta_topic_time`.

`?topic=<path>` · `?session=<guid>` · `?since=` · `?until=` · `?limit=`

`since`/`until` are **half-open** `[since, until)`, so a caller paging by time
can use the previous page's last timestamp as the next page's start without
re-reading or skipping a row.

### `POST /bus/deltas` — the bridge's write

```json
{ "session": "0190…-0001",
  "topics":  [ { "guid": "0190…-0012", "path": "APK.audio/System/ptp", "parent_guid": "0190…-0011" } ],
  "deltas":  [ { "guid": "0190…-0020", "topic": "APK.audio/System/ptp",
                 "value": "-18.5", "observed": "2026-08-30T02:52:12.968Z",
                 "qos": 0, "retained": false, "bus": "local" } ] }
```

```json
{ "written": 1, "unchanged": 0, "sent": 1 }
```

Topics travel in the same call and the same transaction, so a bridge seeing a
path for the first time cannot land a delta without the topic row it hangs off.
Max 5000 deltas per batch.

---

## Four rules that will bite you

### 1 · You mint the GUIDs. This API never does.

Every key in the capture is a **UUIDv7 minted by the caller** before the write.
That is not a style preference — it is what makes the MariaDB, PostgreSQL and
SQL Server mirrors *mirrors* rather than three databases that share a shape.
`AUTO_INCREMENT`, `IDENTITY(1,1)` and `GENERATED AS IDENTITY` each count on
their own, so the same delta captured into all three would carry three
different ids and could never be compared, merged or replayed.

UUIDv7 specifically: its leading 48 bits are the Unix millisecond, so the key
is monotonic and the primary key index is *also* the timeline index. A UUIDv4
would scatter inserts across the B-tree and fragment the one table that grows
forever. A malformed id is a `400` naming the field, never a foreign-key error
three statements later.

### 2 · An identical republish writes no row.

The schema's whole point is that rows grow with **change**, not with traffic: a
retained heartbeat republishing `online` every second must cost nothing, and a
bench in trouble must be loud in the row count itself.

The comparison happens **server-side**, against the previous `value_hash`. A
writer cannot be trusted to have diffed correctly — it reconnects, it replays,
it resubscribes and gets every retained topic again. A repeat moves
`bus_topic.last_seen_at` and inserts nothing; the response says
`"unchanged": 1` so you can see it happened.

### 3 · No session, no meaning.

A quiet bench and an absent listener leave **exactly the same empty range** in
`bus_delta`. Only `bus_session` separates them. Never answer a "nothing
changed" question without first checking a session covered the range —
`GET /bus/sessions` is that check.

```
POST /bus/sessions                    → open, on connect
POST /bus/sessions/<guid>/heartbeat   → beat it, while it lives
POST /bus/sessions/<guid>/close       → close, on clean exit
```

`state` is derived per request, never stored: `live`, `lost` (heartbeat silent
over 120s), or `closed`. **A session whose heartbeat stopped with no `ended_at`
was killed rather than closed**, and the gap after it is "we were not watching"
— never "the bench was quiet". That is why heartbeat is its own route: a bridge
that only wrote on exit could never report the crash case, which is the case
that matters.

### 4 · `held_us` and `from` are derived for you.

How long the previous value held, and what it held. Both are answerable only
against the previous row, this API is the code that reads it, and making every
bridge reimplement that is how mirrors drift. Send them to override; omit them
and they are computed. `held_us` is `null` on a topic's first sight and on an
out-of-order arrival — there is no previous value, and a zero would be a lie
the plots would draw.

---

## Installing on the host

1. **`config.php`** — copy `config.sample.php` to `config.php` **on the
   server**. It is gitignored, it is in `deploy_excludes.IGNORED_FILES`, and it
   is never uploaded. Fill in the database password, then
   `openssl rand -hex 32` twice for `api_key` and `install_key`.

2. **Create the schema**, once:

   ```bash
   curl -X POST https://apk.audio/APK:API/install \
        -H "X-Api-Key: $KEY" -H 'Content-Type: application/json' \
        -d '{"install_key":"'"$INSTALL_KEY"'"}'
   ```

   Idempotent — every statement is `CREATE TABLE IF NOT EXISTS` or
   `CREATE OR REPLACE VIEW`, which is what makes it safe to expose as a route
   at all. It also seeds the ten-row type tree.

   `install_key` is separate from `api_key` for the reason oneScope's
   `bootstrap_key` documents: `api_key` ships inside the JavaScript bundle and
   anyone can read it, so accepting it here would let a visitor run DDL.

3. **Check it**: `curl https://apk.audio/APK:API/health` → `"schema":
   "installed"`.

### The schema is staged — and today also committed

`PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE:schema:SQL/schema/delta-capture.mariadb.sql`
is the single source — one of three mirrors that change together. `deploy.py`
(`PODS/POD.THIN/WEB.Frontend-Assets/.apk.scripts/deploy.py`) copies it in as
`schema.mariadb.sql` at upload time and hard-fails if it is missing.

**A copy is also tracked in this repository** at `SRC/API/schema.mariadb.sql`
(byte-identical to the source on 2026-10-30). The deploy overwrites it, so it
cannot ship stale, but it can drift in git; the intent was that this folder
carries no second copy.

---

## Deploying

`PODS/POD.THIN/WEB.Frontend-Assets/.apk.scripts/deploy.py` uploads `PODS/POD.database/DATABASE.server.SQL/SRC/API` → `APK:API/` beside the shell and
the engine. It stages the schema first and **hard-fails** if the mirror is
missing, rather than shipping an API whose installer points at nothing.

Not uploaded: `config.php` (`IGNORED_FILES`) and `tests/`
(`SKIP_SUBTREES`). `.php` is deliberately absent from `IGNORED_SUFFIXES` — the
"static host with no interpreter" note in `deploy_excludes.py` was only ever
true of Python.

---

## Testing

```bash
./PODS/POD.database/DATABASE.server.SQL/SRC/API/tests/run.sh
```

⚠️ **The runner cannot find its schema today.** It computes the repository root
four levels above `SRC/API` (that lands on `PODS/`, one short) and then looks for
`APK:PODS/APK:BareMetal/SRC/Core/SQL/schema/delta-capture.mariadb.sql`, a
pre-pod path. Both need correcting before the suite can run; until then it
fails on the missing schema (or skips, without Docker). The `check.sh apkapi`
lane it used to hang off no longer exists.

There is no PHP and no MariaDB on a workstation here and the target is cPanel
PHP 7.4, so `php -l` proves nothing that matters. The runner stands up
**MariaDB 10.6 and php:7.4-cli in Docker** and asserts what a lint cannot: the
`BINARY(16)` round trip through a real driver, the foreign keys firing in the
right order, and the no-row-on-republish rule. 26 unit assertions and 21 HTTP
assertions against a live front controller.

It **skips** without Docker — the call already made for `desktopfit` and
`shots`, because a contributor without Docker still has to be able to commit. A
missing schema mirror is a hard failure inside it, never a skip.

> Use `docker --mount`, never `docker -v`, anywhere near this repository. Every
> top-level path contains a `:` and `-v` splits its spec on colons.

---

## Security posture, stated plainly

**One shared secret, on reads and writes alike, and it ships inside the browser
bundle.** Anyone who views source can read it and can therefore POST deltas as
well as read them. That is a deterrent, not authentication — the same posture
oneScope's `app-api/index.php` documents for its tier, and it was
chosen deliberately here.

**Do not describe this API as access-controlled.** If that becomes untrue, the
change is a second key for writes, and this paragraph is what should be edited
to say so.

What *is* defended: `install_key` is separate and server-only, `hash_equals`
compares keys so a wrong one cannot be found a byte at a time, `config.php` and
`*.sql` and `*.test.php` are denied by `.htaccess`, every file under `lib/` and
`routes/` refuses to run unless `APK_API` is defined, and the driver's error
message — which carries the DSN and the user — is never returned to a caller.

---

## Layout

```
PODS/POD.database/DATABASE.server.SQL/SRC/API/
├── index.php              front controller: config, routing, CORS, the gate, PDO
├── config.sample.php      the shape; config.php lives only on the host
├── schema.mariadb.sql     tracked copy of the delta-capture schema (see above)
├── .htaccess              rewrite, Authorization passthrough, deny config/sql/tests
├── .user.ini              post_max_size — an oversized body is discarded SILENTLY
├── lib/
│   ├── http.php           JSON in/out, the key gate, bounded paging
│   ├── guid.php           UUIDv7 ⇄ BINARY(16); validates, does not mint
│   ├── identity.php       bus_identity + the fixed well-known type GUIDs
│   ├── db.php             the PDO connect (real prepares — BINARY needs them)
│   ├── topics.php         the segment tree
│   └── installer.php      idempotent schema apply + statement splitter
├── routes/                health · now · topics · deltas · sessions · types
└── tests/                 run.sh + the two suites (not deployed)
```

## See also

- `PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE:schema:SQL/schema/delta-capture.mariadb.sql` — the schema, and the
  reasoning behind every column
- oneScope's `app-api/` — the same pattern on the sibling host (not in this checkout)
- `PODS/POD.databus/DATABUS.Broker.MQTT/SRC/mosquitto.conf` — the LAN broker the bridge listens to

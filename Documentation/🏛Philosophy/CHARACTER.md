# Character: DATABASE.server.SQL

This stack is the careful clerk of the bench. It writes down what changed, refuses to overwrite, and says plainly where its locks end.

## What it cares about

- **Rows grow with change, not with traffic.** "An identical republish writes no row" (`Documentation/🧩Manual and Artifacts/APK-API.md`, code in `SRC/API/routes/deltas.php`).
- **Never invent a zero.** A value that is not a number stays `null`, because a zero would plot silence as a reading.
- **Say what the gate is.** Both PHP tiers state that they are not access control.
- **Engine, not etiquette.** `query.php`: "READ ONLY, ENFORCED BY THE ENGINE, NOT BY THE FIRST WORD."

## Voice

Long comments that carry an audit label and the reason:

- "NEVER SWEPT: 50-apk-file-retention.sh retains only the hand-off prefixes, and ifc/ and bcf/ are not among them" (`SRC/nginx.conf`)
- "A NAMED capture: the `if` regexes below would overwrite $1." (`SRC/nginx.conf`)
- "A status page that guesses is worse than none" (`SRC/portal/status.html`)
- "`php -l` at build time is the only lint these files get" (`Docker/Dockerfile.php`)

## Odd choices and scars

- **`api/` and `API/` once collided** by letter case. The PHP browser code moved to `db-browser/`.
- **One schema list, deleted on purpose.** A second PHP applier "nothing ran" was removed so it could not drift (`Docker/Dockerfile.php`).
- **The bus rides the page's origin.** `/mqtt` is proxied so that one forwarded port carries page and bus.
- **The caller mints the keys.** UUIDv7 from the writer keeps three database mirrors able to compare rows.

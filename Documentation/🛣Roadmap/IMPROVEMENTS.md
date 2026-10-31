# 🛣 Improvements — DATABASE.server.SQL (from the 2026-10-30 architecture audit)

What this repo should change to meet the standard, most valuable first. Source: [🔍Audits/ARCHITECTURE-AUDIT.md](../%F0%9F%94%8DAudits/ARCHITECTURE-AUDIT.md).
← [Roadmap](INDEX.md)

| # | Improvement | Category | Effort (S/M/L) | Evidence |
|---|---|---|---|---|
| 1 | Stop COPYing sibling repos into Storage-Portal. Proxy `/`, `status.html` and `manager/` to their owners (as PLAN-3421.01 did for OS/Softapps), or serve them from Frontend-Assets. | Coupling | M | `Docker/Dockerfile:22,31,33,41,54` |
| 2 | Move `schema.scanalyzer.mariadb.sql` to SCANALYZER.Like.audio (its owner) and COPY it into `Dockerfile.node` the way the delta-capture schema is. | Coupling | S | `SRC/schema.scanalyzer.mariadb.sql`, `Docker/Dockerfile.node:36-37` |
| 3 | Add a schema version ledger (a `schema_migrations` table plus numbered forward-only files) so a column can change without breaking the "never DROP" rule. | Change management | M | `SRC/tools/apply-schemas.sh` header |
| 4 | Add tests for `SRC/api/db/query.php`'s gate (write refused, `FOR UPDATE` refused, multi-statement refused, truncation) to `SRC/API/tests/run.sh`, and run that suite in a CI workflow with a MariaDB service. | Testing | M | `SRC/api/db/query.php`, `SRC/API/tests/run.sh` |
| 5 | Merge the two PHP helper sets (connect, JSON reply, error) into one `lib/`, or rename one tier so `api/` and `API/` do not collide by case. | Duplication | S | `SRC/api/lib/connect.php:23-52`, `SRC/API/lib/db.php:11`, `SRC/API/lib/http.php:84-98` |
| 6 | Point the Database Browser's Data View at named SQL views, not raw tables, so table refactors are not breaking changes for the shell. | Boundary | M | `SRC/api/db/tables.php`, `SRC/api/db/query.php` |

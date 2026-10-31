# 🛣 Improvements — DATABASE.server.SQL (from the 2026-10-30 architecture audit)

What this repo should change to meet the standard, most valuable first. Source: [🔍Audits/ARCHITECTURE-AUDIT.md](../%F0%9F%94%8DAudits/ARCHITECTURE-AUDIT.md).
← [Roadmap](INDEX.md)

| # | Improvement | Category | Effort (S/M/L) | Evidence |
|---|---|---|---|---|
| 1 | Move `schema.scanalyzer.mariadb.sql` to SCANALYZER.Like.audio (its owner) and COPY it into `Dockerfile.node` the way the delta-capture schema is. **Waiting on SCANALYZER.Like.audio (handoff filed)** — the COPY changes here the day the file exists there. | Coupling | S | `SRC/schema.scanalyzer.mariadb.sql`, `Docker/Dockerfile.node:38` |

Everything else from the audit is delivered — see [🌍Publishing/DELIVERY.md](../%F0%9F%8C%8DPublishing/DELIVERY.md#delivered-from-the-2026-10-30-audit).

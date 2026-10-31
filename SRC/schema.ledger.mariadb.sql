-- APK.audio — the schema ledger: which numbered migration ran, when, with what text.
--
-- WHY IT EXISTS (audit 2026-10-30). Every schema this cluster applies is
-- CREATE … IF NOT EXISTS and must never gain a DROP, which is right for a live
-- capture and leaves a column change with no path at all. A MIGRATION is the
-- path: a numbered, forward-only file in SRC/migrations/ (baked into
-- /opt/apk/migrations by Dockerfile.node), applied ONCE by apply-schemas.sh
-- after the base schemas, and recorded here. The base files stay as first
-- written; what changes after that is a new migration, never an edit.
--
-- THE CHECKSUM IS THE "NEVER EDIT AN APPLIED MIGRATION" RULE, ENFORCED: a file
-- whose text no longer matches the row it left here stops schema-init loudly.
-- Fix forward with the next number.
--
-- Applied first (as 00-schema-ledger.mariadb.sql) on every `up`; idempotent.

CREATE TABLE IF NOT EXISTS schema_migrations (
    version     CHAR(4)      NOT NULL PRIMARY KEY COMMENT 'the NNNN prefix of the file name',
    name        VARCHAR(200) NOT NULL COMMENT 'the file name, as applied',
    sha256      CHAR(64)     NOT NULL COMMENT 'sha256 of the file text when it was applied',
    applied_at  DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COMMENT='forward-only schema migrations applied by SQL-Schema-Init (apply-schemas.sh)';

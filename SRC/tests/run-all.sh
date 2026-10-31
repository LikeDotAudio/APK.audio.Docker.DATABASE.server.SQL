#!/usr/bin/env bash
# DATABASE.server.SQL — every suite, ONE local command (the root verifies nothing
# on purpose; this is run by hand before a push, like check.sh):
#     PODS/POD.database/DATABASE.server.SQL/SRC/tests/run-all.sh
# Each suite builds the image it tests and runs on throwaway containers only —
# nothing of the bench's is started, stopped or published.
#   portal-routes.sh            Storage-Portal's nginx routes (Docker/Dockerfile)
#   apply-schemas.test.sh       SQL-Schema-Init + the migration ledger (Dockerfile.node)
#   db-browser/tests/run.sh     /api/db/query's read-only gate and /api/db/tables (Dockerfile.php)
#   API/tests/run.sh            APK:API, the public host tier, on PHP 7.4 + MariaDB 10.6
set -uo pipefail
SRC="$(cd "$(dirname "$0")/.." && pwd)"
status=0
for suite in "$SRC/tests/portal-routes.sh" "$SRC/tools/tests/apply-schemas.test.sh" \
             "$SRC/db-browser/tests/run.sh" "$SRC/API/tests/run.sh"; do
    echo "##### ${suite#"$SRC/"}"
    if "$suite"; then echo "##### pass"; else echo "##### FAIL"; status=1; fi
done
[ "$status" = 0 ] && echo "ALL SUITES PASSED" || echo "SOME SUITE FAILED"
exit "$status"

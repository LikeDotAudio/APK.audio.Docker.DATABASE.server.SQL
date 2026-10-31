<?php
/**
 * GET /api/db/tables — the live table roster of the stack's MariaDB.
 *
 * WHAT THIS OWNS
 *   One read of information_schema for the configured database: every table
 *   with its row estimate, byte size, engine, comment and full column list.
 *   It is what `APK:OS/Data/mount-database-app` draws its sidebar and its
 *   Schema tab from.
 *
 * THE ROW COUNT IS AN ESTIMATE AND IS LABELLED AS ONE. information_schema.TABLES
 * .TABLE_ROWS is InnoDB's sampled guess and can be off by half on a table that
 * has just been bulk-loaded. The browser shows the exact count for the rows it
 * actually fetched and this number only as the table's scale; a `SELECT COUNT(*)`
 * per table would be an unbounded scan of the whole corpus on every sidebar draw.
 *
 * VIEWS ARE LISTED, NOT FILTERED OUT. A `TABLE_TYPE = "BASE TABLE"` clause
 * dropped `bus_now` and `bus_coverage` — the two things in this database most
 * worth looking at, because they are the DataBus capture already joined — and
 * dropped them SILENTLY, so the roster simply had two fewer rows than
 * `SHOW TABLES`. A view carries no DATA_LENGTH and no TABLE_ROWS, so it reports
 * a null size and a null estimate rather than a zero; the reader must not
 * render those as "0 rows, 0 B".
 *
 * `?kind=view` LISTS ONLY THE NAMED VIEWS — THE STABLE CONTRACT (audit
 * 2026-10-30). A view (`bus_now`, `bus_coverage`, …) is a published shape with
 * its own name and column list; a base table is internal and may be refactored
 * by a numbered migration (SRC/migrations/). A reader that must survive table
 * refactors — the shell's Data View — asks `?kind=view` and reads those; the
 * SQL console keeps the whole roster (`?kind=table` is the other half, and no
 * `kind` is both, as before). Any other value is a 400, not a silent "all".
 *
 * SCOPED TO ONE DATABASE, and the name is not a parameter. `apk_db_name()` is
 * the connection's own database, so this endpoint cannot be pointed at mysql.user
 * by editing a query string.
 */
define('APK_SQL_API', true);
require __DIR__ . '/../lib/connect.php';

$kinds = array('view' => array('VIEW'), 'table' => array('BASE TABLE', 'SYSTEM VERSIONED', 'SEQUENCE'));
$kind = isset($_GET['kind']) ? (string) $_GET['kind'] : '';
if ($kind !== '' && !isset($kinds[$kind])) {
    apk_error('kind must be "view" or "table" (or absent for both)', 400);
}

$pdo = apk_db();
$schema = apk_db_name();

$tables = $pdo->prepare(
    'SELECT TABLE_NAME AS name, TABLE_TYPE AS type, TABLE_ROWS AS row_estimate,
            ENGINE AS engine, DATA_LENGTH + INDEX_LENGTH AS bytes,
            TABLE_COMMENT AS comment
       FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = :schema
      ORDER BY TABLE_NAME'
);
$tables->execute(array(':schema' => $schema));
$rows = $tables->fetchAll();

/* One query for every column in the database rather than one per table: a
   roster of thirty tables was thirty-one round trips, and the sidebar is drawn
   on every Refresh. */
$cols = $pdo->prepare(
    'SELECT TABLE_NAME AS tbl, COLUMN_NAME AS name, COLUMN_TYPE AS type,
            COLUMN_KEY AS `key`, IS_NULLABLE AS nullable, EXTRA AS extra
       FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = :schema
      ORDER BY TABLE_NAME, ORDINAL_POSITION'
);
$cols->execute(array(':schema' => $schema));

$byTable = array();
foreach ($cols->fetchAll() as $c) {
    $byTable[$c['tbl']][] = array(
        'name'     => $c['name'],
        /* COLUMN_TYPE, not DATA_TYPE: the browser's Schema tab shows
           `varchar(255)` and `enum('INBOUND','OUTBOUND')`, which DATA_TYPE
           flattens to `varchar` and `enum`. */
        'type'     => strtoupper($c['type']) . ($c['extra'] ? ' ' . strtoupper($c['extra']) : ''),
        'key'      => $c['key'],
        'nullable' => $c['nullable'] === 'YES',
    );
}

$out = array();
foreach ($rows as $t) {
    if ($kind !== '' && !in_array($t['type'], $kinds[$kind], true)) { continue; }
    $out[] = array(
        'name'        => $t['name'],
        'isView'      => $t['type'] === 'VIEW',
        /* Null, not 0. A view has no row estimate and no stored bytes, and the
           reader has to be able to tell that from a table measured as empty. */
        'rowEstimate' => $t['row_estimate'] === null ? null : (int) $t['row_estimate'],
        'bytes'       => $t['bytes'] === null ? null : (int) $t['bytes'],
        'engine'      => $t['engine'],
        'comment'     => $t['comment'],
        'columns'     => isset($byTable[$t['name']]) ? $byTable[$t['name']] : array(),
    );
}

apk_json(array('status' => 'online', 'database' => $schema, 'kind' => $kind === '' ? 'all' : $kind, 'tables' => $out));

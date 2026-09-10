<?php
/**
 * POST /api/db/query — run one READ against the stack's MariaDB.
 *
 * WHAT THIS OWNS
 *   The SQL console and the Data View behind `APK:OS/Data/mount-database-app`.
 *   Body is JSON `{"sql": "...", "limit": 200}`; the reply is
 *   `{columns, rows, rowCount, ms, sql}`.
 *
 * READ ONLY, AND THE GATE IS A WHITELIST OF FIRST WORDS. Only SELECT, SHOW,
 * DESCRIBE, DESC and EXPLAIN start a statement here. A blacklist of DROP/DELETE
 * cannot be right: the set of statements that write is open-ended (RENAME,
 * CALL, GRANT, LOAD DATA, HANDLER) and any one missed is the whole corpus.
 *
 * ONE STATEMENT PER REQUEST. A trailing `; DROP TABLE audio_files` passes a
 * first-word check and is refused here instead — semicolons are rejected other
 * than a single trailing one, and PDO::ATTR_EMULATE_PREPARES is off, so the
 * driver will not multiplex in any case.
 *
 * THE LIMIT IS APPLIED BY THE READER, NOT THE QUERY. `SELECT * FROM audio_files`
 * over a 34,000-row corpus is a legal read that would put the whole table
 * through PHP's memory; rows stop being collected at `limit` and the reply says
 * it was truncated. Do not "fix" this by appending LIMIT to the SQL — the text
 * may already carry one, and two LIMIT clauses is a syntax error.
 *
 * THIS IS NOT ACCESS CONTROL. Anyone who can reach the portal can read every
 * table in the database. That is the same posture as the rest of this stack —
 * see the SECURITY NOTE at the head of docker-compose.yml — and it is stated
 * here so nothing downstream describes this endpoint as guarded.
 */
define('APK_SQL_API', true);
require __DIR__ . '/../lib/connect.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apk_error('POST a JSON body {"sql": "..."} to this endpoint', 405);
}

$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body) || !isset($body['sql'])) {
    apk_error('body must be JSON with an "sql" field', 400);
}

$sql = trim((string) $body['sql']);
if ($sql === '') { apk_error('sql is empty', 400); }

/* Strip a single trailing semicolon, then refuse any that remain: what is left
   has to be one statement. */
$sql = rtrim($sql);
if (substr($sql, -1) === ';') { $sql = rtrim(substr($sql, 0, -1)); }
if (strpos($sql, ';') !== false) {
    apk_error('one statement per request — the semicolon is refused', 400);
}

$verb = strtoupper(preg_split('/\s+/', $sql)[0]);
$allowed = array('SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', 'WITH');
if (!in_array($verb, $allowed, true)) {
    apk_error('read only — ' . $verb . ' is not one of ' . implode(', ', $allowed), 400);
}

$limit = isset($body['limit']) ? (int) $body['limit'] : 200;
if ($limit < 1)    { $limit = 1; }
if ($limit > 5000) { $limit = 5000; }

$pdo = apk_db();
$started = microtime(true);
try {
    $stmt = $pdo->query($sql);
} catch (PDOException $e) {
    /* The SQL came from the caller, so echoing the engine's complaint tells
       them what is wrong with their own text and leaks nothing they did not
       already send. */
    apk_json(array('status' => 'error', 'error' => $e->getMessage(), 'sql' => $sql), 400);
}

$rows = array();
$truncated = false;
while ($row = $stmt->fetch()) {
    if (count($rows) >= $limit) { $truncated = true; break; }
    $rows[] = $row;
}
$ms = round((microtime(true) - $started) * 1000, 2);

/* Column names off the first row, falling back to the statement's own metadata
   so an empty result still draws its headers instead of a blank grid. */
$columns = array();
if ($rows) {
    $columns = array_keys($rows[0]);
} else {
    for ($i = 0; $i < $stmt->columnCount(); $i++) {
        $meta = $stmt->getColumnMeta($i);
        $columns[] = $meta && isset($meta['name']) ? $meta['name'] : ('col' . $i);
    }
}

apk_json(array(
    'status'    => 'ok',
    'sql'       => $sql,
    'columns'   => $columns,
    'rows'      => $rows,
    'rowCount'  => count($rows),
    'truncated' => $truncated,
    'ms'        => $ms,
));

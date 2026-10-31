<?php
/**
 * First-run install: apply the delta-capture schema, seed the type tree.
 *
 * THE SCHEMA IS NOT AUTHORED HERE AND IS NOT COMMITTED HERE.
 * `PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/delta-capture.mariadb.sql` is the single source,
 * one of three mirrors that must change together. `deploy.py` copies it in as
 * `schema.mariadb.sql` at upload time — the same staging pattern the oneScope
 * tier uses for its seed file — so this folder never carries a second copy for
 * the two trees to drift apart in. Absent locally is therefore normal, and the
 * installer says so rather than pretending the schema is empty.
 *
 * Idempotent, because the source is: every statement is CREATE TABLE IF NOT
 * EXISTS or CREATE OR REPLACE VIEW, and re-applying to a live capture is a
 * no-op. That is what makes install safe to expose as a route at all.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

define('APK_SCHEMA_FILE', dirname(__DIR__) . '/schema.mariadb.sql');

/* Split on semicolons that are not inside a string or a comment.
   A naive explode(';') breaks the moment a default value or a comment contains
   one. The mirror files are hand-written and reviewed, so the dialect handled
   here is deliberately small: -- line comments, single and double quoted
   strings, and backtick identifiers. Anything else is a reason to fail loudly
   rather than to guess. */
function apk_schema_split($sql) {
    $statements = array();
    $current = '';
    $length = strlen($sql);
    $quote = null;

    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];

        if ($quote === null && $char === '-' && $i + 1 < $length && $sql[$i + 1] === '-') {
            /* Line comment: skip to the newline, keeping it so line numbers in
               an error still mean something. */
            while ($i < $length && $sql[$i] !== "\n") $i++;
            $current .= "\n";
            continue;
        }

        if ($quote !== null) {
            $current .= $char;
            if ($char === '\\' && $i + 1 < $length) {   // escaped char inside a string
                $current .= $sql[++$i];
                continue;
            }
            if ($char === $quote) $quote = null;
            continue;
        }

        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            $current .= $char;
            continue;
        }

        if ($char === ';') {
            if (trim($current) !== '') $statements[] = trim($current);
            $current = '';
            continue;
        }

        $current .= $char;
    }

    if (trim($current) !== '') $statements[] = trim($current);
    return $statements;
}

/* True when the capture's tables are already there. Cheaper and more honest
   than counting statements: the question is "can this API answer", not "did
   the installer run". */
function apk_schema_installed($pdo) {
    try {
        $pdo->query('SELECT 1 FROM bus_delta LIMIT 1');
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

function apk_install($pdo) {
    if (!is_file(APK_SCHEMA_FILE)) {
        apk_fail(500, 'schema.mariadb.sql is not on this host', array(
            'detail' => 'deploy.py stages it from PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/delta-capture.mariadb.sql. '
                      . 'A hand-uploaded API folder will not have it.',
        ));
    }
    $sql = file_get_contents(APK_SCHEMA_FILE);
    $statements = apk_schema_split($sql);

    $applied = 0;
    foreach ($statements as $statement) {
        try {
            $pdo->exec($statement);
            $applied++;
        } catch (PDOException $e) {
            /* Name the statement that failed. An install that dies with a bare
               driver message leaves whoever is holding it guessing which of
               forty statements the host would not take. */
            apk_fail(500, 'a schema statement was refused', array(
                'statement' => substr($statement, 0, 240),
                'driver' => $e->getMessage(),
                'applied_before_failure' => $applied,
            ));
        }
    }
    return array('statements' => $applied, 'types' => apk_types_seed($pdo));
}

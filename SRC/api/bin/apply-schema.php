<?php
/**
 * Apply this stack's schemas to its MariaDB. One shot, then exit.
 *
 * WHAT THIS OWNS
 *   Reading every file in $SCHEMAS and executing it statement by statement
 *   against the configured database. It is `schema-init`'s whole command.
 *
 * TWO SCHEMAS, TWO STACKS, ONE DATABASE. `scanalyzer` is this stack's own.
 * `delta-capture` belongs to Server:Broker:MQTT, whose `Broker-SqlCapture`
 * opens its session against THIS database and exits 1 while `bus_type` is
 * missing. Nothing else on the `up` path applied it, so a volume recreated
 * without it restart-looped the capture forever — measured twice, on
 * 2026-09-06 and 2026-09-07, both times "fixed" by a hand-apply the next
 * volume threw away. A third stack joins by adding a row here. PLAN-999.01.
 *
 * IT MUST BE SAFE TO RUN ON EVERY `up`, because it does. Both files are
 * CREATE TABLE IF NOT EXISTS / CREATE OR REPLACE VIEW throughout, so this is
 * a no-op against a live corpus. It must never gain a DROP — the reset lives
 * in `SCAN/Web_Front/tools/api/init_db.php` and stays there.
 *
 * IT WAITS, RATHER THAN FAILING FAST. compose gates this on the database's
 * healthcheck, but a container that answers `--connect` can still refuse the
 * next connection for a second or two. Twenty tries, one second apart.
 */

/* ORDER MATTERS ONLY IF A LATER SCHEMA EVER REFERENCES AN EARLIER ONE. Neither
   does today — they are disjoint table sets sharing one database — but the list
   is applied in order so that a future foreign key has somewhere to be correct.

   `expect` is checked AFTER everything is applied, and it is the real gate: an
   `$applied` count proves statements ran, not that the objects a dependent
   container will ask for exist. Views belong in it — information_schema.TABLES
   carries them, and `bus_now` is as load-bearing to a reader as `bus_delta`.

   AND IT IS NOW ALSO CHECKED WITHOUT STARTING ANYTHING. This array was, until
   PLAN-1001.01, the only statement of what the shared database owes its
   dependants, and the only way to test it was to run the containers and watch
   what restart-looped. `PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE:schema:SQL/test/check-schema-union.py`
   reads the SQL each dependant actually executes off disk and refuses a table
   that no row below promises — so a third stack joins by adding a row HERE and
   a source root THERE, and forgetting either one is a red check rather than an
   outage. It ran in the old check.sh `apkapi` lane (retired in 2240c51e5); no lane
   runs it now, but by hand it runs and goes red on a gap (`--self-test` proves it
   still can) -- it finds the checkout by `PODS/POD.database/`. */
$SCHEMAS = array(
    array(
        'label'  => 'scanalyzer',
        'path'   => '/opt/apk/schema.scanalyzer.mariadb.sql',
        'expect' => array('paths', 'audio_files', 'metadata', 'classification',
                          'spectral_features', 'musicality', 'envelope'),
    ),
    array(
        'label'  => 'delta-capture',
        'path'   => '/opt/apk/delta-capture.mariadb.sql',
        'expect' => array('bus_type', 'bus_identity', 'bus_session', 'bus_topic',
                          'bus_delta', 'bus_now', 'bus_coverage'),
    ),
);

foreach ($SCHEMAS as $schema) {
    if (!is_file($schema['path'])) {
        fwrite(STDERR, "schema-init: {$schema['path']} is not in this image\n");
        exit(2);
    }
}

$host = getenv('SCAN_DB_HOST') ?: 'mariadb';
$port = (int) (getenv('SCAN_DB_PORT') ?: 3306);
$name = getenv('SCAN_DB_NAME') ?: 'apkaudio';
$user = getenv('SCAN_DB_USER') ?: 'apkaudio';
$pass = getenv('SCAN_DB_PASS') ?: '';
$dsn  = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);

$pdo = null;
for ($try = 1; $try <= 20; $try++) {
    try {
        $pdo = new PDO($dsn, $user, $pass, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
        break;
    } catch (PDOException $e) {
        fwrite(STDERR, "schema-init: waiting for $host:$port/$name ($try/20)\n");
        sleep(1);
    }
}
if ($pdo === null) {
    fwrite(STDERR, "schema-init: gave up connecting to $host:$port/$name\n");
    exit(1);
}

/* SPLITTING ON `;` IS SOUND HERE ONLY BECAUSE THE INPUTS ARE. Both files are
   DDL with no stored routine, no trigger and no string literal containing a
   semicolon — re-checked against delta-capture.mariadb.sql on 2026-09-09, whose
   only semicolon-bearing `--` comments are full lines the preg_replace below
   strips before the split. A schema carrying a seed row with a `;` in it is what
   breaks this: put a real delimiter-aware reader here — `APK:API/lib/installer.php`
   already has one — rather than quoting around it. */
$applied = array();
foreach ($SCHEMAS as $schema) {
    $sql   = preg_replace('/^\s*--.*$/m', '', file_get_contents($schema['path']));
    $count = 0;
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        try {
            $pdo->exec($statement);
            $count++;
        } catch (PDOException $e) {
            fwrite(STDERR, "schema-init: {$schema['label']}: " . $e->getMessage() . "\n");
            exit(1);
        }
    }
    $applied[$schema['label']] = $count;
}

/* Report EVERY schema before exiting, rather than bailing on the first short
   one: a stack that is missing both sets should say so in one run. */
$ok = true;
$report = array();
foreach ($SCHEMAS as $schema) {
    $quoted  = array_map(array($pdo, 'quote'), $schema['expect']);
    $present = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
          WHERE TABLE_SCHEMA = " . $pdo->quote($name) . "
            AND TABLE_NAME IN (" . implode(',', $quoted) . ")"
    )->fetchColumn();

    $want = count($schema['expect']);
    if ($present !== $want) {
        $ok = false;
        fwrite(STDERR, "schema-init: {$schema['label']} is short — $present/$want present in $name\n");
    }
    $report[] = "{$schema['label']} {$applied[$schema['label']]} stmt · $present/$want";
}

fwrite(STDOUT, "schema-init: " . implode(' | ', $report) . " in $name\n");
exit($ok ? 0 : 1);

<?php
/**
 * Apply the scanalyzer schema to this stack's MariaDB. One shot, then exit.
 *
 * WHAT THIS OWNS
 *   Reading /opt/apk/schema.scanalyzer.mariadb.sql and executing it statement
 *   by statement against the configured database. It is the `schema-init`
 *   service's whole command.
 *
 * IT MUST BE SAFE TO RUN ON EVERY `up`, because it does. The schema is
 * CREATE TABLE IF NOT EXISTS throughout, so this is a no-op against a corpus
 * that already exists. It must never gain a DROP — the reset lives in
 * `SCAN/Web_Front/tools/api/init_db.php` and stays there.
 *
 * IT WAITS, RATHER THAN FAILING FAST. compose gates this on the database's
 * healthcheck, but a container that answers `--connect` can still refuse the
 * next connection for a second or two, and a schema-init that lost that race
 * left the corpus tables missing with a green stack. Twenty tries, one second
 * apart, then a non-zero exit that names the reason.
 *
 * SPLITTING ON `;` IS SOUND HERE ONLY BECAUSE THE INPUT IS. The schema file is
 * DDL with no stored routine, no trigger and no string literal containing a
 * semicolon. If one is ever added, this splitter is what breaks — put a real
 * delimiter-aware reader here rather than quoting around it.
 */
$path = '/opt/apk/schema.scanalyzer.mariadb.sql';
if (!is_file($path)) {
    fwrite(STDERR, "schema-init: $path is not in this image\n");
    exit(2);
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

/* Comment lines first: a `--` comment can carry a semicolon and would
   otherwise split one statement into two halves that are each invalid. */
$sql = preg_replace('/^\s*--.*$/m', '', file_get_contents($path));

$applied = 0;
foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
    try {
        $pdo->exec($statement);
        $applied++;
    } catch (PDOException $e) {
        fwrite(STDERR, "schema-init: " . $e->getMessage() . "\n");
        exit(1);
    }
}

$tables = $pdo->query(
    "SELECT COUNT(*) FROM information_schema.TABLES
      WHERE TABLE_SCHEMA = " . $pdo->quote($name) . "
        AND TABLE_NAME IN ('paths','audio_files','metadata','classification',
                           'spectral_features','musicality','envelope')"
)->fetchColumn();

fwrite(STDOUT, "schema-init: $applied statements applied · $tables/7 scanalyzer tables present in $name\n");
exit($tables == 7 ? 0 : 1);

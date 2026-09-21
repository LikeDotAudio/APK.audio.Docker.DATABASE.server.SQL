<?php
/**
 * End-to-end test of the capture write path against a real MariaDB.
 *
 * CLI only, and it says so on its first statement — this file sits in a folder
 * Apache will serve real files out of, and it reads config.php.
 *
 * It exercises the paths that cannot be proved by reading the code: the
 * BINARY(16) round trip through a real driver, the foreign keys firing in the
 * right order, and the one rule the whole schema exists for — that an identical
 * republished payload writes no row.
 *
 * Run:  APK_API_DSN=... APK_API_USER=... APK_API_PASS=... php tests/capture.test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('APK_API', true);
require __DIR__ . '/../lib/http.php';
require __DIR__ . '/../lib/guid.php';
require __DIR__ . '/../lib/identity.php';
require __DIR__ . '/../lib/topics.php';
require __DIR__ . '/../lib/installer.php';

$passed = 0; $failed = 0;
function ok($name, $condition, $detail = '') {
    global $passed, $failed;
    if ($condition) { $passed++; echo "  ok   $name\n"; }
    else { $failed++; echo "  FAIL $name" . ($detail !== '' ? "  ($detail)" : '') . "\n"; }
}

$pdo = new PDO(getenv('APK_API_DSN'), getenv('APK_API_USER'), getenv('APK_API_PASS'), array(
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
));

echo "\nschema\n";
$result = apk_install($pdo);
ok('install applies the mirror', $result['statements'] > 0, "statements={$result['statements']}");
ok('install seeds the type tree', $result['types'] === 10, "seeded={$result['types']}");
ok('install is idempotent', apk_install($pdo)['types'] === 0);
ok('schema reports installed', apk_schema_installed($pdo));

echo "\nguids\n";
$text = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
ok('pack/unpack round trips', apk_guid_text(apk_guid_pack($text)) === $text);
ok('a non-uuid is refused', apk_guid_pack('not-a-uuid') === null);
ok('minted guid is version 7', (ord(apk_uuid7()[6]) & 0xf0) === 0x70);
/* BINARY(16) sorts by time only because UUIDv7 puts the millisecond first.
   Proving it here is the point: a v4 key would scatter and this would fail. */
$first = apk_uuid7(); usleep(2000); $second = apk_uuid7();
ok('uuid7 sorts by time as bytes', strcmp($first, $second) < 0);

echo "\nsession\n";
$session = apk_uuid7();
$now = apk_now();
$identity = apk_identity_inserter($pdo);
$identity($session, APK_TYPE_SESSION, $now);
$pdo->prepare('INSERT INTO bus_session (session_guid, listener, vendor, broker_host,
        broker_port, bus, started_at, heartbeat_at) VALUES (?,?,?,?,?,?,?,?)')
    ->execute(array($session, 'test-listener', 'mosquitto', '127.0.0.1', 1883, 'local', $now, $now));
ok('session opens', (bool) $pdo->query('SELECT 1 FROM bus_session')->fetch());

echo "\ntopics\n";
$root = apk_uuid7(); $mid = apk_uuid7(); $leaf = apk_uuid7();
$inserted = apk_topics_declare($pdo, array(
    array('guid' => apk_guid_text($root), 'path' => 'APK.audio'),
    array('guid' => apk_guid_text($mid),  'path' => 'APK.audio/System', 'parent_guid' => apk_guid_text($root)),
    array('guid' => apk_guid_text($leaf), 'path' => 'APK.audio/System/ptp', 'parent_guid' => apk_guid_text($mid), 'is_leaf' => true),
));
ok('three segments declared', $inserted === 3, "inserted=$inserted");
ok('re-declaring is a no-op', apk_topics_declare($pdo, array(
    array('guid' => apk_guid_text($root), 'path' => 'APK.audio'))) === 0);
ok('path resolves to its guid', apk_topic_by_path($pdo, 'APK.audio/System/ptp') === $leaf);
ok('an unseen path resolves to null', apk_topic_by_path($pdo, 'APK.audio/nope') === null);

echo "\nvalue typing\n";
ok('a number types as number',  apk_value_type('42.5') === APK_TYPE_NUMBER);
ok('true types as boolean',     apk_value_type('true') === APK_TYPE_BOOLEAN);
ok('an object types as json',   apk_value_type('{"a":1}') === APK_TYPE_JSON);
ok('prose types as text',       apk_value_type('online') === APK_TYPE_TEXT);
/* NULL is never returned - an unparseable payload is text, and text is a type.
   A null here would violate fk_delta_vtype and fail three statements later. */
ok('an empty payload still types', apk_value_type(null) === APK_TYPE_TEXT);

echo "\nthe diff rule\n";
$insert = $pdo->prepare('INSERT IGNORE INTO bus_delta (delta_guid, session_guid, topic_guid,
        observed_at, prev_value, value, value_num, value_json, value_type_guid, value_hash,
        held_us, qos, retained, bus) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$write = function ($value) use ($pdo, $insert, $identity, $session, $leaf) {
    $guid = apk_uuid7(); $at = apk_now(); $hash = apk_hash32($value);
    $prior = $pdo->prepare('SELECT value_hash FROM bus_delta WHERE topic_guid = ?
                            ORDER BY observed_at DESC, delta_guid DESC LIMIT 1');
    $prior->execute(array($leaf));
    $row = $prior->fetch();
    if ($row && $row['value_hash'] === $hash) return false;   // the rule under test
    $identity($guid, APK_TYPE_DELTA, $at);
    $insert->execute(array($guid, $session, $leaf, $at, null, $value,
        is_numeric($value) ? (float) $value : null, null,
        apk_value_type($value), $hash, null, 0, 0, 'local'));
    return true;
};
ok('first value writes',            $write('online') === true);
ok('an identical republish does not', $write('online') === false);
ok('a changed value writes',        $write('offline') === true);
$count = (int) $pdo->query('SELECT COUNT(*) n FROM bus_delta')->fetch()['n'];
ok('two rows for three publishes', $count === 2, "rows=$count");

echo "\nviews\n";
$nowRows = $pdo->query('SELECT topic, value FROM bus_now')->fetchAll();
ok('bus_now returns the latest only', count($nowRows) === 1 && $nowRows[0]['value'] === 'offline',
   json_encode($nowRows));
ok('bus_coverage answers', is_array($pdo->query('SELECT * FROM bus_coverage')->fetchAll()));

echo "\nstatement splitter\n";
$split = apk_schema_split("SELECT ';' AS a; -- a ; in a comment\nSELECT `b;c`; SELECT 1;");
ok('a semicolon in a string does not split', count($split) === 3, 'got ' . count($split));
ok('a semicolon in a comment does not split', strpos($split[1], 'b;c') !== false);

echo "\n" . ($failed ? "FAILED $failed" : "PASSED $passed") . " ($passed passed, $failed failed)\n";
exit($failed ? 1 : 0);

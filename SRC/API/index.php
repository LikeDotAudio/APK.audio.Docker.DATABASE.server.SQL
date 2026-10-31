<?php
/**
 * APK:API — the front controller for the apk.audio host tier.
 *
 * WHAT THIS OWNS
 *   Config, routing, CORS, the api_key gate, the PDO connect, and first-run
 *   install. Nothing else: helpers live in lib/, handlers in routes/.
 *
 * WHY IT EXISTS
 *   apk.audio is an FTPS drop of static files — `deploy.py` says so in its own
 *   header — so `APK:OS/server.py` and its /api/* routes do not run there. The
 *   shell falls back to the frozen snapshots in APK:OS/system/, which cannot
 *   answer anything that changes. PHP is the one thing the host executes, and
 *   MariaDB is already provisioned beside it. This is that tier.
 *
 * WHAT IT MUST NOT DO
 *   - Never mint a GUID. Every key in the delta capture is a UUIDv7 minted by
 *     the CALLER before it posts, which is what makes the three SQL mirrors
 *     mirrors rather than three databases that share a shape. See
 *     PODS/POD.THICK/NODE.BareMetal/SRC/Core/DATABASE.schema.SQL/schema/delta-capture.mariadb.sql.
 *   - Never speak MQTT. The bridge holds the broker connection and posts here;
 *     PHP on shared hosting has no long-lived process to hold a subscription.
 *   - Never read config.php from git. It exists only on the host.
 *
 * THE GATE, STATED HONESTLY
 *   One shared secret in `X-Api-Key`, on reads and writes alike. It ships
 *   inside the browser bundle, so anyone who views source can also POST. That
 *   is a deterrent, not authentication, and it is a deliberate choice matching
 *   the oneScope tier. Do not describe this API as access-controlled.
 */

define('APK_API', true);

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(array(
        'error' => 'config.php is missing',
        'detail' => 'Copy config.sample.php to config.php on the host and fill it in. '
                  . 'It is gitignored on purpose and is never uploaded by deploy.py.',
    ));
    exit;
}
$config = require $configPath;

/* Order matters: identity.php defines its type constants by CALLING
   apk_guid_pack(), so guid.php has to be loaded before it. */
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/guid.php';
require __DIR__ . '/lib/identity.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/topics.php';
require __DIR__ . '/lib/installer.php';

apk_cors($config);

/* The path this request is asking for, with the install directory removed.
   Derived from SCRIPT_NAME rather than hardcoded, so the folder can be renamed
   on the host without touching the code. */
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($base !== '' && strpos($path, $base) === 0) {
    $path = substr($path, strlen($base));
}
$path = '/' . trim($path, '/');
$method = $_SERVER['REQUEST_METHOD'];

/* /health answers BEFORE the key gate. A monitor that cannot tell "the API is
   down" from "the API rejected my key" reports the wrong outage. It reveals
   only whether the tier is assembled — never a row of data. */
if ($path === '/health' || $path === '/') {
    require __DIR__ . '/routes/health.php';
    apk_route_health($config);
    exit;
}

apk_require_key($config);

$pdo = apk_connect($config);

/* POST /install — apply the schema and seed the type tree, idempotently.
   Behind its OWN key, following the same reasoning oneScope's bootstrap_key
   documents: api_key ships inside the JavaScript bundle and anyone can read it,
   so accepting it here would let a visitor run DDL on the capture. install_key
   exists only in config.php, on the server. */
if ($path === '/install') {
    if ($method !== 'POST') apk_fail(405, 'POST only');
    $expected = isset($config['install_key']) ? $config['install_key'] : '';
    if ($expected === '' || $expected === 'REPLACE_WITH_A_DIFFERENT_LONG_RANDOM_SECRET') {
        apk_fail(403, 'install_key is not configured on this host');
    }
    $body = apk_json_body();
    if (!hash_equals($expected, (string) (isset($body['install_key']) ? $body['install_key'] : ''))) {
        apk_fail(403, 'bad install_key');
    }
    apk_ok(apk_install($pdo));
}

$routes = array(
    '/bus/now'      => 'now.php',
    '/bus/topics'   => 'topics.php',
    '/bus/deltas'   => 'deltas.php',
    '/bus/sessions' => 'sessions.php',
    '/bus/types'    => 'types.php',
);

/* Longest prefix wins, so /bus/sessions/<guid>/heartbeat reaches sessions.php
   with its tail intact rather than falling to the 404 below. */
$matched = null;
$tail = '';
foreach ($routes as $prefix => $file) {
    if ($path === $prefix || strpos($path, $prefix . '/') === 0) {
        if ($matched === null || strlen($prefix) > strlen($matched)) {
            $matched = $prefix;
            $tail = trim(substr($path, strlen($prefix)), '/');
            $handler = $file;
        }
    }
}

if ($matched === null) {
    apk_fail(404, 'no such route', array('path' => $path, 'routes' => array_keys($routes)));
}

require __DIR__ . '/routes/' . $handler;
call_user_func('apk_route_' . basename($handler, '.php'), $pdo, $config, $method, $tail);

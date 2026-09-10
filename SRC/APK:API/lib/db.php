<?php
/**
 * The PDO connect, and nothing else.
 *
 * On cPanel, PHP and MariaDB are co-located, so the host is 127.0.0.1 and there
 * is no remote-access whitelist to maintain. The credentials come from
 * config.php, which lives only on the server.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

function apk_connect($config) {
    $db = isset($config['db']) ? $config['db'] : array();
    foreach (array('host', 'name', 'user') as $required) {
        if (empty($db[$required])) {
            apk_fail(500, "config.php is missing db.$required");
        }
    }
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $db['host'], isset($db['port']) ? (int) $db['port'] : 3306, $db['name']);
    try {
        $pdo = new PDO($dsn, $db['user'], isset($db['pass']) ? $db['pass'] : '', array(
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            /* Real prepares, not emulated. BINARY(16) parameters must reach
               MariaDB as bytes; emulation would quote them as text and every
               GUID lookup would miss. */
            PDO::ATTR_EMULATE_PREPARES => false,
        ));
    } catch (PDOException $e) {
        /* The message can carry the DSN and the user. Report that the connect
           failed, not what it failed with — this response is public. */
        apk_fail(503, 'the database is not reachable from this host');
    }
    return $pdo;
}

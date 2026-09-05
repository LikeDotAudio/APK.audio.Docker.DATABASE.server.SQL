<?php
/**
 * GET /health — is this tier assembled, and can it answer.
 *
 * Answers BEFORE the api_key gate, deliberately. A monitor that cannot separate
 * "the API is down" from "the API rejected my key" reports the wrong outage,
 * and the key is the thing most likely to be wrong right after a deploy.
 *
 * It reports only whether each part is present — never a row, never a
 * credential, never the driver's message, which carries the DSN and the user.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

function apk_route_health($config) {
    $report = array(
        'api' => 'up',
        'php' => PHP_VERSION,
        'time' => apk_iso(apk_now()),
        'config' => is_file(__DIR__ . '/../config.php') ? 'present' : 'missing',
        'api_key' => (!empty($config['api_key'])
                      && $config['api_key'] !== 'REPLACE_WITH_LONG_RANDOM_SECRET') ? 'set' : 'unset',
        'schema_file' => is_file(APK_SCHEMA_FILE) ? 'staged' : 'not staged',
    );

    /* The database half is attempted, never assumed. A tier whose PHP runs and
       whose MariaDB does not is the exact state this route exists to name. */
    $db = isset($config['db']) ? $config['db'] : array();
    if (empty($db['host']) || empty($db['name']) || empty($db['user'])) {
        $report['database'] = 'not configured';
        $report['schema'] = 'unknown';
        apk_send(200, $report);
        return;
    }

    try {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $db['host'], isset($db['port']) ? (int) $db['port'] : 3306, $db['name']);
        $pdo = new PDO($dsn, $db['user'], isset($db['pass']) ? $db['pass'] : '', array(
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ));
        $report['database'] = 'reachable';
        $report['server'] = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        $report['schema'] = apk_schema_installed($pdo) ? 'installed' : 'absent';

        if ($report['schema'] === 'installed') {
            /* Coverage, not row counts. "How many deltas" is a table scan on the
               one table that grows forever; "is a listener live" is the question
               a health check is actually asked. */
            $open = $pdo->query(
                'SELECT COUNT(*) AS n FROM bus_session WHERE ended_at IS NULL'
            )->fetch();
            $report['open_sessions'] = (int) $open['n'];
        }
    } catch (PDOException $e) {
        $report['database'] = 'unreachable';
        $report['schema'] = 'unknown';
    }

    apk_send(200, $report);
}

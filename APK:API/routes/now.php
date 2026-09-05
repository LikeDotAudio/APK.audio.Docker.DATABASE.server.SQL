<?php
/**
 * GET /bus/now — the latest value per topic.
 *
 * This is the capture's answer to what a retained message gives you for free on
 * the wire, and it is the route the browser opens with: a shell that has just
 * loaded needs the CURRENT state of the bus, not its history.
 *
 * Served from the `bus_now` view rather than a query written here, so the
 * definition of "latest" lives in the schema beside the three mirrors it has to
 * mean the same thing in.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

function apk_route_now($pdo, $config, $method, $tail) {
    if ($method !== 'GET') apk_fail(405, 'GET only');

    $limit = apk_int('limit', 500, 1, 5000);
    $under = isset($_GET['under']) ? trim($_GET['under'], '/') : '';

    if ($under !== '') {
        $statement = $pdo->prepare(
            'SELECT topic, depth, value, value_num, observed_at, held_us, bus, retained
               FROM bus_now
              WHERE topic = ? OR topic LIKE CONCAT(?, \'/%\')
              ORDER BY topic LIMIT ' . $limit
        );
        $statement->execute(array($under, $under));
    } else {
        $statement = $pdo->prepare(
            'SELECT topic, depth, value, value_num, observed_at, held_us, bus, retained
               FROM bus_now ORDER BY topic LIMIT ' . $limit
        );
        $statement->execute();
    }

    $rows = array();
    foreach ($statement->fetchAll() as $row) {
        $rows[] = array(
            'topic' => $row['topic'],
            'depth' => (int) $row['depth'],
            'value' => $row['value'],
            /* NULL means "the payload did not parse as a number" — never zero.
               A caller that coalesces this to 0 will plot silence as a reading. */
            'number' => $row['value_num'] === null ? null : (float) $row['value_num'],
            'observed' => apk_iso($row['observed_at']),
            'held_us' => $row['held_us'] === null ? null : (int) $row['held_us'],
            'bus' => $row['bus'],
            'retained' => (bool) $row['retained'],
        );
    }

    apk_ok(array('under' => $under === '' ? null : $under,
                 'now' => $rows, 'count' => count($rows), 'limit' => $limit));
}

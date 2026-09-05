<?php
/**
 * GET  /bus/deltas — the timeline, read through idx_delta_topic_time
 * POST /bus/deltas — the bridge's batch write
 *
 * ONE ROW PER CHANGE, AND THAT RULE IS ENFORCED HERE.
 * The schema's whole point is that rows grow with change rather than with
 * traffic: a retained heartbeat republishing `online` every second must cost
 * nothing, and a bench in trouble must be loud in the row count itself. A
 * writer cannot be trusted to have diffed correctly — it reconnects, it replays,
 * it resubscribes and gets every retained topic again — so the comparison
 * against the previous value_hash happens on this side. A repeat moves
 * bus_topic.last_seen_at and inserts nothing.
 *
 * prev_value and held_us are DERIVED here when the caller omits them. They are
 * answerable only against the previous row, this is the code that reads it, and
 * making every bridge reimplement that is how the three mirrors drift.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

function apk_route_deltas($pdo, $config, $method, $tail) {
    if ($method === 'POST') { apk_deltas_write($pdo); }
    if ($method !== 'GET') apk_fail(405, 'GET or POST');

    $limit = apk_int('limit', 500, 1, 5000);
    $where = array();
    $args = array();

    if (!empty($_GET['topic'])) {
        $guid = apk_topic_by_path($pdo, $_GET['topic']);
        if ($guid === null) apk_fail(404, 'no such topic', array('path' => $_GET['topic']));
        $where[] = 'd.topic_guid = ?';
        $args[] = $guid;
    }
    if (!empty($_GET['session'])) {
        $where[] = 'd.session_guid = ?';
        $args[] = apk_guid_require($_GET['session'], 'session');
    }
    /* since/until are half-open [since, until): a caller paging by time must be
       able to use the previous page's last timestamp as the next page's start
       without re-reading or skipping that row. */
    if (!empty($_GET['since'])) { $where[] = 'd.observed_at >= ?'; $args[] = apk_sql_time($_GET['since'], 'since'); }
    if (!empty($_GET['until'])) { $where[] = 'd.observed_at <  ?'; $args[] = apk_sql_time($_GET['until'], 'until'); }

    $sql = 'SELECT d.delta_guid, d.session_guid, t.path AS topic, d.observed_at,
                   d.prev_value, d.value, d.value_num, d.held_us, d.qos,
                   d.retained, d.bus
              FROM bus_delta d
              JOIN bus_topic t ON t.topic_guid = d.topic_guid';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);
    /* delta_guid breaks the tie, and it is a UUIDv7 — so two deltas sharing a
       microsecond still order by the time they were minted, not arbitrarily. */
    $sql .= ' ORDER BY d.observed_at DESC, d.delta_guid DESC LIMIT ' . $limit;

    $statement = $pdo->prepare($sql);
    $statement->execute($args);

    $deltas = array();
    foreach ($statement->fetchAll() as $row) {
        $deltas[] = array(
            'guid' => apk_guid_text($row['delta_guid']),
            'session' => apk_guid_text($row['session_guid']),
            'topic' => $row['topic'],
            'observed' => apk_iso($row['observed_at']),
            'from' => $row['prev_value'],
            'value' => $row['value'],
            'number' => $row['value_num'] === null ? null : (float) $row['value_num'],
            'held_us' => $row['held_us'] === null ? null : (int) $row['held_us'],
            'qos' => (int) $row['qos'],
            'retained' => (bool) $row['retained'],
            'bus' => $row['bus'],
        );
    }

    apk_ok(array('deltas' => $deltas, 'count' => count($deltas), 'limit' => $limit));
}


function apk_deltas_write($pdo) {
    $body = apk_json_body();

    $session = apk_guid_require(isset($body['session']) ? $body['session'] : null, 'session');
    $incoming = isset($body['deltas']) ? $body['deltas'] : array();
    if (!is_array($incoming)) apk_fail(400, 'deltas must be an array');
    if (count($incoming) > 5000) {
        apk_fail(413, 'at most 5000 deltas per batch', array('sent' => count($incoming)));
    }

    /* The session has to exist before its deltas: fk_delta_session says so, and
       a batch posted against a session that was never opened is a bridge bug
       worth naming rather than a constraint error to decode. */
    $check = $pdo->prepare('SELECT 1 FROM bus_session WHERE session_guid = ?');
    $check->execute(array($session));
    if (!$check->fetch()) {
        apk_fail(409, 'no such session — POST /bus/sessions before posting deltas');
    }

    $previous = $pdo->prepare(
        'SELECT value_hash, value, observed_at FROM bus_delta
          WHERE topic_guid = ? ORDER BY observed_at DESC, delta_guid DESC LIMIT 1'
    );
    $insert = $pdo->prepare(
        'INSERT IGNORE INTO bus_delta
            (delta_guid, session_guid, topic_guid, observed_at, prev_value, value,
             value_num, value_json, value_type_guid, value_hash, held_us, qos, retained, bus)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $touch = $pdo->prepare(
        'UPDATE bus_topic SET last_seen_at = ?, delta_count = delta_count + ?,
                is_leaf = 1, value_type_guid = ?
          WHERE topic_guid = ?'
    );

    $pdo->beginTransaction();
    try {
        /* Topics first, in the same transaction. A bridge declaring a path and
           posting its first delta in one call must not be able to land the
           delta without the topic row it hangs off. */
        apk_topics_declare($pdo, isset($body['topics']) ? $body['topics'] : array());
        $identity = apk_identity_inserter($pdo);

        $written = 0;
        $unchanged = 0;
        foreach ($incoming as $index => $delta) {
            if (!is_array($delta)) apk_fail(400, "deltas[$index] is not an object");

            $guid = apk_guid_require(isset($delta['guid']) ? $delta['guid'] : null, "deltas[$index].guid");

            if (!empty($delta['topic_guid'])) {
                $topic = apk_guid_require($delta['topic_guid'], "deltas[$index].topic_guid");
            } elseif (!empty($delta['topic'])) {
                $topic = apk_topic_by_path($pdo, $delta['topic']);
                if ($topic === null) {
                    apk_fail(409, "deltas[$index] names an undeclared topic", array(
                        'topic' => $delta['topic'],
                        'detail' => 'Send it in this call\'s `topics` array, or POST /bus/topics first.',
                    ));
                }
            } else {
                apk_fail(400, "deltas[$index] needs topic or topic_guid");
            }

            $value = array_key_exists('value', $delta) ? $delta['value'] : null;
            if (is_array($value)) $value = json_encode($value, JSON_UNESCAPED_SLASHES);
            $value = $value === null ? null : (string) $value;
            $hash = apk_hash32($value);

            $observed = !empty($delta['observed'])
                ? apk_sql_time($delta['observed'], "deltas[$index].observed")
                : apk_now();

            $previous->execute(array($topic));
            $prior = $previous->fetch();

            /* THE DIFF. An identical payload is not a change; it moves the
               topic's last_seen_at and nothing else. This is what keeps a
               one-second retained heartbeat from writing 86,400 rows a day. */
            if ($prior && $prior['value_hash'] === $hash) {
                $touch->execute(array($observed, 0, apk_value_type($value), $topic));
                $unchanged++;
                continue;
            }

            $prevValue = array_key_exists('from', $delta) ? $delta['from']
                       : ($prior ? $prior['value'] : null);

            /* held_us: how long the previous value HELD. NULL on a topic's
               first sight, where there is no previous value and a zero would
               be a lie the plots would draw. */
            $held = null;
            if (array_key_exists('held_us', $delta) && $delta['held_us'] !== null) {
                $held = (int) $delta['held_us'];
            } elseif ($prior) {
                $held = (int) round((apk_epoch_us($observed) - apk_epoch_us($prior['observed_at'])));
                if ($held < 0) $held = null;   // out-of-order arrival; do not invent a span
            }

            $trimmed = $value === null ? '' : trim($value);
            $isJson = ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '['));
            if ($isJson) { json_decode($trimmed); $isJson = (json_last_error() === JSON_ERROR_NONE); }

            $identity($guid, APK_TYPE_DELTA, $observed);
            $insert->execute(array(
                $guid, $session, $topic, $observed, $prevValue, $value,
                is_numeric($trimmed) ? (float) $trimmed : null,
                $isJson ? $trimmed : null,
                apk_value_type($value), $hash, $held,
                isset($delta['qos']) ? (int) $delta['qos'] : 0,
                !empty($delta['retained']) ? 1 : 0,
                isset($delta['bus']) ? substr((string) $delta['bus'], 0, 16) : 'local',
            ));
            $written += $insert->rowCount();
            $touch->execute(array($observed, $insert->rowCount(), apk_value_type($value), $topic));
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        apk_fail(409, 'the batch was refused and nothing was written',
                 array('driver' => $e->getMessage()));
    }

    apk_ok(array('written' => $written, 'unchanged' => $unchanged, 'sent' => count($incoming)));
}


/* An ISO-8601 instant as MariaDB DATETIME(6), in UTC. Rejects rather than
   coerces: strtotime() turns almost anything into a number, and a delta stamped
   with a silently misparsed time is worse than one refused. */
function apk_sql_time($text, $field) {
    $text = trim((string) $text);
    $stamp = strtotime($text);
    if ($stamp === false) apk_fail(400, "$field is not a time", array('value' => $text));
    $micro = '000000';
    if (preg_match('/\.(\d{1,6})/', $text, $match)) {
        $micro = str_pad($match[1], 6, '0');
    }
    return gmdate('Y-m-d H:i:s', $stamp) . '.' . $micro;
}

function apk_epoch_us($sqlTime) {
    $parts = explode('.', $sqlTime);
    $micro = isset($parts[1]) ? (int) str_pad(substr($parts[1], 0, 6), 6, '0') : 0;
    return strtotime($parts[0] . ' UTC') * 1000000 + $micro;
}

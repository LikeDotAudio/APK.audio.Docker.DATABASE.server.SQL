<?php
/**
 * GET  /bus/sessions                    — coverage: when was anything watching
 * POST /bus/sessions                    — open one (the bridge, on connect)
 * POST /bus/sessions/<guid>/heartbeat   — beat it (the bridge, while it lives)
 * POST /bus/sessions/<guid>/close       — close it (the bridge, on clean exit)
 *
 * WHY SESSIONS EXIST AT ALL: so that "no deltas" can be READ. A quiet bench and
 * an absent listener leave exactly the same empty range in bus_delta, and only
 * this table separates them. Never answer a "nothing changed" question without
 * first checking that a session covered the range.
 *
 * A session whose heartbeat stopped with no ended_at was KILLED rather than
 * closed, and the gap after it is "we were not watching" — never "the bench was
 * quiet". That distinction is the reason heartbeat is its own route: a bridge
 * that only wrote on exit could never report the crash case, which is the case
 * that matters.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

function apk_route_sessions($pdo, $config, $method, $tail) {
    if ($method === 'POST') {
        $parts = $tail === '' ? array() : explode('/', $tail);
        if (count($parts) === 2) {
            $guid = apk_guid_require($parts[0], 'session guid');
            if ($parts[1] === 'heartbeat') return apk_session_beat($pdo, $guid);
            if ($parts[1] === 'close')     return apk_session_close($pdo, $guid);
            apk_fail(404, 'no such session action', array('action' => $parts[1]));
        }
        if ($tail !== '') apk_fail(404, 'no such session route', array('tail' => $tail));
        return apk_session_open($pdo);
    }
    if ($method !== 'GET') apk_fail(405, 'GET or POST');

    $limit = apk_int('limit', 100, 1, 1000);
    $rows = $pdo->query(
        'SELECT session_guid, listener, vendor, broker_host, broker_port, bus,
                started_at, heartbeat_at, ended_at, end_reason
           FROM bus_session ORDER BY started_at DESC LIMIT ' . $limit
    )->fetchAll();

    $sessions = array();
    foreach ($rows as $row) {
        /* `state` is derived, not stored, because it is a statement about NOW
           and a stored one would be a lie the moment the listener died. */
        $state = 'closed';
        if ($row['ended_at'] === null) {
            $silent = time() - strtotime($row['heartbeat_at'] . ' UTC');
            $state = $silent > 120 ? 'lost' : 'live';
        }
        $sessions[] = array(
            'guid' => apk_guid_text($row['session_guid']),
            'listener' => $row['listener'],
            'vendor' => $row['vendor'],
            'broker' => $row['broker_host'] . ':' . (int) $row['broker_port'],
            'bus' => $row['bus'],
            'started' => apk_iso($row['started_at']),
            'heartbeat' => apk_iso($row['heartbeat_at']),
            'ended' => apk_iso($row['ended_at']),
            'end_reason' => $row['end_reason'],
            'state' => $state,
        );
    }
    apk_ok(array('sessions' => $sessions, 'count' => count($sessions), 'limit' => $limit));
}


function apk_session_open($pdo) {
    $body = apk_json_body();
    $guid = apk_guid_require(isset($body['guid']) ? $body['guid'] : null, 'guid');

    /* Recorded per session because the shell follows the bus's own retained
       config and can therefore move. A capture that does not say which broker
       it heard is a capture of an unknown room. */
    foreach (array('listener', 'broker_host') as $required) {
        if (empty($body[$required])) apk_fail(400, "$required is required");
    }

    $now = apk_now();
    $pdo->beginTransaction();
    try {
        $identity = apk_identity_inserter($pdo);
        $identity($guid, APK_TYPE_SESSION, $now);
        $insert = $pdo->prepare(
            'INSERT IGNORE INTO bus_session
                (session_guid, listener, vendor, broker_host, broker_port, bus,
                 started_at, heartbeat_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute(array(
            $guid,
            substr((string) $body['listener'], 0, 64),
            substr(isset($body['vendor']) ? (string) $body['vendor'] : 'mosquitto', 0, 16),
            substr((string) $body['broker_host'], 0, 255),
            isset($body['broker_port']) ? (int) $body['broker_port'] : 1883,
            substr(isset($body['bus']) ? (string) $body['bus'] : 'local', 0, 16),
            $now, $now,
        ));
        $opened = $insert->rowCount();
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        apk_fail(409, 'the session was refused', array('driver' => $e->getMessage()));
    }

    /* Re-opening an existing guid is not an error — a bridge that retries a
       timed-out open must not be told its own session is a conflict. */
    apk_ok(array('session' => apk_guid_text($guid), 'opened' => (bool) $opened,
                 'already_open' => !$opened, 'started' => apk_iso($now)));
}


function apk_session_beat($pdo, $guid) {
    $now = apk_now();
    /* Only while it is open. Beating a closed session would erase the record of
       when the listener actually stopped. */
    $update = $pdo->prepare(
        'UPDATE bus_session SET heartbeat_at = ? WHERE session_guid = ? AND ended_at IS NULL'
    );
    $update->execute(array($now, $guid));
    if (!$update->rowCount()) {
        apk_fail(409, 'no open session with that guid', array('session' => apk_guid_text($guid)));
    }
    apk_ok(array('session' => apk_guid_text($guid), 'heartbeat' => apk_iso($now)));
}


function apk_session_close($pdo, $guid) {
    $body = apk_json_body();
    $now = apk_now();
    $update = $pdo->prepare(
        'UPDATE bus_session SET ended_at = ?, end_reason = ?, heartbeat_at = ?
          WHERE session_guid = ? AND ended_at IS NULL'
    );
    $update->execute(array(
        $now,
        substr(isset($body['reason']) ? (string) $body['reason'] : 'closed', 0, 32),
        $now, $guid,
    ));
    if (!$update->rowCount()) {
        apk_fail(409, 'no open session with that guid', array('session' => apk_guid_text($guid)));
    }
    apk_ok(array('session' => apk_guid_text($guid), 'ended' => apk_iso($now)));
}

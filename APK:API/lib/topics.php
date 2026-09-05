<?php
/**
 * The topic tree: declare segments, resolve a path to its GUID.
 *
 * The bus is a tree and bus_topic stores it as one — one row per SEGMENT, with
 * parent_guid pointing up. `APK.audio/System/Protocols/ptp/offset_ns` is five
 * rows, four of them shared with every other ptp topic. That is what makes
 * "everything under Protocols/ptp" an indexed subtree range instead of a LIKE
 * scan over every distinct string.
 *
 * THE CALLER DECLARES ITS SEGMENTS; THIS FILE NEVER INVENTS ONE.
 * A writer posting deltas sends a `topics` array the first time it sees a path,
 * each entry carrying the GUID it minted for that segment and the parent it
 * hangs under. Minting here would put a second minter in the system, and the
 * three SQL mirrors are mirrors precisely because there is one.
 *
 * uq_topic_path is on path_hash, not on path: SQL Server stops at 900 bytes for
 * a clustered key and its NVARCHAR is two bytes per character, so a UNIQUE on
 * the full path would start refusing rows at ~450 characters. A fixed 32-byte
 * hash is the same constraint in all three mirrors.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

/* Upsert one batch of declared segments, parents first.
   Returns the number actually inserted. Re-declaring a segment is a no-op, not
   an error: a bridge that reconnects re-declares its whole tree, and that must
   be cheap rather than fatal. */
function apk_topics_declare($pdo, $declarations) {
    if (!is_array($declarations) || !$declarations) return 0;

    $insert = $pdo->prepare(
        'INSERT IGNORE INTO bus_topic
            (topic_guid, parent_guid, segment, path, path_hash, depth, is_leaf,
             first_seen_at, last_seen_at, delta_count)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
    );
    $identity = apk_identity_inserter($pdo);
    $now = apk_now();
    $inserted = 0;

    foreach ($declarations as $index => $node) {
        if (!is_array($node)) apk_fail(400, "topics[$index] is not an object");

        $guid = apk_guid_require(isset($node['guid']) ? $node['guid'] : null, "topics[$index].guid");
        $path = isset($node['path']) ? trim((string) $node['path'], '/') : '';
        if ($path === '') apk_fail(400, "topics[$index].path is empty");

        $segments = explode('/', $path);
        $segment = end($segments);
        $depth = count($segments) - 1;

        $parent = null;
        if (!empty($node['parent_guid'])) {
            $parent = apk_guid_require($node['parent_guid'], "topics[$index].parent_guid");
        }
        /* A path with a parent segment above it MUST name that parent. Without
           this the row inserts fine and the tree is quietly forested — the
           subtree query that is the whole point of the shape then misses it. */
        if ($depth > 0 && $parent === null) {
            apk_fail(400, "topics[$index].parent_guid is required for a nested path", array('path' => $path));
        }
        if ($depth === 0 && $parent !== null) {
            apk_fail(400, "topics[$index] is a root but names a parent", array('path' => $path));
        }

        /* bus_topic.topic_guid is a FK onto bus_identity.guid, so the identity
           row has to exist first or the insert dies on the constraint. */
        $identity($guid, APK_TYPE_TOPIC, $now);

        $insert->execute(array(
            $guid, $parent, $segment, $path, apk_hash32($path), $depth,
            !empty($node['is_leaf']) ? 1 : 0, $now, $now,
        ));
        $inserted += $insert->rowCount();
    }
    return $inserted;
}

/* Resolve a topic path to its packed GUID, or null when the capture has never
   seen it. Uses uq_topic_path, so this is one index hit rather than a scan. */
function apk_topic_by_path($pdo, $path) {
    $statement = $pdo->prepare('SELECT topic_guid FROM bus_topic WHERE path_hash = ? LIMIT 1');
    $statement->execute(array(apk_hash32(trim((string) $path, '/'))));
    $row = $statement->fetch();
    return $row ? $row['topic_guid'] : null;
}

/* DATETIME(6) as MariaDB wants it, in UTC. The capture is one timeline read
   across three mirrors and a local-time stamp would make it three. */
function apk_now() {
    $time = microtime(true);
    return gmdate('Y-m-d H:i:s', (int) $time) . '.' . sprintf('%06d', ($time - floor($time)) * 1e6);
}

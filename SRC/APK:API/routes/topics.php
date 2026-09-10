<?php
/**
 * GET  /bus/topics          — the topic tree, one level or one subtree
 * POST /bus/topics          — declare segments (the writer's first sight of a path)
 *
 * `?under=<path>` is the query the tree shape exists for. It resolves the
 * parent once through uq_topic_path and then reads children through
 * idx_topic_parent — an index range, not a LIKE scan over every distinct topic
 * string, which is what the old flat-string shape forced.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

function apk_route_topics($pdo, $config, $method, $tail) {
    if ($method === 'POST') {
        $body = apk_json_body();
        $declarations = isset($body['topics']) ? $body['topics'] : array();
        $pdo->beginTransaction();
        try {
            $inserted = apk_topics_declare($pdo, $declarations);
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            apk_fail(409, 'a topic declaration was refused', array('driver' => $e->getMessage()));
        }
        apk_ok(array('declared' => count($declarations), 'inserted' => $inserted));
    }

    if ($method !== 'GET') apk_fail(405, 'GET or POST');

    $limit = apk_int('limit', 500, 1, 5000);
    $under = isset($_GET['under']) ? trim($_GET['under'], '/') : '';

    if ($under !== '') {
        $parent = apk_topic_by_path($pdo, $under);
        if ($parent === null) {
            apk_fail(404, 'no such topic', array('path' => $under));
        }
        /* Direct children by default. `?deep=1` walks the whole subtree using
           the path prefix — still one index, because depth bounds it and the
           parent path is a literal prefix rather than a leading wildcard. */
        if (!empty($_GET['deep'])) {
            $statement = $pdo->prepare(
                'SELECT topic_guid, parent_guid, segment, path, depth, is_leaf,
                        first_seen_at, last_seen_at, delta_count
                   FROM bus_topic
                  WHERE path = ? OR path LIKE CONCAT(?, \'/%\')
                  ORDER BY path LIMIT ' . $limit
            );
            $statement->execute(array($under, $under));
        } else {
            $statement = $pdo->prepare(
                'SELECT topic_guid, parent_guid, segment, path, depth, is_leaf,
                        first_seen_at, last_seen_at, delta_count
                   FROM bus_topic WHERE parent_guid = ?
                  ORDER BY segment LIMIT ' . $limit
            );
            $statement->execute(array($parent));
        }
    } else {
        /* No `under`: the roots. Returning every topic here would hand a caller
           the whole tree by default on a table that only grows. */
        $statement = $pdo->prepare(
            'SELECT topic_guid, parent_guid, segment, path, depth, is_leaf,
                    first_seen_at, last_seen_at, delta_count
               FROM bus_topic WHERE parent_guid IS NULL
              ORDER BY segment LIMIT ' . $limit
        );
        $statement->execute();
    }

    $topics = array();
    foreach ($statement->fetchAll() as $row) {
        $topics[] = array(
            'guid' => apk_guid_text($row['topic_guid']),
            'parent' => apk_guid_text($row['parent_guid']),
            'segment' => $row['segment'],
            'path' => $row['path'],
            'depth' => (int) $row['depth'],
            'is_leaf' => (bool) $row['is_leaf'],
            'first_seen' => apk_iso($row['first_seen_at']),
            'last_seen' => apk_iso($row['last_seen_at']),
            'deltas' => (int) $row['delta_count'],
        );
    }

    apk_ok(array(
        'under' => $under === '' ? null : $under,
        'deep' => !empty($_GET['deep']),
        'topics' => $topics,
        'count' => count($topics),
        'limit' => $limit,
    ));
}

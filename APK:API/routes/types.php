<?php
/**
 * GET /bus/types — the type tree, flat, ordered by its materialised path.
 *
 * Small and bounded (ten seeded rows today), so it is returned whole rather
 * than paged. The path ordering IS the tree: a caller indents on `depth` and
 * needs no second query to nest it.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

function apk_route_types($pdo, $config, $method, $tail) {
    if ($method !== 'GET') apk_fail(405, 'GET only');

    $rows = $pdo->query(
        'SELECT type_guid, parent_guid, slug, name, depth, materialised_path
           FROM bus_type ORDER BY materialised_path'
    )->fetchAll();

    $types = array();
    foreach ($rows as $row) {
        $types[] = array(
            'guid' => apk_guid_text($row['type_guid']),
            'parent' => apk_guid_text($row['parent_guid']),
            'slug' => $row['slug'],
            'name' => $row['name'],
            'depth' => (int) $row['depth'],
            'path' => $row['materialised_path'],
        );
    }
    apk_ok(array('types' => $types, 'count' => count($types)));
}

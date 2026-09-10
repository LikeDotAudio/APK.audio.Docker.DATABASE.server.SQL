<?php
/**
 * bus_identity, and the well-known type GUIDs the capture is seeded with.
 *
 * bus_identity is the one place an unknown GUID found in a log, a bus payload
 * or somebody's screenshot can be resolved without trying each table in turn.
 * Every topic, session and delta key has a row here, and three foreign keys
 * enforce it — so an identity insert is not bookkeeping, it is the thing that
 * makes the row that follows legal.
 *
 * THE SEED GUIDS ARE FIXED LITERALS, ON PURPOSE.
 * These name the type tree, and the type tree must be identical in the MariaDB,
 * PostgreSQL and SQL Server mirrors or the same delta resolves to a different
 * type in each. A generated seed would differ per install, which is exactly the
 * failure the client-minted-GUID rule exists to prevent. They carry version
 * nibble 7 and the RFC 4122 variant so they are well-formed UUIDv7 values; the
 * leading timestamp is frozen because a seed has no observation time.
 *
 * Adding a type is additive: give it a new literal here and a row in the seed
 * below, and add the SAME literal to the other two mirrors. Never renumber one.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

define('APK_TYPE_ROOT',     apk_guid_pack('0190a000-0000-7000-8000-000000000000'));
define('APK_TYPE_VALUE',    apk_guid_pack('0190a000-0000-7000-8000-000000000001'));
define('APK_TYPE_NUMBER',   apk_guid_pack('0190a000-0000-7000-8000-000000000002'));
define('APK_TYPE_BOOLEAN',  apk_guid_pack('0190a000-0000-7000-8000-000000000003'));
define('APK_TYPE_JSON',     apk_guid_pack('0190a000-0000-7000-8000-000000000004'));
define('APK_TYPE_TEXT',     apk_guid_pack('0190a000-0000-7000-8000-000000000005'));
define('APK_TYPE_ENTITY',   apk_guid_pack('0190a000-0000-7000-8000-000000000010'));
define('APK_TYPE_TOPIC',    apk_guid_pack('0190a000-0000-7000-8000-000000000011'));
define('APK_TYPE_SESSION',  apk_guid_pack('0190a000-0000-7000-8000-000000000012'));
define('APK_TYPE_DELTA',    apk_guid_pack('0190a000-0000-7000-8000-000000000013'));

/* The tree, parent first — the FK onto itself means order is not optional.
   materialised_path is carried beside parent_guid so "every type under value/"
   is one indexed LIKE rather than a recursive CTE, which MySQL 5.7 on shared
   hosting does not have at all. */
function apk_type_seed_rows() {
    return array(
        array(APK_TYPE_ROOT,    null,             'root',    'Root',        0, 'root'),
        array(APK_TYPE_VALUE,   APK_TYPE_ROOT,    'value',   'Value',       1, 'root/value'),
        array(APK_TYPE_NUMBER,  APK_TYPE_VALUE,   'number',  'Number',      2, 'root/value/number'),
        array(APK_TYPE_BOOLEAN, APK_TYPE_VALUE,   'boolean', 'Boolean',     2, 'root/value/boolean'),
        array(APK_TYPE_JSON,    APK_TYPE_VALUE,   'json',    'JSON',        2, 'root/value/json'),
        array(APK_TYPE_TEXT,    APK_TYPE_VALUE,   'text',    'Text',        2, 'root/value/text'),
        array(APK_TYPE_ENTITY,  APK_TYPE_ROOT,    'entity',  'Entity',      1, 'root/entity'),
        array(APK_TYPE_TOPIC,   APK_TYPE_ENTITY,  'topic',   'Bus topic',   2, 'root/entity/topic'),
        array(APK_TYPE_SESSION, APK_TYPE_ENTITY,  'session', 'Bus session', 2, 'root/entity/session'),
        array(APK_TYPE_DELTA,   APK_TYPE_ENTITY,  'delta',   'Bus delta',   2, 'root/entity/delta'),
    );
}

function apk_types_seed($pdo) {
    $insert = $pdo->prepare(
        'INSERT IGNORE INTO bus_type
            (type_guid, parent_guid, slug, name, depth, materialised_path)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $seeded = 0;
    foreach (apk_type_seed_rows() as $row) {
        $insert->execute($row);
        $seeded += $insert->rowCount();
    }
    return $seeded;
}

/* One prepared statement reused across a whole batch. A delta batch inserts an
   identity per delta, and re-preparing that inside the loop is the difference
   between one round trip and one per row on a shared host. */
function apk_identity_inserter($pdo) {
    $statement = $pdo->prepare(
        'INSERT IGNORE INTO bus_identity (guid, type_guid, created_at) VALUES (?, ?, ?)'
    );
    return function ($guid, $typeGuid, $createdAt) use ($statement) {
        $statement->execute(array($guid, $typeGuid, $createdAt));
    };
}

/* Which leaf of the value branch a payload belongs to. NULL is never returned:
   an unparseable payload is text, and text is a type. */
function apk_value_type($value) {
    if ($value === null) return APK_TYPE_TEXT;
    $trimmed = trim((string) $value);
    if ($trimmed === '') return APK_TYPE_TEXT;
    if (is_numeric($trimmed)) return APK_TYPE_NUMBER;
    $lower = strtolower($trimmed);
    if ($lower === 'true' || $lower === 'false') return APK_TYPE_BOOLEAN;
    if (($trimmed[0] === '{' || $trimmed[0] === '[')) {
        json_decode($trimmed);
        if (json_last_error() === JSON_ERROR_NONE) return APK_TYPE_JSON;
    }
    return APK_TYPE_TEXT;
}

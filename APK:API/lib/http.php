<?php
/**
 * Request and response plumbing: CORS, the api_key gate, JSON in and out.
 *
 * Every file in lib/ refuses to run unless APK_API is defined. Apache serves a
 * real file before the front controller's rewrite (RewriteCond !-f), so without
 * this a request for /APK:API/lib/http.php would reach PHP directly. The
 * `Require all denied` in lib/.htaccess is the outer layer; this is the one
 * that survives a dotfile going missing in an upload.
 */
if (!defined('APK_API')) { http_response_code(404); exit; }

/* Bodies are capped here rather than trusted to post_max_size, because PHP
   DISCARDS an oversized body SILENTLY: php://input comes back empty and the
   route fails downstream with an anonymous 500 that says nothing about size.
   Measured on this host family by the oneScope tier — see its .user.ini. */
define('APK_MAX_BODY_BYTES', 32 * 1024 * 1024);

function apk_cors($config) {
    $origins = isset($config['cors_origins']) ? $config['cors_origins'] : array();
    $origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
    if ($origin !== '' && in_array($origin, $origins, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Headers: Content-Type, X-Api-Key');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/* The header, then the query string. The query fallback exists for one caller:
   an <img>/EventSource/fetch-no-headers case in the shell cannot set X-Api-Key.
   It is logged as a weaker path in the docs rather than pretended away. */
function apk_request_key() {
    if (!empty($_SERVER['HTTP_X_API_KEY'])) return $_SERVER['HTTP_X_API_KEY'];
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp($name, 'X-Api-Key') === 0) return $value;
        }
    }
    return isset($_GET['key']) ? $_GET['key'] : '';
}

function apk_require_key($config) {
    $expected = isset($config['api_key']) ? $config['api_key'] : '';
    if ($expected === '' || $expected === 'REPLACE_WITH_LONG_RANDOM_SECRET') {
        apk_fail(500, 'api_key is not configured on this host');
    }
    /* hash_equals, not ===, so a wrong key cannot be found one byte at a time. */
    if (!hash_equals($expected, (string) apk_request_key())) {
        apk_fail(401, 'bad or missing X-Api-Key');
    }
}

function apk_json_body() {
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        /* Empty when the body was over post_max_size, and empty when there was
           no body. CONTENT_LENGTH separates them, and the difference is the
           whole reason this function reports rather than returning array(). */
        $declared = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($declared > 0) {
            apk_fail(413, 'the request body was discarded before PHP saw it', array(
                'declared_bytes' => $declared,
                'post_max_size' => ini_get('post_max_size'),
                'detail' => 'Raise post_max_size in .user.ini, or post fewer deltas per batch.',
            ));
        }
        return array();
    }
    if (strlen($raw) > APK_MAX_BODY_BYTES) {
        apk_fail(413, 'body over the API cap', array('bytes' => strlen($raw)));
    }
    $decoded = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        apk_fail(400, 'body is not valid JSON', array('json_error' => json_last_error_msg()));
    }
    return is_array($decoded) ? $decoded : array();
}

function apk_send($status, $payload) {
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        http_response_code($status);
    }
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function apk_ok($payload) {
    apk_send(200, $payload);
    exit;
}

function apk_fail($status, $message, $extra = array()) {
    apk_send($status, array_merge(array('error' => $message), $extra));
    exit;
}

/* A bounded integer from the query string. Every list route is paged; an
   unbounded LIMIT on bus_delta is a table that grows forever being read into
   a 256M memory limit. */
function apk_int($name, $default, $min, $max) {
    if (!isset($_GET[$name]) || $_GET[$name] === '') return $default;
    $value = (int) $_GET[$name];
    if ($value < $min) return $min;
    if ($value > $max) return $max;
    return $value;
}

/* DATETIME(6) in, ISO-8601 out. The capture stores microseconds and a caller
   that formats with DateTime::ATOM would silently drop them. */
function apk_iso($value) {
    if ($value === null || $value === '') return null;
    return str_replace(' ', 'T', $value) . 'Z';
}

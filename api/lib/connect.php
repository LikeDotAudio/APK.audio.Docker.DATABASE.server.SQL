<?php
/**
 * The PDO connect for this stack's PHP tier, and the JSON reply helpers.
 *
 * WHAT THIS OWNS
 *   One `apk_db()` that reads the connection out of the ENVIRONMENT and one
 *   pair of `apk_json()` / `apk_error()` writers. Nothing routes here.
 *
 * CREDENTIALS COME FROM THE ENVIRONMENT, NEVER FROM A LITERAL. The three SCAN
 * endpoints each carried `$pass = 'GITHUB_SECRET_DB_PASSWORD'` inline, and
 * because nginx served those files as text the literal was readable over HTTP
 * by anyone who opened the URL. docker-compose.yml passes the real values in;
 * a missing variable is a 500 that says which one, not a silent fallback to a
 * guess that connects to the wrong database.
 *
 * THE DEFAULT HOST IS `mariadb`, THE COMPOSE SERVICE NAME — not `localhost`.
 * PHP and MariaDB are two containers here, so `localhost` is this container's
 * own loopback and there is nothing listening on it. On the cPanel tier they
 * are co-located and `localhost` is right; that is why the host is a variable.
 */
if (!defined('APK_SQL_API')) { http_response_code(404); exit; }

function apk_json($payload, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json');
    /* Cache-Control is nginx's, not ours — the `location` in front of this
       tier sets `no-store`, and a second header from here would leave the
       browser two conflicting ones to choose between. */
    echo json_encode($payload);
    exit;
}

function apk_error($message, $status = 500) {
    apk_json(array('status' => 'error', 'error' => $message), $status);
}

/** The database this tier reads. Also the allow-list for `tables.php`. */
function apk_db_name() {
    $name = getenv('SCAN_DB_NAME');
    return $name === false || $name === '' ? 'apkaudio' : $name;
}

function apk_db() {
    $host = getenv('SCAN_DB_HOST'); if ($host === false || $host === '') { $host = 'mariadb'; }
    $port = (int) (getenv('SCAN_DB_PORT') ?: 3306);
    $user = getenv('SCAN_DB_USER');
    $pass = getenv('SCAN_DB_PASS');
    if ($user === false || $user === '') { apk_error('SCAN_DB_USER is not set on the PHP tier'); }

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, apk_db_name());
    try {
        return new PDO($dsn, $user, $pass === false ? '' : $pass, array(
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ));
    } catch (PDOException $e) {
        /* The PDO message can carry the DSN and the user. This response is
           readable by anyone who can reach the portal, so report that the
           connect failed and not what it failed with. */
        apk_error('the database is not reachable from the PHP tier', 503);
    }
}

<?php
/**
 * The Database Browser's gate — db/query.php and db/tables.php over real HTTP
 * against a real MariaDB. Run by run.sh (beside this file) inside the built
 * storage-php image, with `php -S` serving /srv/apk-api on 127.0.0.1:8099.
 * query.php is the riskiest code in this repository: every refusal it promises
 * in its header is a row here.
 */
$base = 'http://127.0.0.1:8099';
$pass = 0; $fail = 0;

function call($method, $path, $body = null) {
    global $base;
    $opts = array('http' => array('method' => $method, 'ignore_errors' => true,
        'header' => "Content-Type: application/json\r\n",
        'content' => $body === null ? '' : json_encode($body)));
    $text = file_get_contents($base . $path, false, stream_context_create($opts));
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0], $m);
    return array((int) $m[1], json_decode($text, true));
}
function check($name, $ok, $detail = '') {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok   $name\n"; } else { $fail++; echo "  FAIL $name $detail\n"; }
}
function q($sql, $limit = null) {
    $body = array('sql' => $sql);
    if ($limit !== null) { $body['limit'] = $limit; }
    return call('POST', '/db/query.php', $body);
}

echo "query.php — what it refuses\n";
list($s) = call('GET', '/db/query.php');                     check('GET is 405', $s === 405, "got $s");
list($s) = call('POST', '/db/query.php', array('nosql' => 1)); check('no sql field is 400', $s === 400, "got $s");
list($s) = q('');                                              check('empty sql is 400', $s === 400, "got $s");
list($s, $b) = q('INSERT INTO t VALUES (100)');                check('INSERT is 400 by verb', $s === 400 && strpos($b['error'], 'read only') === 0, json_encode($b));
list($s) = q('UPDATE t SET id = 0');                           check('UPDATE is 400', $s === 400, "got $s");
list($s) = q('SET @a = 1');                                    check('SET is 400 (not a table write, still refused)', $s === 400, "got $s");
list($s) = q('GRANT ALL ON *.* TO x');                         check('GRANT is 400', $s === 400, "got $s");
list($s, $b) = q('SELECT 1; DROP TABLE t');                    check('a second statement is 400', $s === 400 && strpos($b['error'], 'one statement') === 0, json_encode($b));
list($s, $b) = q('SELECT * FROM t FOR UPDATE');                check('FOR UPDATE is 400', $s === 400 && strpos($b['error'], 'locking') !== false, json_encode($b));
list($s) = q('SELECT * FROM t FOR SHARE');                     check('FOR SHARE is 400', $s === 400, "got $s");
list($s) = q('SELECT * FROM t LOCK IN SHARE MODE');            check('LOCK IN SHARE MODE is 400', $s === 400, "got $s");
list($s, $b) = q('SELECT side_effect()');
check('a write hidden in a function is refused by the READ ONLY transaction', $s === 400 && strpos($b['error'], '1792') !== false, json_encode($b));
list(, $b) = q('SELECT COUNT(*) AS n FROM t');                 check('and nothing was written', $b['rows'][0]['n'] == 10, json_encode($b));
list($s) = q('SELECT * FROM mysql.user INTO OUTFILE "/tmp/x"');check('INTO OUTFILE is refused', $s === 400, "got $s");

echo "query.php — what it answers\n";
list($s, $b) = q('SELECT id FROM t ORDER BY id;');             check('one trailing semicolon is fine', $s === 200 && $b['rowCount'] === 10, json_encode($b));
list($s, $b) = q('SELECT id FROM t ORDER BY id', 3);
check('the reader truncates at limit', $s === 200 && $b['rowCount'] === 3 && $b['truncated'] === true, json_encode($b));
list(, $b) = q('SELECT id FROM t', 5000);                      check('under the limit is not truncated', $b['truncated'] === false);
list(, $b) = q('SELECT id FROM t', 99999);                     check('limit is clamped, not refused', $b['status'] === 'ok');
list($s, $b) = q('SELECT id, label FROM t WHERE 0');           check('an empty result still has its columns', $s === 200 && $b['columns'] === array('id', 'label'), json_encode($b));
list($s) = q('WITH x AS (SELECT 1 AS one) SELECT * FROM x');   check('WITH … SELECT is allowed', $s === 200, "got $s");
list($s) = q('SHOW TABLES');                                   check('SHOW is allowed', $s === 200, "got $s");
list($s) = q('EXPLAIN SELECT * FROM t');                       check('EXPLAIN is allowed', $s === 200, "got $s");
list($s, $b) = q('SELECT nope FROM t');                        check('an engine error is a 400 that says so', $s === 400 && isset($b['error']), json_encode($b));

echo "tables.php — the roster, and the named-view contract\n";
list($s, $b) = call('GET', '/db/tables.php');
$names = array_map(function ($t) { return $t['name']; }, $b['tables']);
check('lists tables and views', $s === 200 && in_array('t', $names) && in_array('v_t', $names), json_encode($names));
list($s, $b) = call('GET', '/db/tables.php?kind=view');
$names = array_map(function ($t) { return $t['name']; }, $b['tables']);
check('kind=view is only the views', $s === 200 && $names === array('v_t') && $b['kind'] === 'view', json_encode($b));
list($s, $b) = call('GET', '/db/tables.php?kind=table');
$names = array_map(function ($t) { return $t['name']; }, $b['tables']);
check('kind=table is only the tables', $s === 200 && $names === array('t'), json_encode($names));
list($s) = call('GET', '/db/tables.php?kind=everything');      check('any other kind is 400', $s === 400, "got $s");
list(, $b) = call('GET', '/db/tables.php?kind=view');
check('a view reports null size, not zero', $b['tables'][0]['bytes'] === null && $b['tables'][0]['rowEstimate'] === null, json_encode($b['tables'][0]));

echo "\n" . ($fail === 0 ? 'PASSED' : 'FAILED') . " ($pass passed, $fail failed)\n";
exit($fail === 0 ? 0 : 1);

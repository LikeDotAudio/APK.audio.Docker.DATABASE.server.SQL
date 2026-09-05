<?php
/**
 * Copy to config.php ON THE SERVER and fill in real values.
 *
 * config.php is gitignored and is NOT uploaded by deploy.py — it exists only on
 * the cPanel host. Keeping the sample committed is deliberate: deleting the
 * shape once already left /app-api/ on this host family created with no
 * config.php at all, and index.php requires it as its first statement, so every
 * route answered an empty HTTP 500 with nothing to read.
 */
return array(
    'db' => array(
        // On cPanel, PHP and MariaDB are co-located: use localhost, and there is
        // no remote-access whitelist to keep in step.
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'tandapho_apk_dot_audio',
        'user' => 'tandapho_apk-dot-audio',
        'pass' => 'REPLACE_WITH_DB_PASSWORD',
    ),

    // The shared secret every route except /health requires as `X-Api-Key`.
    // Generate with `openssl rand -hex 32`.
    //
    // ⚠️ THIS IS A DETERRENT, NOT AUTHENTICATION. It ships inside the browser
    // bundle, so anyone who views source can read it and can therefore POST
    // deltas as well as read them. That is the accepted posture for this tier;
    // do not describe the API as access-controlled anywhere.
    'api_key' => 'REPLACE_WITH_LONG_RANDOM_SECRET',

    // POST /install only. Deliberately separate from api_key for the reason
    // above: install runs DDL, and a key that ships in the JavaScript must not
    // be able to. This value exists only here, on the server.
    'install_key' => 'REPLACE_WITH_A_DIFFERENT_LONG_RANDOM_SECRET',

    // Browser origins allowed to call the API. The shell is same-origin with it,
    // so this is mostly defence in depth — and the reason a second origin needs
    // adding here rather than a wildcard going in.
    'cors_origins' => array('https://apk.audio'),
);

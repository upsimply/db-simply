<?php

/*
 * Copy this file to config.php and adjust it. Every key is optional: anything
 * left out falls back to the defaults in src/Config.php.
 */

return [
    /*
     * The database server every session connects to. A sign-on token only
     * ever supplies the user and password; where the connection goes is set
     * here and nowhere else.
     */
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        // 'socket' => '/run/mysqld/mysqld.sock',
        // One instance for many servers: a directory per sign-on, holding
        // the socket that session connects through. See the README.
        // 'target_dir' => '/run/tunnels/db/{target}',
        'timeout' => 5,
        'read_timeout' => 300,
        'ssl' => false,
        // 'ssl_ca' => '/etc/ssl/db/server-cert.pem',
        'ssl_verify' => true,
    ],

    // Never listed or opened, even when the signed-in user can see them.
    'hidden_databases' => ['information_schema', 'performance_schema', 'mysql', 'sys'],

    /*
     * Where sign-on tokens are dropped and how long one stays valid. The
     * directory must be writable by the PHP-FPM pool and nobody else.
     */
    'sso' => [
        'token_dir' => __DIR__.'/storage/sso-tokens',
        'token_ttl' => 60,
        // The panel page that issues a token bound to the browser:
        // sso.php?start sends the browser there with ?binding=<hash>.
        'issue_url' => null,
        // Once the panel binds every token, refuse any token that is not.
        'require_binding' => false,
    ],

    /*
     * Imports run while they upload. Where the part that has arrived and not
     * yet run is kept (writable by the pool and nobody else), the largest
     * file accepted (0 for any size; held against the SQL that arrives, not
     * only the size the browser names), the most that may wait on disk per
     * import, how many imports are held at once (0 for any number), the most
     * all of them together may have waiting on disk (0 for no ceiling), the
     * seconds an import nobody sends to or runs is kept, and the seconds
     * each request spends running statements before it reports progress.
     */
    'import' => [
        'dir' => __DIR__.'/storage/imports',
        'max_bytes' => 0,
        'window_bytes' => 268435456,
        'max_concurrent' => 8,
        'max_total_bytes' => 2147483648,
        'stale_seconds' => 1800,
        'budget' => 20,
    ],

    'session' => [
        'save_path' => __DIR__.'/storage/sessions',
        'name' => 'DbSimplySession',
        'secure' => true,
        // One session per account under /s/<slot>/; see the README.
        'slots' => false,
        'idle_timeout' => 1800,
        'lifetime' => 28800,
    ],

    /*
     * Shown on the signed-out page, so a user whose session ended knows where
     * to go to open a new one.
     */
    'panel_url' => null,

    'title' => 'upsimply database',

    'limits' => [
        // Rows per page when browsing a table.
        'page_size' => 50,
        // Bytes of a value shown in a grid cell before it is cut off.
        'cell_preview' => 1024,
        // Bytes of a single value shown when it is opened.
        'value_preview' => 1048576,
        // Rows a query in the SQL console returns at most.
        'query_rows' => 1000,
        // Tables estimated to hold more rows than this show the estimate
        // instead of being counted, unless a filter is applied.
        'exact_count' => 100000,
        // Requests one account may have running at once, by kind: the
        // page's own short ones, SQL console runs, exports, and the requests
        // that run an import's statements. One more is answered 429. 0 for
        // any number.
        'concurrent_requests' => 3,
        'concurrent_queries' => 2,
        'concurrent_exports' => 1,
        'concurrent_imports' => 1,
    ],

    // Where the lock files that count them are kept, a handful per account.
    // Writable by the PHP-FPM pool and nobody else.
    'lock_dir' => __DIR__.'/storage/locks',

    // Decode PHP-serialized values for display. They are read without
    // unserialize(), so classes are never instantiated.
    'decode_serialized' => true,

    /*
     * Prefix CSV values that a spreadsheet would run as a formula (=, +, -,
     * @) with a quote, for exports opened in Excel or Sheets. Numbers are
     * left alone. Off by default, so a CSV holds exactly what the database does.
     */
    'csv_escape_formulas' => false,
];

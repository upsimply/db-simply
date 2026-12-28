<?php

declare(strict_types=1);

use DbSimply\Session;

$config = require dirname(__DIR__).'/bootstrap.php';

db_simply_headers();

$session = Session::forRequest($config);

// The account's import is left alone: it belongs to the account, and somebody
// else signed in to it may be the one running it. One nobody drives any more
// is removed as stale.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $session->grant() !== null && $session->verifyCsrf($_POST['csrf'] ?? null)) {
    $session->signOut();
}

header('Location: ./');

<?php

declare(strict_types=1);

use DbSimply\AccountLimit;
use DbSimply\Catalog;
use DbSimply\Connection;
use DbSimply\Import;
use DbSimply\Session;
use DbSimply\UserError;

$config = require dirname(__DIR__).'/bootstrap.php';

db_simply_headers();
header('Content-Type: application/json; charset=utf-8');

/*
 * The import API, one action per request:
 *
 *   POST ?action=start   {"name", "size", "db"}   begin an import
 *   POST ?action=chunk&id=…&offset=…&sent=…[&last=1]
 *                                                 raw SQL: the next part, which
 *                                                 is stored and then run for a while
 *   POST ?action=run&id=…                         run what is waiting for a while
 *   POST ?action=skip&id=…                        step past a failed statement
 *   POST ?action=cancel&id=…                      stop and delete what is waiting
 *   GET  ?action=status&id=…
 *
 * The file is never stored whole: a part is deleted once it has been run
 * through, and the page holds back while much is waiting (see Import).
 *
 * Every POST carries the session's CSRF token in X-CSRF-Token. An import can
 * only be seen or driven by the session that started it.
 *
 * An account runs one chunk or run request at a time (limits.concurrent_imports):
 * another is answered 429 before anything of it is stored or run, and is
 * sent again as it is.
 */

$respond = static function (mixed $data, int $status = 200, ?int $retryAfter = null): never {
    http_response_code($status);

    if ($retryAfter !== null) {
        header('Retry-After: '.$retryAfter);
    }

    echo json_encode($status < 400 ? ['data' => $data] : ['error' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$session = Session::forRequest($config);
$grant = $session->grant();
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = (string) ($_GET['action'] ?? '');

try {
    if ($grant === null) {
        throw new UserError('Your session has ended. Open the database again from your control panel.', 401);
    }

    if ($grant['readonly']) {
        throw new UserError('This session is read-only.', 403);
    }

    if ($action !== 'status' && ($method !== 'POST' || ! $session->verifyCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null))) {
        throw new UserError('Your session token is out of date. Reload the page.', 419);
    }

    // The import is the session's own, and the database user's.
    $import = new Import(
        (string) $config->get('import.dir'),
        hash('sha256', session_id().'|'.$grant['user']),
        $config->int('import.max_bytes'),
        max(1048576, $config->int('import.window_bytes')),
        $config->int('import.max_concurrent'),
    );

    $session->release();

    // The requests that run statements keep a worker for the whole of their
    // budget, so an account has one of them at a time; the page sends them
    // one after another anyway, and waits out a refusal. The rest are short
    // and counted with the page's other requests.
    $running = in_array($action, ['chunk', 'run'], true);
    $limit = new AccountLimit((string) $config->get('lock_dir'));

    if (! $limit->acquire(
        $session->account($grant),
        $running ? AccountLimit::IMPORTS : AccountLimit::REQUESTS,
        $config->int($running ? 'limits.concurrent_imports' : 'limits.concurrent_requests'),
    )) {
        throw new UserError($running
            ? 'The database is still running another part of an import. Wait a moment and try again.'
            : 'The database is busy with your other requests. Wait a moment and try again.', 429, $running ? 2 : 1);
    }

    $driver = (new Connection($config))->driver($grant);

    if ($driver === \DbSimply\Client::PGSQL) {
        throw new UserError('Importing SQL files is not available on PostgreSQL yet. Use psql or pg_restore.', 400);
    }

    if ($driver === \DbSimply\Client::SQLITE) {
        throw new UserError('Importing SQL files is not available on SQLite.', 400);
    }

    $connect = static function () use ($config, $grant): array {
        $client = (new Connection($config))->open($grant);
        $hidden = $config->get('hidden_databases');

        return [$client, new Catalog($client, is_array($hidden) ? array_values(array_filter($hidden, is_string(...))) : [])];
    };

    switch ($action) {
        case 'start':
            $body = json_decode((string) file_get_contents('php://input'), true);

            if (! is_array($body)) {
                throw new UserError('Expected a JSON body.', 400);
            }

            [$client, $catalog] = $connect();
            $database = $catalog->database($body['db'] ?? null);
            $client->close();

            $respond($import->start($body['name'] ?? null, $body['size'] ?? null, $database));

        case 'chunk':
            // Stored first, then run for a while in the same request: the
            // part is kept whatever becomes of the connection.
            $state = $import->append(
                $_GET['id'] ?? null,
                $_GET['offset'] ?? null,
                (string) file_get_contents('php://input'),
                $_GET['sent'] ?? null,
                ($_GET['last'] ?? '') === '1',
            );

            set_time_limit(0);
            [$client] = $connect();

            $respond($import->run($state['id'], $client, (float) max(1, $config->int('import.budget'))));

        case 'run':
            set_time_limit(0);
            [$client] = $connect();

            $respond($import->run($_GET['id'] ?? null, $client, (float) max(1, $config->int('import.budget'))));

        case 'skip':
            $respond($import->skip($_GET['id'] ?? null));

        case 'cancel':
            $import->cancel($_GET['id'] ?? null);
            $respond(['cancelled' => true]);

        case 'status':
            $respond($import->status($_GET['id'] ?? null));

        default:
            throw new UserError('Unknown action.', 404);
    }
} catch (UserError $e) {
    $respond($e->getMessage(), $e->status, $e->retryAfter);
} catch (Throwable $e) {
    error_log('db-simply: import failed: '.$e);
    $respond('Something went wrong. The error has been logged.', 500);
}

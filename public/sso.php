<?php

declare(strict_types=1);

use DbSimply\AccountLimit;
use DbSimply\Connection;
use DbSimply\Session;
use DbSimply\SignOnThrottle;
use DbSimply\TokenStore;
use DbSimply\UserError;

$config = require dirname(__DIR__).'/bootstrap.php';

db_simply_headers();

$session = new Session($config);

/**
 * One sign-on in this many sweeps the directories for what was left behind.
 */
const DB_SIMPLY_SWEEP_ODDS = 20;

$fail = static function (string $message, int $status): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
};

// Another site's page may send the browser here, and may not ask for this
// from inside itself. Refused before it is counted as anything.
if (SignOnThrottle::isForeignSubrequest($_SERVER['HTTP_SEC_FETCH_SITE'] ?? null, $_SERVER['HTTP_SEC_FETCH_MODE'] ?? null)) {
    $fail('Open the database from your control panel.', 403);
}

// Sign-on bound to this browser starts here: a proof goes into a cookie, and
// the browser goes to the panel with its hash, to come back with a token that
// only this browser can spend. Anything else the panel's link asked for (which
// account, say) is passed along as it is.
if (isset($_GET['start'])) {
    $issueUrl = $config->get('sso.issue_url');

    if (! is_string($issueUrl) || $issueUrl === '') {
        $fail('Sign-on is not set up here. Open the database from your control panel.', 404);
    }

    $query = http_build_query([...array_diff_key($_GET, ['start' => true, 'binding' => true]), 'binding' => $session->startSignOn()]);

    header('Location: '.$issueUrl.(str_contains($issueUrl, '?') ? '&' : '?').$query);
    exit;
}

$tokens = new TokenStore((string) $config->get('sso.token_dir'), $config->int('sso.token_ttl'), (bool) $config->get('sso.require_binding'));

// An address that keeps presenting tokens that do not work is turned away
// before the token directory is read for it. Not a browser that holds a
// sign-on proof and brings a token: others behind the same address may be
// the ones who failed, and its own sign-on is still tried.
$throttle = SignOnThrottle::fromConfig($config);
$address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$wait = $throttle->retryAfter($address);

if ($wait !== null && ! ($session->signOnProof() !== null && TokenStore::isWellFormed($token)) && $session->grant() === null) {
    header('Retry-After: '.$wait);
    $fail('Too many sign-on attempts. Wait a few minutes, then open it again from your control panel.', 429);
}

try {
    $grant = $tokens->consume($token, $session->signOnProof());
} catch (UserError $e) {
    // A reload of the sign-on URL after it was spent lands the user back in
    // the session it already opened rather than on an error.
    if ($session->grant() !== null) {
        header('Location: ./');
        exit;
    }

    $throttle->hit($address);

    $fail($e->getMessage(), $e->status);
} finally {
    // Not on every request: each sweep reads a whole directory, which a
    // client with many addresses can make long.
    if (random_int(1, DB_SIMPLY_SWEEP_ODDS) === 1) {
        $tokens->prune();
        $throttle->prune();
        (new AccountLimit((string) $config->get('lock_dir')))->prune();
    }
}

// An instance that reaches each account through a socket of its own cannot
// use a token that names none.
if ((new Connection($config))->usesTargets() && $grant['target'] === null) {
    $fail('Invalid sign-on link.', 403);
}

// With a session per account, the session starts under the account's own
// path, and whatever another tab has open stays as it is.
$slot = (bool) $config->get('session.slots') ? Session::slotFor($grant) : null;

(new Session($config, $slot))->signIn($grant);

header('Location: ./'.($slot !== null ? 's/'.$slot.'/' : '').($grant['database'] !== null ? '?'.http_build_query(['db' => $grant['database']]) : ''));

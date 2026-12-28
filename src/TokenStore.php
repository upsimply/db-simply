<?php

declare(strict_types=1);

namespace DbSimply;

/**
 * One-time sign-on tokens.
 *
 * The control panel drops a file named after a random token into the token
 * directory, holding the credentials the session is allowed to use, and sends
 * the user to sso.php?token=<token>. The token is spent on first use and
 * expires after a short window either way, so a URL that leaks through
 * history or a referrer is worthless by the time anyone else holds it.
 *
 * The server the session connects to is never part of the token: it comes
 * from the configuration alone. Where the configuration keeps a socket per
 * sign-on (db.target_dir), the token names which one as "target", by an
 * identifier and never by a path, and says which driver speaks to it.
 *
 * A token can also be bound to the browser that asked for it. Sign-on then
 * starts here: sso.php?start gives the browser a random proof in a cookie
 * and sends it to the panel with the proof's hash, the panel writes that
 * hash into the token as "binding", and the token is spent only by a browser
 * holding the proof. Someone who sends another person a link issued to
 * themselves can then not sign that person into their own account.
 *
 * File contents (JSON):
 *   user      required  database user to sign in as
 *   password  optional  its password
 *   database  optional  database to open straight away
 *   label     optional  name shown in the header
 *   account   optional  the account's lasting name, where the user is made
 *                       anew for every sign-on: letters, digits, _ . and -
 *   readonly  optional  true to allow reading only
 *   binding   optional  the hash sso.php?start sent to the panel
 *   target    optional  the socket to connect through, where db.target_dir is set
 *   driver    optional  mysql or pgsql, for that target
 */
final class TokenStore
{
    public function __construct(
        private readonly string $directory,
        private readonly int $ttl,
        private readonly bool $requireBinding = false,
    ) {}

    /**
     * The binding a panel writes into a token for the given proof.
     */
    public static function binding(string $proof): string
    {
        return hash('sha256', $proof);
    }

    /**
     * Whether a string has the shape of a token, whatever becomes of it.
     */
    public static function isWellFormed(string $token): bool
    {
        return preg_match('/^[a-f0-9]{32,128}$/D', $token) === 1;
    }

    /**
     * Spend a token and return the session it grants.
     *
     * @param  ?string  $proof  the sign-on proof this browser holds, if any
     * @return array{user: string, password: ?string, database: ?string, label: string, readonly: bool, account: ?string, target: ?string, driver: ?string}
     */
    public function consume(string $token, ?string $proof = null): array
    {
        if (! self::isWellFormed($token)) {
            throw new UserError('Invalid sign-on link.', 403);
        }

        $file = $this->directory.'/'.$token;
        $claimed = $file.'.'.bin2hex(random_bytes(4)).'.claimed';

        // Renaming is atomic: of two requests racing for one token only one
        // can move the file, so a token cannot be spent twice.
        if (! @rename($file, $claimed)) {
            throw new UserError('This sign-on link is invalid or has already been used.', 403);
        }

        try {
            $age = time() - (int) filemtime($claimed);
            $payload = json_decode((string) file_get_contents($claimed), true);
        } finally {
            @unlink($claimed);
        }

        if ($age > $this->ttl) {
            throw new UserError('This sign-on link has expired.', 403);
        }

        if (! is_array($payload)) {
            throw new UserError('Invalid sign-on link.', 403);
        }

        $binding = $payload['binding'] ?? null;

        if ($binding === null && $this->requireBinding) {
            throw new UserError('This sign-on link was not issued to a browser. Open the database again from your control panel.', 403);
        }

        // Spent either way: a link meant for another browser is not tried twice.
        if ($binding !== null && (! is_string($binding) || $proof === null || ! hash_equals($binding, self::binding($proof)))) {
            throw new UserError('This sign-on link was issued to another browser. Open the database again from your control panel.', 403);
        }

        return self::validate($payload);
    }

    /**
     * Remove tokens nobody came back for.
     */
    public function prune(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            if (is_file($file) && time() - (int) filemtime($file) > $this->ttl) {
                @unlink($file);
            }
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @return array{user: string, password: ?string, database: ?string, label: string, readonly: bool, account: ?string, target: ?string, driver: ?string}
     */
    public static function validate(array $payload): array
    {
        $user = $payload['user'] ?? null;

        if (! is_string($user) || $user === '' || strlen($user) > 128) {
            throw new UserError('Invalid sign-on link.', 403);
        }

        $optional = static fn (string $key): ?string => isset($payload[$key]) && is_string($payload[$key]) && $payload[$key] !== ''
            ? $payload[$key]
            : null;

        $database = $optional('database');

        if ($database !== null && ! Identifier::isValid($database)) {
            $database = null;
        }

        // The account decides which session and which limits the sign-on
        // gets, so one that is not a name is refused, not dropped.
        $account = $payload['account'] ?? null;

        if ($account !== null && (! is_string($account) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $account) !== 1)) {
            throw new UserError('Invalid sign-on link.', 403);
        }

        return [
            'user' => $user,
            'password' => isset($payload['password']) && is_string($payload['password']) ? $payload['password'] : null,
            'database' => $database,
            'label' => mb_substr($optional('label') ?? $user, 0, 120),
            'readonly' => ($payload['readonly'] ?? false) === true,
            'account' => $account,
            // An identifier only: it is put into a path, so nothing that
            // could leave the directory it names is let through.
            'target' => ($target = $optional('target')) !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $target) === 1 ? $target : null,
            'driver' => in_array($optional('driver'), [Client::MYSQL, Client::PGSQL], true) ? $optional('driver') : null,
        ];
    }
}

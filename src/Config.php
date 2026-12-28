<?php

declare(strict_types=1);

namespace DbSimply;

/**
 * The application's configuration: the defaults below, overlaid with whatever
 * the environment and config.php set.
 */
final class Config
{
    /**
     * @param  array<string, mixed>  $values
     */
    public function __construct(private readonly array $values) {}

    /**
     * Load the configuration for the application in the given directory.
     *
     * Three layers, each overriding the one before: the defaults below, the
     * DB_SIMPLY_* environment (.env, with the real environment winning), and
     * config.php. Use whichever suits the deployment; most need only one.
     */
    public static function load(string $root): self
    {
        $values = self::merge(self::defaults($root), Env::overrides($root.'/.env'));

        $file = $root.'/config.php';
        $overrides = is_file($file) ? require $file : [];

        return new self(self::merge($values, is_array($overrides) ? $overrides : []));
    }

    /**
     * Build a config from an array, over the defaults. Used by the tests.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function fromArray(string $root, array $overrides): self
    {
        return new self(self::merge(self::defaults($root), $overrides));
    }

    /**
     * Read a value by dot-separated path.
     */
    public function get(string $path, mixed $default = null): mixed
    {
        $value = $this->values;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    public function int(string $path): int
    {
        return (int) $this->get($path);
    }

    /**
     * @return array<string, mixed>
     */
    private static function defaults(string $root): array
    {
        return [
            'db' => [
                // mysql (MariaDB and MySQL), pgsql (PostgreSQL) or sqlite.
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                // 0: the driver's own, 3306 or 5432.
                'port' => 0,
                // PostgreSQL: the database a session starts in when the
                // sign-on names none. Every connection is to one database.
                // SQLite: the path of the database file, the one every
                // session opens.
                'database' => null,
                'socket' => null,
                // A directory per sign-on, with {target} filled in from the
                // token: the session connects to the socket inside it, and
                // the token also says which driver to use. For one instance
                // in front of many servers, each reached through a socket
                // something else opens for the sign-on.
                'target_dir' => null,
                'timeout' => 5,
                'read_timeout' => 300,
                'ssl' => false,
                'ssl_ca' => null,
                'ssl_verify' => true,
            ],
            // Never listed or opened, even when the signed-in user can see them.
            'hidden_databases' => ['information_schema', 'performance_schema', 'mysql', 'sys'],
            'sso' => [
                'token_dir' => $root.'/storage/sso-tokens',
                'token_ttl' => 60,
                // Where sso.php?start sends the browser for a bound token.
                'issue_url' => null,
                // Refuse tokens that are not bound to a browser.
                'require_binding' => false,
                // Sign-on attempts that may fail from one address within the
                // window (seconds) before it is turned away; 0 for no limit.
                'max_attempts' => 20,
                'attempt_window' => 300,
                'throttle_dir' => $root.'/storage/throttle',
            ],
            'import' => [
                'dir' => $root.'/storage/imports',
                // The largest file accepted, and the most SQL taken from one
                // (a gzipped file arrives unpacked); 0 for any size. A file
                // is run while it uploads and never stored whole.
                'max_bytes' => 0,
                // The most that may wait on disk to be run, which is also
                // the largest single statement a file may hold.
                'window_bytes' => 268435456,
                // Imports held at once across every account; 0 for any number.
                'max_concurrent' => 8,
                // The most every import together may have waiting on disk;
                // 0 for no ceiling.
                'max_total_bytes' => 2147483648,
                // Seconds an import nobody has sent to or run is kept.
                'stale_seconds' => 1800,
                'budget' => 20,
            ],
            'session' => [
                'save_path' => $root.'/storage/sessions',
                'name' => 'DbSimplySession',
                'secure' => true,
                // Keep one session per account under /s/<slot>/, so two
                // accounts open in two tabs do not replace each other. The
                // web server has to strip the prefix; see the README.
                'slots' => false,
                'idle_timeout' => 1800,
                'lifetime' => 28800,
            ],
            // Lock files, a handful per account: what holds an account to
            // the requests it may have running at once (limits.concurrent_*).
            'lock_dir' => $root.'/storage/locks',
            'panel_url' => null,
            'title' => 'upsimply database',
            'limits' => [
                'page_size' => 50,
                'cell_preview' => 1024,
                'value_preview' => 1048576,
                'query_rows' => 1000,
                'exact_count' => 100000,
                // Requests one account may have running at once, by kind:
                // the page's own short ones, SQL console runs, exports, and
                // the requests that run an import's statements. One more is
                // answered 429. 0 for any number.
                'concurrent_requests' => 3,
                'concurrent_queries' => 2,
                'concurrent_exports' => 1,
                'concurrent_imports' => 1,
            ],
            'decode_serialized' => true,
            // Off: a CSV holds exactly what the database does.
            'csv_escape_formulas' => false,
        ];
    }

    /**
     * Recursively overlay associative arrays; lists and scalars are replaced.
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $base[$key] = is_array($value) && isset($base[$key]) && is_array($base[$key]) && ! array_is_list($value)
                ? self::merge($base[$key], $value)
                : $value;
        }

        return $base;
    }
}

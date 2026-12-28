<?php

declare(strict_types=1);

namespace DbSimply;

/**
 * Holds an account to so many requests at once.
 *
 * A request keeps a PHP worker for as long as it runs, and the pool is
 * shared by every account the instance serves: with nothing to hold it back,
 * one account's slow queries would take every worker and leave nobody else
 * one. Each kind of request has a few places per account; a request that
 * finds them all taken is refused at once, before it has done anything, and
 * may simply be sent again.
 *
 * A place is a lock file, and the lock is a file lock, so it goes with the
 * request however the request ends: no place is ever lost to a worker that
 * died. The files stay behind, a handful per account, and {@see prune()}
 * removes those no request has taken for a day. Where the lock directory
 * cannot be used, nothing is held back.
 */
final class AccountLimit
{
    /**
     * The kinds of request, each counted on its own: the short ones the page
     * makes all the time, the SQL console's statements, an export, and the
     * requests that run an import's statements.
     */
    public const string REQUESTS = 'request';

    public const string QUERIES = 'query';

    public const string EXPORTS = 'export';

    public const string IMPORTS = 'import';

    /**
     * How long a lock file nothing has taken is kept.
     */
    private const int KEEP_SECONDS = 86400;

    /**
     * @var list<resource>
     */
    private array $held = [];

    public function __construct(private readonly string $directory) {}

    /**
     * Take one of the account's places for a kind of request. False when
     * every one of them is taken. A limit of 0 holds nothing back.
     *
     * The account and the kind only ever reach a file name through a hash,
     * so nothing a session carries can name a path.
     */
    public function acquire(string $account, string $kind, int $limit): bool
    {
        if ($limit <= 0) {
            return true;
        }

        if (! is_dir($this->directory) && ! @mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            return true;
        }

        $name = substr(hash('sha256', $account."\n".$kind), 0, 32);

        for ($place = 0; $place < $limit; $place++) {
            $handle = $this->lock($this->directory.'/'.$name.'.'.$place);

            if ($handle === null) {
                return true;
            }

            if ($handle !== false) {
                $this->held[] = $handle;

                return true;
            }
        }

        return false;
    }

    /**
     * Give back every place this request took. The end of the request does
     * the same.
     */
    public function release(): void
    {
        foreach ($this->held as $handle) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $this->held = [];
    }

    /**
     * Remove the lock files of accounts that have not been here for a day,
     * so the directory does not grow with every account there ever was.
     */
    public function prune(?int $now = null): void
    {
        $now ??= time();

        foreach (glob($this->directory.'/*', GLOB_NOSORT) ?: [] as $file) {
            if (! is_file($file) || (int) @filemtime($file) >= $now - self::KEEP_SECONDS) {
                continue;
            }

            $handle = @fopen($file, 'r');

            if ($handle === false) {
                continue;
            }

            // Never from under a request that still holds it.
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                @unlink($file);
            }

            fclose($handle);
        }
    }

    /**
     * Lock one place's file: the open file, false when a request holds it,
     * or null when the file cannot be used at all.
     *
     * @return resource|false|null
     */
    private function lock(string $path)
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $handle = @fopen($path, 'c');

            if ($handle === false) {
                return null;
            }

            if (! flock($handle, LOCK_EX | LOCK_NB, $taken)) {
                fclose($handle);

                return $taken === 1 ? false : null;
            }

            // prune() may have removed the file between the open and the
            // lock. A lock on a file that is gone holds no place: the next
            // request would make the file anew and lock that.
            clearstatcache(true, $path);
            $opened = fstat($handle);
            $named = @stat($path);

            if ($opened !== false && $named !== false && $opened['ino'] === $named['ino']) {
                // The time it was last taken, which is what prune() reads.
                @touch($path);

                return $handle;
            }

            fclose($handle);
        }

        return null;
    }
}

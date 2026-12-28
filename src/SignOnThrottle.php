<?php

declare(strict_types=1);

namespace DbSimply;

/**
 * Holds back an address that keeps presenting sign-on tokens that do not work.
 *
 * A token is 256 random bits and good for a minute, so it is not guessed. This
 * is for what remains: a client that hammers sso.php is turned away before the
 * token directory is read for it, and its attempts stop filling the log.
 *
 * Only failures are counted, per address, in a file of its own: the times of
 * the recent ones. An IPv6 client is counted by its /64, which is what one
 * customer line is given. Nothing is recorded for a sign-on that works.
 *
 * A request another site makes from the user's browser, other than by
 * sending it here, is refused without being counted: a page full of images
 * that point at sso.php would otherwise lock its visitors out.
 */
final class SignOnThrottle
{
    /**
     * @param  int  $maxAttempts  failures allowed in the window; 0 switches the limiter off
     * @param  int  $window  seconds a failure is remembered for
     */
    public function __construct(
        private readonly string $dir,
        private readonly int $maxAttempts,
        private readonly int $window,
    ) {}

    public static function fromConfig(Config $config): self
    {
        return new self(
            (string) $config->get('sso.throttle_dir'),
            $config->int('sso.max_attempts'),
            max(1, $config->int('sso.attempt_window')),
        );
    }

    /**
     * Whether another site made the request from inside one of its pages (an
     * image, a frame's script, a fetch) and did not send the browser here.
     * Browsers say so in Sec-Fetch-Site and Sec-Fetch-Mode; a client that
     * sends neither is not held to this.
     */
    public static function isForeignSubrequest(mixed $site, mixed $mode): bool
    {
        return is_string($site) && strtolower(trim($site)) === 'cross-site'
            && ! (is_string($mode) && strtolower(trim($mode)) === 'navigate');
    }

    /**
     * Seconds until the address may try again, or null when it may now.
     */
    public function retryAfter(string $address, ?int $now = null): ?int
    {
        if ($this->maxAttempts <= 0) {
            return null;
        }

        $now ??= time();
        $recent = $this->recent($this->read($address), $now);

        if (count($recent) < $this->maxAttempts) {
            return null;
        }

        // Free again once the oldest failure still counted has aged out.
        return max(1, $recent[count($recent) - $this->maxAttempts] + $this->window - $now);
    }

    /**
     * Record a sign-on attempt that failed.
     */
    public function hit(string $address, ?int $now = null): void
    {
        if ($this->maxAttempts <= 0) {
            return;
        }

        $now ??= time();

        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            return;
        }

        $handle = @fopen($this->path($address), 'c+');

        if ($handle === false) {
            return;
        }

        try {
            flock($handle, LOCK_EX);

            $recent = $this->recent($this->parse((string) stream_get_contents($handle)), $now);
            $recent[] = $now;

            // No more than the limit is ever needed to decide.
            $recent = array_slice($recent, -$this->maxAttempts);

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, implode("\n", $recent));
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Remove the records of addresses that have not failed within the window.
     */
    public function prune(?int $now = null): void
    {
        $now ??= time();

        foreach (glob($this->dir.'/*', GLOB_NOSORT) ?: [] as $file) {
            if (is_file($file) && (int) @filemtime($file) < $now - $this->window) {
                @unlink($file);
            }
        }
    }

    /**
     * What an address is counted under: itself, or its /64 for IPv6. An IPv4
     * address written as IPv6 (::ffff:192.0.2.1), as a dual-stack socket
     * reports it, is that IPv4 address: its first 64 bits are the same for
     * every one of them.
     */
    public static function key(string $address): string
    {
        $packed = @inet_pton($address);

        if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $address = (string) inet_ntop(substr($packed, 12));
        } elseif ($packed !== false && strlen($packed) === 16) {
            $address = (string) inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
        }

        return hash('sha256', $address);
    }

    private function path(string $address): string
    {
        return $this->dir.'/'.self::key($address);
    }

    /**
     * @return list<int>
     */
    private function read(string $address): array
    {
        $contents = @file_get_contents($this->path($address));

        return $contents === false ? [] : $this->parse($contents);
    }

    /**
     * @return list<int>
     */
    private function parse(string $contents): array
    {
        return array_values(array_filter(array_map(intval(...), explode("\n", $contents))));
    }

    /**
     * @param  list<int>  $times
     * @return list<int>
     */
    private function recent(array $times, int $now): array
    {
        return array_values(array_filter($times, fn (int $time): bool => $time > $now - $this->window && $time <= $now));
    }
}

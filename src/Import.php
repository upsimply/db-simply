<?php

declare(strict_types=1);

namespace DbSimply;

use DbSimply\Sql\Analyzer;
use DbSimply\Sql\Splitter;
use DbSimply\Sql\Statement;
use mysqli_sql_exception;

/**
 * Runs an SQL file of any size while it uploads, holding only a window of it.
 *
 * The browser sends the file as plain SQL in parts (a gzipped file is
 * unpacked in the page), and each part is run as it arrives: a request
 * executes statements for a few seconds and records where it stopped -- the
 * byte offset, line and delimiter after the last statement that ran, which is
 * all the {@see Splitter} needs to carry on. Parts that have been run through
 * are deleted, so what sits on disk is what has been received and not yet
 * run, never the file: an unfinished statement, or statements the last slice
 * did not get to. The browser holds back while that backlog is large, and the
 * window has a ceiling, which is the largest single statement a file may
 * hold.
 *
 * Every request opens a fresh connection, which would lose what a dump sets
 * up for the session at its start (SET NAMES, FOREIGN_KEY_CHECKS = 0, USE …).
 * Those statements are recorded as they run and replayed before the next
 * slice, and each slice ends with a COMMIT, for dumps that switch autocommit
 * off.
 *
 * An import belongs to the account that started it, which has one at a time:
 * a new sign-on to the account finds it, or starts another in its place.
 * Signing out leaves it, since somebody else in the account may be the one
 * running it. Its state lives in a JSON file next to the parts,
 * in a directory the web server never serves. What every import together
 * may hold there has a ceiling too, and one nobody has sent to or run for a
 * while is removed.
 */
final class Import
{
    private const int READ_BYTES = 1024 * 1024;

    private const int MAX_REPLAY = 100;

    /**
     * @param  string  $owner  the account the import belongs to
     * @param  int  $maxBytes  the largest file accepted, and the most SQL taken from one; 0 for any size
     * @param  int  $windowBytes  the most that may wait on disk to be run
     * @param  int  $maxConcurrent  imports the instance holds at once, 0 for any number
     * @param  int  $maxTotalBytes  the most every import together may have waiting on disk, 0 for no ceiling
     * @param  int  $staleSeconds  how long an import nobody is driving is kept: the file is streamed from the page, so one whose page is gone cannot be carried on
     */
    public function __construct(
        private readonly string $directory,
        private readonly string $owner,
        private readonly int $maxBytes,
        private readonly int $windowBytes = 268435456,
        private readonly int $maxConcurrent = 0,
        private readonly int $maxTotalBytes = 0,
        private readonly int $staleSeconds = 1800,
    ) {}

    /**
     * The imports of one account, as the configuration sizes them.
     */
    public static function fromConfig(Config $config, string $owner): self
    {
        return new self(
            (string) $config->get('import.dir'),
            $owner,
            $config->int('import.max_bytes'),
            max(1048576, $config->int('import.window_bytes')),
            $config->int('import.max_concurrent'),
            $config->int('import.max_total_bytes'),
            max(60, $config->int('import.stale_seconds')),
        );
    }

    /**
     * Begin an import, in place of any the account still had.
     *
     * @return array<string, mixed>
     */
    public function start(mixed $name, mixed $size, string $database): array
    {
        $this->prune();

        $size = is_int($size) ? $size : (is_string($size) && ctype_digit($size) ? (int) $size : -1);

        if ($size <= 0) {
            throw new UserError('The file is empty.');
        }

        if ($this->maxBytes > 0 && $size > $this->maxBytes) {
            throw new UserError(sprintf('The file is larger than the %s this server accepts.', self::bytes($this->maxBytes)));
        }

        $name = is_string($name) ? mb_substr(basename($name), 0, 200) : 'import.sql';

        if (preg_match('/\.(sql|sql\.gz|gz)$/i', $name) !== 1) {
            throw new UserError('Choose an .sql or .sql.gz file.');
        }

        $others = $this->discard();

        if ($this->maxConcurrent > 0 && $others >= $this->maxConcurrent) {
            throw new UserError('Too many imports are running here right now. Try again in a few minutes.', 429);
        }

        $id = bin2hex(random_bytes(16));
        $state = [
            'id' => $id,
            'owner' => $this->owner,
            'name' => $name,
            'database' => $database,
            // The file as chosen, and how much of it the page has read: a
            // gzipped file is smaller than the SQL that arrives.
            'size' => $size,
            'sent' => 0,
            // SQL bytes received, and whether the page has said that is all.
            'received' => 0,
            'complete' => false,
            // The parts still on disk: [number, first byte, length].
            'parts' => [],
            'part' => 0,
            'state' => 'running',
            'offset' => 0,
            'line' => 1,
            'delimiter' => ';',
            'statements' => 0,
            'replay' => [],
            'error' => null,
            'skip' => null,
            'created' => time(),
        ];

        $this->save($state);

        return self::public($state);
    }

    /**
     * Take the next part of the file.
     *
     * A part is acknowledged by where it starts, so one sent again after a
     * request that failed on the way back is recognised and not stored twice.
     *
     * @param  mixed  $sent  bytes of the chosen file the page has read so far
     * @param  bool  $last  whether the file ends with this part
     * @return array<string, mixed>
     */
    public function append(mixed $id, mixed $offset, string $bytes, mixed $sent = null, bool $last = false): array
    {
        $lock = $this->lock($id, wait: true);

        try {
            $state = $this->load($id);

            if (! is_numeric($offset)) {
                throw new UserError('The upload got out of step. Start it again.', 409);
            }

            // The same part again, after an answer that never arrived: it
            // is here already, whatever has become of the import since.
            $repeated = $bytes !== ''
                ? (int) $offset + strlen($bytes) === $state['received']
                : $last && $state['complete'] && (int) $offset === $state['received'];

            if ($repeated) {
                return self::public($state);
            }

            if ($state['state'] === 'failed') {
                throw new UserError('The import has stopped at an error. Skip the statement or start again.', 409);
            }

            if ($state['state'] !== 'running' || $state['complete']) {
                throw new UserError('This file has been uploaded already.', 409);
            }

            if ((int) $offset !== $state['received']) {
                throw new UserError('The upload got out of step. Start it again.', 409);
            }

            if ($bytes === '' && ! $last) {
                throw new UserError('The upload sent nothing.', 400);
            }

            // The page unpacks a gzipped file before it sends it. One that
            // arrives packed came from a browser that cannot.
            if ($state['received'] === 0 && str_starts_with($bytes, "\x1f\x8b")) {
                throw new UserError('This browser cannot unpack a .gz file. Unpack it and upload the .sql file.', 415);
            }

            // The size the page declared at the start is its own word. What
            // counts is what arrives.
            if ($this->maxBytes > 0 && $state['received'] + strlen($bytes) > $this->maxBytes) {
                throw new UserError(sprintf('The file is larger than the %s this server accepts.', self::bytes($this->maxBytes)), 413);
            }

            if ($state['received'] + strlen($bytes) - $state['offset'] > $this->windowBytes) {
                throw new UserError(sprintf(
                    'A statement in this file is larger than the %s this server can hold at once, or the upload ran ahead of the import.',
                    self::bytes($this->windowBytes),
                ), 413);
            }

            if ($bytes !== '') {
                $number = $state['part'] + 1;
                $this->store($this->path($state['id'], 'part.'.$number), $bytes);

                $state['part'] = $number;
                $state['parts'][] = [$number, $state['received'], strlen($bytes)];
                $state['received'] += strlen($bytes);
            }

            if (is_numeric($sent)) {
                $state['sent'] = max($state['sent'], min((int) $sent, $state['size']));
            }

            if ($last) {
                $state['complete'] = true;
                $state['sent'] = $state['size'];
            }

            $this->save($state);

            return self::public($state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Execute what has been received for up to the given number of seconds.
     *
     * @return array<string, mixed>
     */
    public function run(mixed $id, Client $client, float $budget): array
    {
        $state = $this->load($id);

        if ($state['state'] !== 'running') {
            return self::public($state);
        }

        $lock = $this->lock($id, wait: false);

        // Another request is already running this import: report, don't race it.
        if ($lock === null) {
            return [...self::public($state), 'busy' => true];
        }

        try {
            $state = $this->load($id);

            if ($state['state'] !== 'running') {
                return self::public($state);
            }

            $state = $this->release($this->execute($state, $client, microtime(true) + $budget));
            $this->save($state);

            if ($state['state'] === 'done') {
                $this->remove($state['id']);
            }

            return self::public($state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Step past the statement that failed and carry on after it.
     *
     * @return array<string, mixed>
     */
    public function skip(mixed $id): array
    {
        $lock = $this->lock($id, wait: true);

        try {
            $state = $this->load($id);

            if ($state['state'] !== 'failed' || ! is_array($state['skip'])) {
                throw new UserError('There is no failed statement to skip.');
            }

            $state = $this->release([...$state, ...$state['skip'], 'state' => 'running', 'error' => null, 'skip' => null]);
            $this->save($state);

            return self::public($state);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function status(mixed $id): array
    {
        return self::public($this->load($id));
    }

    /**
     * Stop an import and delete what is waiting. A request that is running
     * it is waited for, so that what it saves at its end is removed too.
     */
    public function cancel(mixed $id): void
    {
        $lock = $this->lock($id, wait: true);

        try {
            $this->remove($this->load($id)['id']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Remove the account's imports, and say how many other accounts have.
     * One that a request is running right now is waited for, like a cancel.
     */
    public function discard(): int
    {
        $others = 0;

        foreach (glob($this->directory.'/*.json') ?: [] as $file) {
            $existing = json_decode((string) @file_get_contents($file), true);

            if (! is_array($existing) || ! hash_equals((string) ($existing['owner'] ?? ''), $this->owner)) {
                $others++;

                continue;
            }

            try {
                $this->cancel(basename($file, '.json'));
            } catch (UserError) {
                // Finished or cancelled by another request in the meantime.
            }
        }

        return $others;
    }

    /**
     * Remove imports nobody is driving any more: those whose state has not
     * been written for the stale time, which every part and every run does,
     * and files left without a state at all.
     */
    public function prune(?int $now = null): void
    {
        $now ??= time();
        $kept = [];

        foreach (glob($this->directory.'/*.json') ?: [] as $file) {
            if ($now - (int) @filemtime($file) > $this->staleSeconds) {
                $this->remove(basename($file, '.json'));
            } else {
                $kept[basename($file, '.json')] = true;
            }
        }

        foreach (glob($this->directory.'/*') ?: [] as $file) {
            if (! isset($kept[strstr(basename($file), '.', true)]) && $now - (int) @filemtime($file) > $this->staleSeconds) {
                @unlink($file);
            }
        }
    }

    /**
     * Run statements from where the import stands to the end of what has
     * been received, or until the deadline.
     *
     * A statement the received bytes end in the middle of is left for the
     * slice after the next part, unless the file is complete, when it is the
     * last one.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function execute(array $state, Client $client, float $deadline): array
    {
        $mysqli = $client->mysqli();

        try {
            $client->useDatabase($state['database']);

            foreach ($state['replay'] as $sql) {
                $this->statement($mysqli, $sql);
            }

            $splitter = new Splitter($state['delimiter'], $state['offset'], $state['line']);

            $ran = $state['statements'];

            foreach ($this->read($state) as $chunk) {
                // Out of time with more to read. Only once a statement has
                // run: a slice always gets somewhere, however little time it
                // was given and however many blocks a statement spans. And
                // asked before a block, not after it, so a slice that has
                // read to the end goes on to finish the file.
                if ($state['statements'] > $ran && microtime(true) >= $deadline) {
                    return $state;
                }

                $state = $this->apply($state, $mysqli, $splitter->feed($chunk), $deadline, $stopped);

                // Stopped at an error, or out of time with statements left.
                // The next slice splits the rest again from the position
                // recorded here.
                if ($stopped) {
                    return $state;
                }
            }

            if (! $state['complete']) {
                return $state;
            }

            $state = $this->apply($state, $mysqli, $splitter->finish(), $deadline, $stopped);

            // Only statements left unrun keep a complete file from being
            // done: the clock running out on the very last one does not.
            if ($stopped) {
                return $state;
            }

            return [...$state, 'state' => 'done', 'offset' => $state['received']];
        } finally {
            // For dumps that turned autocommit off: what ran in this slice stays.
            try {
                $mysqli->query('COMMIT');
            } catch (mysqli_sql_exception) {
                // Nothing to commit on a broken connection; the error is already reported.
            }
        }
    }

    /**
     * Run a batch of statements, recording the position after each.
     *
     * @param  array<string, mixed>  $state
     * @param  list<Statement>  $statements
     * @param  ?bool  $stopped  set when the batch ended early, at an error or out of time, with statements left unrun
     * @return array<string, mixed>
     */
    private function apply(array $state, \mysqli $mysqli, array $statements, float $deadline, ?bool &$stopped): array
    {
        $stopped = false;

        foreach ($statements as $index => $statement) {
            try {
                $this->statement($mysqli, $statement->sql);
            } catch (mysqli_sql_exception $e) {
                $stopped = true;

                return [
                    ...$state,
                    'state' => 'failed',
                    'error' => [
                        'line' => $statement->line,
                        'message' => $e->getMessage(),
                        'sql' => mb_strcut($statement->sql, 0, 500, 'UTF-8').(strlen($statement->sql) > 500 ? '…' : ''),
                    ],
                    'skip' => self::position($statement),
                ];
            }

            $state = [...$state, ...self::position($statement), 'statements' => $state['statements'] + 1];
            $state['replay'] = self::replay($state['replay'], $statement->sql);

            if (microtime(true) >= $deadline && $index < count($statements) - 1) {
                $stopped = true;

                return $state;
            }
        }

        return $state;
    }

    /**
     * The received bytes from the import's offset on, a block at a time.
     *
     * @param  array<string, mixed>  $state
     * @return \Generator<int, string>
     */
    private function read(array $state): \Generator
    {
        foreach ($state['parts'] as [$number, $start, $length]) {
            if ($start + $length <= $state['offset']) {
                continue;
            }

            $handle = @fopen($this->path($state['id'], 'part.'.$number), 'rb');

            if ($handle === false) {
                throw new UserError('The uploaded file is gone. Start the import again.', 410);
            }

            try {
                fseek($handle, max(0, $state['offset'] - $start));

                while (! feof($handle)) {
                    $chunk = fread($handle, self::READ_BYTES);

                    if ($chunk === false || $chunk === '') {
                        break;
                    }

                    yield $chunk;
                }
            } finally {
                fclose($handle);
            }
        }
    }

    /**
     * Delete the parts the import has run all the way through.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function release(array $state): array
    {
        $kept = [];

        foreach ($state['parts'] as [$number, $start, $length]) {
            if ($start + $length <= $state['offset']) {
                @unlink($this->path($state['id'], 'part.'.$number));
            } else {
                $kept[] = [$number, $start, $length];
            }
        }

        return [...$state, 'parts' => $kept];
    }

    /**
     * Write a part to disk, if every import together still has room for it.
     *
     * One part is weighed and written at a time across the instance, so
     * parts that arrive together cannot each find the same room free.
     */
    private function store(string $file, string $bytes): void
    {
        $budget = fopen($this->directory.'/.budget', 'c');

        if ($budget === false) {
            throw new UserError('The upload could not be stored.', 500);
        }

        try {
            flock($budget, LOCK_EX);

            if ($this->maxTotalBytes > 0 && $this->held() + strlen($bytes) > $this->maxTotalBytes) {
                throw new UserError('This server is holding as much of imports as it has room for right now. Try again in a few minutes.', 429, 5);
            }

            // Restricted before anything is written to it, not after.
            touch($file);
            chmod($file, 0600);

            if (file_put_contents($file, $bytes) !== strlen($bytes)) {
                @unlink($file);

                throw new UserError('The upload could not be stored. The server may be out of disk space.', 507);
            }
        } finally {
            flock($budget, LOCK_UN);
            fclose($budget);
        }
    }

    /**
     * Bytes every import together has waiting on disk.
     */
    private function held(): int
    {
        clearstatcache();

        return (int) array_sum(array_map(static fn (string $file): int => (int) @filesize($file), glob($this->directory.'/*.part.*', GLOB_NOSORT) ?: []));
    }

    /**
     * Take the import's lock, so two requests never work on it at once.
     *
     * @return resource|null  null when it is held and the caller will not wait
     */
    private function lock(mixed $id, bool $wait)
    {
        $state = $this->load($id);
        $lock = fopen($this->path($state['id'], 'lock'), 'c');

        if ($lock === false) {
            throw new UserError('The import could not be locked.', 500);
        }

        if (! flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return null;
        }

        return $lock;
    }

    private function statement(\mysqli $mysqli, string $sql): void
    {
        $mysqli->real_query($sql);

        do {
            $result = $mysqli->store_result();

            if ($result !== false) {
                $result->free();
            }
        } while ($mysqli->more_results() && $mysqli->next_result());
    }

    /**
     * @return array{offset: int, line: int, delimiter: string}
     */
    private static function position(Statement $statement): array
    {
        return ['offset' => $statement->endOffset, 'line' => $statement->endLine, 'delimiter' => $statement->delimiter];
    }

    /**
     * Add a statement to the replay list if it sets up the session.
     *
     * @param  list<string>  $replay
     * @return list<string>
     */
    private static function replay(array $replay, string $sql): array
    {
        if (strlen($sql) > 2000 || ! in_array(Analyzer::analyze($sql)['keyword'], ['SET', 'USE'], true)) {
            return $replay;
        }

        $replay = array_values(array_filter($replay, static fn (string $previous): bool => $previous !== $sql));
        $replay[] = $sql;

        return array_slice($replay, -self::MAX_REPLAY);
    }

    /**
     * @return array<string, mixed>
     */
    private function load(mixed $id): array
    {
        if (! is_string($id) || preg_match('/^[a-f0-9]{32}$/', $id) !== 1) {
            throw new UserError('Unknown import.', 404);
        }

        $state = json_decode((string) @file_get_contents($this->path($id, 'json')), true);

        if (! is_array($state) || ! hash_equals((string) ($state['owner'] ?? ''), $this->owner)) {
            throw new UserError('Unknown import.', 404);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function save(array $state): void
    {
        $file = $this->path($state['id'], 'json');
        $temporary = $file.'.'.bin2hex(random_bytes(4));

        // Restricted before anything is written to it, not after.
        touch($temporary);
        chmod($temporary, 0600);
        file_put_contents($temporary, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        rename($temporary, $file);
    }

    private function remove(string $id): void
    {
        foreach (glob($this->directory.'/'.$id.'.*') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function path(string $id, string $extension): string
    {
        return $this->directory.'/'.$id.'.'.$extension;
    }

    /**
     * What the browser is told: everything but the owner, the replay list
     * and the parts, plus how much is waiting to be run.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private static function public(array $state): array
    {
        return array_diff_key($state, ['owner' => true, 'replay' => true, 'skip' => true, 'parts' => true, 'part' => true]) + [
            'canSkip' => is_array($state['skip'] ?? null),
            'backlog' => max(0, $state['received'] - $state['offset']),
        ];
    }

    private static function bytes(int $size): string
    {
        return $size >= 1073741824 ? round($size / 1073741824, 1).' GB' : round($size / 1048576).' MB';
    }
}

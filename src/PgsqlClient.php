<?php

declare(strict_types=1);

namespace DbSimply;

use Closure;
use PgSql\Connection as PgConnection;
use PgSql\Result;

/**
 * A connection to PostgreSQL.
 *
 * A PostgreSQL connection is to one database, and a statement cannot reach
 * into another: moving to another database is a new connection, made with
 * the same credentials by the closure {@see Connection} hands over. Tables
 * are those of the database's current schema (`public`, unless the role's
 * search_path says otherwise), which is where applications keep theirs.
 *
 * A read-only session's statements each run in a transaction of their own
 * that the server holds to reading, whatever the statement sets: see
 * {@see self::guarded()}.
 *
 * The role signed in as may be a login of its own that takes the account's
 * role as it connects (ALTER ROLE … SET role). The server counts a session
 * as its login's, so what is done to the client's own sessions is done as
 * the login: see {@see self::asLogin()}.
 */
final class PgsqlClient extends Client
{
    private const string COPY_REFUSED = 'COPY to or from the client (STDIN, STDOUT) is not available here. Export a table or a query as CSV instead.';

    /**
     * Seconds the server is given past its own statement timeout to say so,
     * before the wait for an answer is given up from this side.
     */
    private const int ANSWER_GRACE = 5;

    /**
     * The statements that open, end or mark a transaction.
     */
    private const array TRANSACTION_KEYWORDS = ['BEGIN', 'START', 'COMMIT', 'END', 'ROLLBACK', 'ABORT', 'SAVEPOINT', 'RELEASE', 'PREPARE'];

    private ?string $version = null;

    private ?string $schema = null;

    private int $affected = 0;

    private ?string $insertId = null;

    /**
     * Whether the connection was given up on, and closed: the next statement
     * opens another.
     */
    private bool $dropped = false;

    /**
     * Whether a read-only session's transaction is open around what runs.
     */
    private bool $guarding = false;

    /**
     * Connections that could not be ended on the server, held so that PHP
     * does not close them (and wait on them) before the answer is out.
     *
     * @var list<PgConnection>
     */
    private static array $abandoned = [];

    /**
     * @param  Closure(string): PgConnection  $connect  opens a connection to the named database
     * @param  int  $readTimeout  seconds a statement may take, which the connection has as its statement_timeout too
     * @param  bool  $readOnly  whether the session may only read
     */
    public function __construct(
        private PgConnection $connection,
        private string $database,
        private readonly Closure $connect,
        private readonly int $readTimeout = 300,
        private readonly bool $readOnly = false,
    ) {}

    public function driver(): string
    {
        return self::PGSQL;
    }

    /**
     * The connection in use. One that was given up on is replaced here, with
     * the same credentials and session settings.
     */
    public function connection(): PgConnection
    {
        if ($this->dropped) {
            $this->connection = ($this->connect)($this->database);
            $this->dropped = false;
        }

        return $this->connection;
    }

    public function database(): string
    {
        return $this->database;
    }

    /**
     * The schema tables are listed from and qualified by.
     */
    public function schema(): string
    {
        return $this->schema ??= (string) ($this->value('SELECT current_schema()') ?? 'public');
    }

    /**
     * Run one statement and return its result, or fail with the server's own message.
     */
    public function run(string $sql): Result
    {
        if (! $this->readOnly) {
            return $this->send($sql);
        }

        // The transaction around a statement is the client's to open and
        // end, never the statement's.
        if (in_array(Sql\Analyzer::words($sql)[0][0] ?? '', self::TRANSACTION_KEYWORDS, true)) {
            throw new UserError('This session is read-only: it cannot open or end a transaction.', 403);
        }

        return $this->guarded(fn (): Result => $this->send($sql, alone: true));
    }

    /**
     * Run the callback's statements inside one read-only transaction, which
     * is rolled back after them.
     *
     * A session setting (default_transaction_read_only) is only a default:
     * a statement can switch it off, with SET or set_config(), and write in
     * the next one. A transaction that began read-only cannot be switched
     * once it has run a query, so one is run before anything else, and no
     * statement leaves the transaction: each is sent as a single command,
     * and none that would end it is sent at all.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function guarded(Closure $callback): mixed
    {
        if ($this->guarding) {
            return $callback();
        }

        $this->send('BEGIN READ ONLY; SELECT 1');
        $this->guarding = true;

        try {
            return $callback();
        } finally {
            $this->guarding = false;

            // A connection that was given up on took its transaction along.
            if (! $this->dropped) {
                @pg_query($this->connection, 'ROLLBACK');
            }
        }
    }

    /**
     * Send one statement and wait for its result.
     *
     * @param  bool  $alone  send it as a single command, which the server then refuses to take two of
     */
    private function send(string $sql, bool $alone = false): Result
    {
        if (Sql\Analyzer::copiesThroughClient($sql)) {
            throw new UserError(self::COPY_REFUSED);
        }

        // Never on a new connection, which would not be in the transaction.
        if ($this->guarding && $this->dropped) {
            throw new UserError('The connection to the database server was lost.', 503);
        }

        $connection = $this->connection();

        if (! ($alone ? pg_send_query_params($connection, $sql, []) : pg_send_query($connection, $sql))) {
            throw new UserError(pg_last_error($connection) ?: 'The query could not be sent.');
        }

        // The server ends a statement at its statement_timeout, which is
        // the same number of seconds, and says so. The wait here is for a
        // server that says nothing at all.
        $deadline = microtime(true) + max(1, $this->readTimeout) + self::ANSWER_GRACE;
        $result = false;

        // Every result is taken, not only the first, so the connection is
        // ready for the next statement whatever was sent.
        while (true) {
            if (! $this->await($connection, $deadline)) {
                $this->drop();

                throw new UserError('The database server did not answer in time. The statement may still be running there.', 504);
            }

            $next = pg_get_result($connection);

            if ($next === false) {
                break;
            }

            // A COPY to or from the client that the check above did not
            // recognise. libpq hands back this same result for as long as
            // the copy is open, so asking again would never end, and
            // nothing here could feed or read the copy. The session is
            // ended on the server, and the copy with it.
            if (in_array(pg_result_status($next), [PGSQL_COPY_IN, PGSQL_COPY_OUT], true)) {
                $this->drop(true);

                throw new UserError(self::COPY_REFUSED);
            }

            $result = $result === false ? $next : $result;
        }

        if ($result === false) {
            throw new UserError('The server returned no result.');
        }

        $status = pg_result_status($result);

        if ($status === PGSQL_FATAL_ERROR || $status === PGSQL_BAD_RESPONSE || $status === PGSQL_NONFATAL_ERROR) {
            $message = (string) (pg_result_error_field($result, PGSQL_DIAG_MESSAGE_PRIMARY) ?: pg_result_error($result));
            $detail = pg_result_error_field($result, PGSQL_DIAG_MESSAGE_DETAIL);

            throw new UserError(trim($message.(is_string($detail) && $detail !== '' ? ' '.$detail : '')));
        }

        return $result;
    }

    /**
     * Wait until the server has answered, so that reading the result does
     * not block, or until the deadline. False when the deadline passed with
     * the server still silent.
     *
     * pg_get_result waits for as long as the server takes, and a worker
     * that waits on a server that never answers is lost to every account.
     */
    private function await(PgConnection $connection, float $deadline): bool
    {
        $socket = null;

        while (pg_connection_busy($connection)) {
            // A connection that broke has nothing more to wait for: reading
            // the result reports it.
            if (pg_connection_status($connection) !== PGSQL_CONNECTION_OK) {
                return true;
            }

            $remaining = $deadline - microtime(true);

            if ($remaining <= 0) {
                return false;
            }

            $socket ??= pg_socket($connection);

            // Without the socket there is nothing to wait on but the result.
            if (! is_resource($socket)) {
                return true;
            }

            $read = [$socket];
            $write = null;
            $except = null;
            // A second at most, then the connection is asked again: the
            // wait must end at the deadline whatever the socket reports.
            $wait = min(1.0, $remaining);

            if (@stream_select($read, $write, $except, (int) $wait, (int) (($wait - (int) $wait) * 1e6)) === false) {
                usleep(50000);
            }
        }

        return true;
    }

    /**
     * Give up on the connection, and let the next statement open another.
     *
     * Closing alone would wait: PHP reads every result that is left before
     * it closes (pg_close and pg_cancel_query both do), which a server that
     * is still working has not sent yet, and which never ends while a COPY
     * is open. So the session is ended on the server first, from a second
     * connection with the same credentials, which a role may do to its own
     * sessions. The server rolls back whatever transaction it was in, and
     * the close then finds a connection with nothing left to read.
     *
     * When the server cannot be reached to end the session, the connection
     * is kept open and aside for the rest of the request instead of closed,
     * so the answer still goes out.
     */
    private function drop(bool $copying = false): void
    {
        if ($this->dropped) {
            return;
        }

        $connection = $this->connection;
        $this->dropped = true;
        $this->schema = null;

        if (! $this->endOnServer($connection)) {
            self::$abandoned[] = $connection;

            return;
        }

        // An open COPY is left by its own call: it reads up to the end the
        // server has just put to the session.
        if ($copying) {
            @pg_end_copy($connection);
        }

        @pg_close($connection);
    }

    /**
     * End the connection's session on the server. False when that could not
     * be done.
     */
    private function endOnServer(PgConnection $connection): bool
    {
        try {
            $other = ($this->connect)($this->database);
            // A session is its login's to end, not the role the login took.
            @pg_query($other, 'SET ROLE NONE');
            $ended = @pg_query_params($other, 'SELECT pg_terminate_backend($1)', [pg_get_pid($connection)]);
            $done = $ended !== false && pg_fetch_result($ended, 0, 0) === 't';
            pg_close($other);

            return $done;
        } catch (\Throwable) {
            return false;
        }
    }

    public function statement(string $sql): int
    {
        $result = $this->run($sql);
        $this->affected = max(0, pg_affected_rows($result));

        return $this->affected;
    }

    /**
     * PostgreSQL has no connection-wide "last insert id"; an INSERT that
     * wants one asks for it with RETURNING and records it here.
     */
    public function insertId(): ?string
    {
        return $this->insertId;
    }

    /**
     * Run an INSERT … RETURNING of one column, and keep the value it returned.
     */
    public function insertReturning(string $sql): ?string
    {
        $result = $this->run($sql);
        $value = pg_num_rows($result) > 0 ? pg_fetch_result($result, 0, 0) : null;

        return $this->insertId = $value === false || $value === null ? null : (string) $value;
    }

    public function quote(?string $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        $quoted = pg_escape_literal($this->connection(), $value);

        if ($quoted === false) {
            throw new UserError('That value cannot be used in a query.');
        }

        return $quoted;
    }

    public function identifier(string $name): string
    {
        if (! Identifier::isValid($name)) {
            throw new UserError('Invalid name.');
        }

        return '"'.str_replace('"', '""', $name).'"';
    }

    public function qualified(string $database, string $name): string
    {
        if ($database !== $this->database) {
            $this->useDatabase($database);
        }

        return $this->identifier($this->schema()).'.'.$this->identifier($name);
    }

    public function useDatabase(string $database): void
    {
        if ($database === $this->database) {
            return;
        }

        $connection = ($this->connect)($database);

        if (! $this->dropped) {
            pg_close($this->connection);
        }

        $this->connection = $connection;
        $this->dropped = false;
        $this->database = $database;
        $this->schema = null;
    }

    public function version(): string
    {
        return $this->version ??= (string) ($this->value('SHOW server_version') ?? '');
    }

    public function asText(string $quotedColumn): string
    {
        return $quotedColumn.'::text';
    }

    /**
     * ILIKE: PostgreSQL compares text case-sensitively, unlike the usual
     * MariaDB and MySQL collations a search box is expected to behave like.
     */
    public function likeOperator(bool $negated = false): string
    {
        return $negated ? 'NOT ILIKE' : 'ILIKE';
    }

    public function previewExpression(string $quotedColumn, int $length, string $dataType): string
    {
        // bytea is cut as bytes and comes back in its hex text form; every
        // other type is cut as its text.
        return $dataType === 'bytea'
            ? sprintf('substring(%s from 1 for %d)', $quotedColumn, $length)
            : sprintf('left(%s::text, %d)', $quotedColumn, $length);
    }

    public function lengthExpression(string $quotedColumn, string $dataType): string
    {
        return $dataType === 'bytea'
            ? sprintf('octet_length(%s)', $quotedColumn)
            : sprintf('octet_length(%s::text)', $quotedColumn);
    }

    /**
     * Nothing: PostgreSQL has no LIMIT on UPDATE or DELETE. The row key's
     * condition matches one row at most on its own.
     */
    public function limitOne(): string
    {
        return '';
    }

    public function insertDefaults(string $qualifiedTable): string
    {
        return sprintf('INSERT INTO %s DEFAULT VALUES', $qualifiedTable);
    }

    /**
     * Stream a SELECT through a cursor, a batch of rows at a time.
     *
     * pg_query holds a whole result in memory, which a table export cannot
     * afford; a cursor hands the rows over in batches instead. A cursor
     * lives in a transaction, so one is opened unless the session is in one.
     */
    public function split(string $sql): array
    {
        return Sql\PgsqlSplitter::split($sql);
    }

    /**
     * Whether a statement can be read through a cursor: a cursor takes a
     * SELECT or VALUES (TABLE is a SELECT), and nothing that writes.
     */
    public static function isCursorable(string $sql): bool
    {
        $analysis = Sql\Analyzer::analyze($sql);

        return $analysis['readOnly'] && in_array($analysis['keyword'], ['SELECT', 'VALUES', 'TABLE'], true);
    }

    public function stream(string $sql, Closure $columns, Closure $row): void
    {
        // SHOW, EXPLAIN and the like cannot be a cursor's query; their
        // results are small, so they are read whole.
        if (! self::isCursorable($sql)) {
            $result = $this->run($sql);
            $names = [];

            for ($i = 0, $count = pg_num_fields($result); $i < $count; $i++) {
                $names[] = (string) pg_field_name($result, $i);
            }

            if ($names === []) {
                throw new UserError('That statement returns no rows to export.');
            }

            $columns($names);

            while (($values = pg_fetch_row($result)) !== false) {
                $row(array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $values));
            }

            pg_free_result($result);

            return;
        }

        $this->withCursor($sql, function (string $cursor) use ($columns, $row): void {
            $first = true;

            do {
                $result = $this->run(sprintf('FETCH FORWARD 1000 FROM %s', $cursor));

                if ($first) {
                    $names = [];

                    for ($i = 0, $count = pg_num_fields($result); $i < $count; $i++) {
                        $names[] = (string) pg_field_name($result, $i);
                    }

                    $columns($names);
                    $first = false;
                }

                $fetched = 0;

                while (($values = pg_fetch_row($result)) !== false) {
                    $row(array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $values));
                    $fetched++;
                }

                pg_free_result($result);
            } while ($fetched === 1000);
        });
    }

    /**
     * Declare a cursor for a SELECT, hand its name to the callback, and close it.
     *
     * @template T
     *
     * @param  Closure(string): T  $callback
     * @return T
     */
    public function withCursor(string $sql, Closure $callback): mixed
    {
        // A read-only session's cursor lives in its read-only transaction.
        if ($this->readOnly && ! $this->guarding) {
            return $this->guarded(fn (): mixed => $this->withCursor($sql, $callback));
        }

        $cursor = 'db_simply_cursor';
        $ownTransaction = pg_transaction_status($this->connection()) === PGSQL_TRANSACTION_IDLE;

        if ($ownTransaction) {
            $this->run('BEGIN');
        }

        try {
            $this->run(sprintf('DECLARE %s NO SCROLL CURSOR FOR %s', $cursor, $sql));
            $value = $callback($cursor);
            $this->run('CLOSE '.$cursor);
        } catch (UserError $e) {
            // A connection that was given up on took its transaction along.
            if ($ownTransaction && ! $this->dropped) {
                @pg_query($this->connection, 'ROLLBACK');
            }

            throw $e;
        }

        if ($ownTransaction) {
            $this->run('COMMIT');
        }

        return $value;
    }

    /**
     * Run the callback's statements as the login the session signed in as,
     * not the role it took, in a transaction that ends with them.
     *
     * The server shows a session's query to, and lets it be stopped by, the
     * login it belongs to and that login's members. A role the login took on
     * connecting is neither.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function asLogin(Closure $callback): mixed
    {
        if ($this->readOnly) {
            return $this->guarded(function () use ($callback): mixed {
                $this->send('SET LOCAL ROLE NONE');

                return $callback();
            });
        }

        $ownTransaction = pg_transaction_status($this->connection()) === PGSQL_TRANSACTION_IDLE;

        if ($ownTransaction) {
            $this->send('BEGIN');
        }

        try {
            $this->send('SET LOCAL ROLE NONE');

            return $callback();
        } finally {
            if (! $this->dropped) {
                @pg_query($this->connection, $ownTransaction ? 'COMMIT' : 'RESET ROLE');
            }
        }
    }

    public function close(): void
    {
        // One that was given up on is closed already.
        if (! $this->dropped) {
            pg_close($this->connection);
        }
    }

    protected function fetch(string $sql, bool $associative): array
    {
        $result = $this->run($sql);
        $rows = [];

        while (($values = $associative ? pg_fetch_assoc($result) : pg_fetch_row($result)) !== false) {
            $rows[] = array_map(static fn (mixed $value): ?string => $value === null ? null : (string) $value, $values);
        }

        pg_free_result($result);

        return $rows;
    }
}

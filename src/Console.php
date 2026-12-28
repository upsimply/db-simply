<?php

declare(strict_types=1);

namespace DbSimply;

use DbSimply\Sql\Analyzer;
use mysqli;
use PgSql\Result;
use mysqli_result;
use mysqli_sql_exception;
use PDO;
use PDOException;
use PDOStatement;

/**
 * Runs the SQL a user types, one statement at a time.
 *
 * Statements run in order and stop at the first error. Those that ran before
 * it have taken effect, as they would in any client. A statement that throws
 * data away (DROP, TRUNCATE, a DELETE or UPDATE with no WHERE) is not run
 * until the user has confirmed it.
 *
 * Result sets are cut off at the configured row count and at a byte budget,
 * so one careless SELECT cannot build a response the browser chokes on. The
 * server does the cutting where it can: on MariaDB and MySQL sql_select_limit
 * stops a plain SELECT early without touching the text of the query; on
 * PostgreSQL, which holds a whole result in memory, a SELECT is read through
 * a cursor, so only the rows shown are ever fetched; SQLite steps to a row
 * only when it is asked for one.
 */
final class Console
{
    private const int MAX_STATEMENTS = 500;

    private const int RESPONSE_BUDGET = 8 * 1024 * 1024;

    private const int SQL_EXCERPT = 2000;

    public function __construct(
        private readonly Client $client,
        private readonly int $rowLimit,
        private readonly int $cellPreview,
    ) {}

    /**
     * @return array{results?: list<array<string, mixed>>, confirm?: list<array{index: int, line: int, reason: string, sql: string}>}
     */
    public function run(string $sql, ?string $database, bool $readOnly, bool $confirmed): array
    {
        $statements = $this->client->split($sql);

        if ($statements === []) {
            throw new UserError('There is nothing to run.');
        }

        if (count($statements) > self::MAX_STATEMENTS) {
            throw new UserError(sprintf('Run at most %d statements at once. Use Import for larger scripts.', self::MAX_STATEMENTS));
        }

        $destructive = [];

        foreach ($statements as $index => $statement) {
            $analysis = Analyzer::analyze($statement->sql);

            if ($readOnly && ! $analysis['readOnly']) {
                throw new UserError(sprintf('This session is read-only, and statement %d (line %d) would change something.', $index + 1, $statement->line), 403);
            }

            if ($analysis['destructive'] !== null) {
                $destructive[] = [
                    'index' => $index,
                    'line' => $statement->line,
                    'reason' => $analysis['destructive'],
                    'sql' => self::excerpt($statement->sql, 300),
                ];
            }
        }

        if ($destructive !== [] && ! $confirmed) {
            return ['confirm' => $destructive];
        }

        if ($this->client instanceof PgsqlClient) {
            return $this->runPostgres($this->client, $statements, $database);
        }

        if ($this->client instanceof SqliteClient) {
            return $this->runSqlite($this->client, $statements);
        }

        $mysqli = $this->client->mysqli();

        if ($database !== null) {
            $this->client->useDatabase($database);
        }

        $this->client->query(sprintf('SET SESSION sql_select_limit = %d', $this->rowLimit + 1));

        if ($readOnly) {
            $this->client->query('SET SESSION TRANSACTION READ ONLY');
        }

        $results = [];
        $budget = self::RESPONSE_BUDGET;

        foreach ($statements as $index => $statement) {
            $started = hrtime(true);

            try {
                $sets = $this->execute($mysqli, $statement->sql, $budget);
            } catch (mysqli_sql_exception $e) {
                $results[] = [
                    'index' => $index,
                    'line' => $statement->line,
                    'sql' => self::excerpt($statement->sql),
                    'error' => $e->getMessage(),
                    'code' => $e->getCode(),
                ];

                break;
            }

            $results[] = [
                'index' => $index,
                'line' => $statement->line,
                'sql' => self::excerpt($statement->sql),
                'ms' => round((hrtime(true) - $started) / 1e6, 1),
                'sets' => $sets,
                'warnings' => $this->warnings($mysqli),
            ];
        }

        return [
            'results' => $results,
            'total' => count($statements),
            'database' => $this->currentDatabase(),
        ];
    }

    /**
     * Run one statement and collect every result set it returns (a CALL can
     * return several), or what it changed.
     *
     * @return list<array<string, mixed>>
     */
    private function execute(mysqli $mysqli, string $sql, int &$budget): array
    {
        $mysqli->real_query($sql);
        $sets = [];

        do {
            if ($mysqli->field_count === 0) {
                $sets[] = [
                    'affected' => max(0, (int) $mysqli->affected_rows),
                    'insertId' => $mysqli->insert_id ? (string) $mysqli->insert_id : null,
                    'info' => $mysqli->info ?: null,
                ];

                continue;
            }

            $result = $mysqli->use_result();

            if (! $result instanceof mysqli_result) {
                continue;
            }

            $sets[] = $this->collect($result, $budget);
        } while ($mysqli->more_results() && $mysqli->next_result());

        return $sets;
    }

    /**
     * @return array{columns: list<array{name: string, table: string, type: string, numeric: bool}>, rows: list<list<mixed>>, rowCount: int, truncated: bool}
     */
    private function collect(mysqli_result $result, int &$budget): array
    {
        $columns = array_map(static fn (object $field): array => [
            'name' => (string) $field->name,
            'table' => (string) $field->table,
            'type' => ColumnType::name((int) $field->type, (int) $field->charsetnr),
            'numeric' => ColumnType::isNumeric((int) $field->type),
        ], $result->fetch_fields());

        $rows = [];
        $truncated = false;
        $count = 0;

        while (($values = $result->fetch_row()) !== null && $values !== false) {
            $count++;

            if ($truncated) {
                continue;
            }

            if (count($rows) >= $this->rowLimit || $budget <= 0) {
                $truncated = true;

                continue;
            }

            $row = [];

            foreach ($values as $value) {
                [$preview, $length] = Codec::preview($value === null ? null : (string) $value, $this->cellPreview);
                $row[] = Codec::cell($preview, $length);
                $budget -= $preview === null ? 4 : strlen($preview) + 8;
            }

            $rows[] = $row;
        }

        $result->free();

        return [
            'columns' => $columns,
            'rows' => $rows,
            'rowCount' => $count,
            'truncated' => $truncated,
        ];
    }

    /**
     * @return list<array{level: string, code: int, message: string}>
     */
    private function warnings(mysqli $mysqli): array
    {
        if ($mysqli->warning_count === 0) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'level' => (string) $row['Level'],
            'code' => (int) $row['Code'],
            'message' => (string) $row['Message'],
        ], $this->client->select('SHOW WARNINGS LIMIT 20'));
    }

    /**
     * The default database after the statements ran: a USE among them moves it.
     */
    private function currentDatabase(): ?string
    {
        try {
            return $this->client->value('SELECT DATABASE()');
        } catch (UserError) {
            return null;
        }
    }

    /**
     * Run the statements on PostgreSQL, one at a time, stopping at the first error.
     *
     * A read-only session needs nothing more here: its client runs every
     * statement in a read-only transaction of its own ({@see PgsqlClient}).
     *
     * @param  list<Sql\Statement>  $statements
     * @return array<string, mixed>
     */
    private function runPostgres(PgsqlClient $client, array $statements, ?string $database): array
    {
        // Refused before anything runs, like a statement a read-only session
        // may not run: the rows of such a COPY travel on the connection
        // itself, which the console can neither feed nor read.
        foreach ($statements as $statement) {
            if (Analyzer::copiesThroughClient($statement->sql)) {
                throw new UserError(sprintf('Statement on line %d is a COPY to or from the client (STDIN, STDOUT), which is not available here. Export a table or a query as CSV instead.', $statement->line), 400);
            }
        }

        if ($database !== null) {
            $client->useDatabase($database);
        }

        $connection = $client->connection();
        pg_last_notice($connection, PGSQL_NOTICE_CLEAR);

        $results = [];
        $budget = self::RESPONSE_BUDGET;

        foreach ($statements as $index => $statement) {
            $started = hrtime(true);

            try {
                $sets = [PgsqlClient::isCursorable($statement->sql)
                    ? $client->withCursor($statement->sql, fn (string $cursor): array => $this->collectPostgres(
                        $client->run(sprintf('FETCH FORWARD %d FROM %s', $this->rowLimit + 1, $cursor)),
                        $budget,
                    ))
                    : $this->resultPostgres($client->run($statement->sql), $budget)];
            } catch (UserError $e) {
                $results[] = [
                    'index' => $index,
                    'line' => $statement->line,
                    'sql' => self::excerpt($statement->sql),
                    'error' => $e->getMessage(),
                    'code' => 0,
                ];

                break;
            }

            $notices = pg_last_notice($connection, PGSQL_NOTICE_ALL);
            pg_last_notice($connection, PGSQL_NOTICE_CLEAR);

            $results[] = [
                'index' => $index,
                'line' => $statement->line,
                'sql' => self::excerpt($statement->sql),
                'ms' => round((hrtime(true) - $started) / 1e6, 1),
                'sets' => $sets,
                'warnings' => array_map(static fn (string $notice): array => [
                    'level' => strtok(trim($notice), ':') ?: 'NOTICE',
                    'code' => 0,
                    'message' => trim((string) preg_replace('/^[A-Z]+:\s*/', '', trim($notice))),
                ], array_slice(is_array($notices) ? $notices : [], 0, 20)),
            ];
        }

        return [
            'results' => $results,
            'total' => count($statements),
            'database' => $client->database(),
        ];
    }

    /**
     * What one statement returned: its rows, or what it changed.
     *
     * @return array<string, mixed>
     */
    private function resultPostgres(Result $result, int &$budget): array
    {
        if (pg_num_fields($result) === 0) {
            $status = pg_result_status($result, PGSQL_STATUS_STRING);

            return [
                'affected' => max(0, pg_affected_rows($result)),
                'insertId' => null,
                // The command tag, e.g. "CREATE TABLE" or "UPDATE 3".
                'info' => is_string($status) && $status !== '' ? $status : null,
            ];
        }

        return $this->collectPostgres($result, $budget);
    }

    /**
     * @return array{columns: list<array{name: string, table: string, type: string, numeric: bool}>, rows: list<list<mixed>>, rowCount: int, truncated: bool}
     */
    private function collectPostgres(Result $result, int &$budget): array
    {
        $columns = [];

        for ($i = 0, $count = pg_num_fields($result); $i < $count; $i++) {
            $type = (string) pg_field_type($result, $i);

            // pg_field_table() would cost a catalog query per column.
            $columns[] = [
                'name' => (string) pg_field_name($result, $i),
                'table' => '',
                'type' => $type,
                'numeric' => in_array($type, ['int2', 'int4', 'int8', 'numeric', 'float4', 'float8', 'oid', 'money'], true),
            ];
        }

        $rows = [];
        $truncated = false;
        $total = 0;

        while (($values = pg_fetch_row($result)) !== false) {
            $total++;

            if ($truncated) {
                continue;
            }

            if (count($rows) >= $this->rowLimit || $budget <= 0) {
                $truncated = true;

                continue;
            }

            $row = [];

            foreach ($values as $value) {
                [$preview, $length] = Codec::preview($value === null ? null : (string) $value, $this->cellPreview);
                $row[] = Codec::cell($preview, $length);
                $budget -= $preview === null ? 4 : strlen($preview) + 8;
            }

            $rows[] = $row;
        }

        pg_free_result($result);

        return [
            'columns' => $columns,
            'rows' => $rows,
            'rowCount' => $total,
            'truncated' => $truncated,
        ];
    }

    /**
     * Run the statements on SQLite, one at a time, stopping at the first error.
     *
     * A read-only session needs nothing more here: its file was opened
     * read-only ({@see Connection}). Another file is never brought in beside
     * the one the session is for, and the database is not copied out to one.
     *
     * @param  list<Sql\Statement>  $statements
     * @return array<string, mixed>
     */
    private function runSqlite(SqliteClient $client, array $statements): array
    {
        foreach ($statements as $statement) {
            [$words] = Analyzer::words($statement->sql);

            if (in_array($words[0] ?? '', ['ATTACH', 'DETACH'], true) || (($words[0] ?? '') === 'VACUUM' && in_array('INTO', $words, true))) {
                throw new UserError(sprintf('Statement on line %d reaches another file, which is not available here.', $statement->line), 400);
            }
        }

        $results = [];
        $budget = self::RESPONSE_BUDGET;

        foreach ($statements as $index => $statement) {
            $started = hrtime(true);

            try {
                $sets = [$this->resultSqlite($client, $client->run($statement->sql), $budget)];
            } catch (UserError|PDOException $e) {
                $results[] = [
                    'index' => $index,
                    'line' => $statement->line,
                    'sql' => self::excerpt($statement->sql),
                    'error' => $e instanceof PDOException ? SqliteClient::message($e) : $e->getMessage(),
                    'code' => 0,
                ];

                break;
            }

            $results[] = [
                'index' => $index,
                'line' => $statement->line,
                'sql' => self::excerpt($statement->sql),
                'ms' => round((hrtime(true) - $started) / 1e6, 1),
                'sets' => $sets,
                'warnings' => [],
            ];
        }

        return [
            'results' => $results,
            'total' => count($statements),
            'database' => SqliteClient::DATABASE,
        ];
    }

    /**
     * What one statement returned: its rows, read only as far as they are
     * shown, or what it changed.
     *
     * @return array<string, mixed>
     */
    private function resultSqlite(SqliteClient $client, PDOStatement $result, int &$budget): array
    {
        $count = $result->columnCount();

        if ($count === 0) {
            $affected = max(0, $result->rowCount());
            $result->closeCursor();

            return ['affected' => $affected, 'insertId' => null, 'info' => null];
        }

        $columns = [];

        for ($i = 0; $i < $count; $i++) {
            $meta = $result->getColumnMeta($i) ?: [];
            $type = strtolower((string) ($meta['sqlite:decl_type'] ?? $meta['native_type'] ?? ''));

            $columns[] = [
                'name' => (string) ($meta['name'] ?? ''),
                'table' => (string) ($meta['table'] ?? ''),
                'type' => $type,
                'numeric' => preg_match('/int|real|floa|doub|num|dec/', $type) === 1,
            ];
        }

        $rows = [];
        $truncated = false;
        $total = 0;

        // One row past the limit says the result was cut; the rest is never
        // stepped to.
        while ($total <= $this->rowLimit && ($values = $result->fetch(PDO::FETCH_NUM)) !== false) {
            $total++;

            if (count($rows) >= $this->rowLimit || $budget <= 0) {
                $truncated = true;

                continue;
            }

            $row = [];

            foreach ($values as $value) {
                [$preview, $length] = Codec::preview(SqliteClient::text($value), $this->cellPreview);
                $row[] = Codec::cell($preview, $length);
                $budget -= $preview === null ? 4 : strlen($preview) + 8;
            }

            $rows[] = $row;
        }

        $result->closeCursor();

        return [
            'columns' => $columns,
            'rows' => $rows,
            'rowCount' => $total,
            'truncated' => $truncated,
        ];
    }

    private static function excerpt(string $sql, int $length = self::SQL_EXCERPT): string
    {
        return strlen($sql) > $length ? mb_strcut($sql, 0, $length, 'UTF-8').'…' : $sql;
    }
}

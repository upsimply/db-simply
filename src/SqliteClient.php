<?php

declare(strict_types=1);

namespace DbSimply;

use Closure;
use PDO;
use PDOException;
use PDOStatement;

/**
 * A connection to one SQLite database file.
 *
 * There is no server here, and no user: whoever can open the file can read
 * it, so what a session reaches is decided by the file named in the
 * configuration and by who PHP runs as. The file is the one database,
 * `main`, and nothing is ever attached beside it.
 */
final class SqliteClient extends Client
{
    public const string DATABASE = 'main';

    private ?string $version = null;

    public function __construct(private readonly PDO $pdo) {}

    public function driver(): string
    {
        return self::SQLITE;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * Prepare and run one statement, or fail with SQLite's own message.
     */
    public function run(string $sql): PDOStatement
    {
        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute();

            return $statement;
        } catch (PDOException $e) {
            throw new UserError(self::message($e));
        }
    }

    public function statement(string $sql): int
    {
        $statement = $this->run($sql);
        $affected = $statement->rowCount();
        $statement->closeCursor();

        return max(0, $affected);
    }

    public function insertId(): ?string
    {
        $id = $this->pdo->lastInsertId();

        return $id === false || $id === '0' ? null : (string) $id;
    }

    /**
     * A string literal, or a blob literal for bytes that are not text: a NUL
     * ends a string where SQLite reads one, and bytes that are not UTF-8 are
     * not text to it.
     */
    public function quote(?string $value): string
    {
        if ($value === null) {
            return 'NULL';
        }

        if (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8')) {
            return "x'".bin2hex($value)."'";
        }

        return "'".str_replace("'", "''", $value)."'";
    }

    /**
     * LIKE has no escape character in SQLite until one is named.
     */
    public function quoteLike(string $value, string $before = '', string $after = ''): string
    {
        return parent::quoteLike($value, $before, $after)." ESCAPE '\\'";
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
        $this->useDatabase($database);

        return $this->identifier(self::DATABASE).'.'.$this->identifier($name);
    }

    public function useDatabase(string $database): void
    {
        if ($database !== self::DATABASE) {
            throw new UserError('That database does not exist, or you cannot open it.', 404);
        }
    }

    public function version(): string
    {
        return $this->version ??= (string) ($this->value('SELECT sqlite_version()') ?? '');
    }

    public function split(string $sql): array
    {
        return Sql\SqliteSplitter::split($sql);
    }

    public function beginTransaction(): string
    {
        return 'BEGIN IMMEDIATE';
    }

    public function asText(string $quotedColumn): string
    {
        return sprintf('CAST(%s AS TEXT)', $quotedColumn);
    }

    /**
     * substr() cuts a blob by bytes and anything else by characters, which
     * is at most four bytes each; the caller cuts what comes back again.
     */
    public function previewExpression(string $quotedColumn, int $length, string $dataType): string
    {
        return sprintf('substr(%s, 1, %d)', $quotedColumn, $length);
    }

    public function lengthExpression(string $quotedColumn, string $dataType): string
    {
        return sprintf('length(CAST(%s AS BLOB))', $quotedColumn);
    }

    /**
     * Nothing: SQLite is rarely built with LIMIT on UPDATE and DELETE. The
     * row key's condition matches one row at most on its own.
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
     * SQLite hands rows over as they are stepped to, so nothing is held.
     */
    public function stream(string $sql, Closure $columns, Closure $row): void
    {
        $statement = $this->run($sql);
        $count = $statement->columnCount();

        if ($count === 0) {
            throw new UserError('That statement returns no rows to export.');
        }

        $names = [];

        for ($i = 0; $i < $count; $i++) {
            $names[] = (string) ($statement->getColumnMeta($i)['name'] ?? '');
        }

        $columns($names);

        try {
            while (($values = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $row(array_map(self::text(...), $values));
            }
        } catch (PDOException $e) {
            throw new UserError(self::message($e));
        }

        $statement->closeCursor();
    }

    public function close(): void
    {
        // PDO closes the file when the last reference to it goes.
    }

    /**
     * A value as the text the rest of the app reads every value as.
     */
    public static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_resource($value) => (string) stream_get_contents($value),
            is_bool($value) => $value ? '1' : '0',
            default => (string) $value,
        };
    }

    /**
     * SQLite's own words for a failure, without PDO's SQLSTATE in front.
     */
    public static function message(PDOException $e): string
    {
        $info = $e->errorInfo;

        return is_array($info) && is_string($info[2] ?? null) && $info[2] !== '' ? $info[2] : $e->getMessage();
    }

    protected function fetch(string $sql, bool $associative): array
    {
        $statement = $this->run($sql);

        try {
            $rows = $statement->fetchAll($associative ? PDO::FETCH_ASSOC : PDO::FETCH_NUM);
        } catch (PDOException $e) {
            throw new UserError(self::message($e));
        }

        $statement->closeCursor();

        return array_map(static fn (array $row): array => array_map(self::text(...), $row), $rows);
    }
}

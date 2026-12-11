<?php

declare(strict_types=1);

namespace DbSimply\Inspector;

use DbSimply\SqliteClient;

/**
 * SQLite, read through sqlite_master and the pragma functions.
 *
 * The file is one database, `main`. The shapes are the ones MariaDB and
 * MySQL fill: `dataType` is the declared type's name in lower case
 * (`integer`, `varchar`, `text`), which is all SQLite keeps of it; an
 * INTEGER PRIMARY KEY, which is the row's own id, reads as auto-increment.
 * SQLite keeps no size per table, so those read as zero.
 */
final class SqliteInspector implements Inspector
{
    /**
     * How long listing the tables may spend counting their rows, in seconds.
     * A count reads a whole index; tables not reached show no count.
     */
    private const float COUNT_BUDGET = 0.5;

    /**
     * The octet length given to a column that may hold text or bytes: SQLite
     * enforces no length, so any of them may be long.
     */
    private const int UNBOUNDED = 1 << 30;

    public function __construct(private readonly SqliteClient $client) {}

    public function databaseNames(): array
    {
        return [SqliteClient::DATABASE];
    }

    public function databaseStats(array $names): array
    {
        if (! in_array(SqliteClient::DATABASE, $names, true)) {
            return [];
        }

        return [SqliteClient::DATABASE => [
            'tables' => (int) $this->client->value("SELECT COUNT(*) FROM main.sqlite_master WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'"),
            'size' => (int) $this->client->value('SELECT page_count * page_size FROM pragma_page_count(), pragma_page_size()'),
        ]];
    }

    public function tables(string $database): array
    {
        $this->client->useDatabase($database);
        $deadline = microtime(true) + self::COUNT_BUDGET;

        return array_map(
            fn (array $row): array => $this->tableRow($row, microtime(true) < $deadline),
            $this->client->select(self::tableQuery('')),
        );
    }

    public function table(string $database, string $name): ?array
    {
        $this->client->useDatabase($database);

        $rows = $this->client->select(self::tableQuery(' AND name = '.$this->client->quote($name)));

        return $rows === [] ? null : $this->tableRow($rows[0], true);
    }

    public function columns(string $database, string $table): array
    {
        $this->client->useDatabase($database);

        $rows = $this->client->select(sprintf('SELECT name, type, "notnull", dflt_value, pk, hidden FROM pragma_table_xinfo(%s) ORDER BY cid', $this->client->quote($table)));
        $keys = array_filter($rows, static fn (array $row): bool => (int) $row['pk'] > 0);
        // An INTEGER PRIMARY KEY is the rowid: never null, and filled in
        // when an insert leaves it out.
        $rowId = count($keys) === 1 && strtoupper(trim((string) reset($keys)['type'])) === 'INTEGER' ? (string) reset($keys)['name'] : null;
        $columns = [];

        foreach ($rows as $row) {
            $hidden = (int) $row['hidden'];

            // A virtual table's hidden columns are not part of its rows.
            if ($hidden === 1) {
                continue;
            }

            $name = (string) $row['name'];
            $type = trim((string) $row['type']);
            $affinity = self::affinity($type);
            $default = $row['dflt_value'];

            $columns[] = [
                'name' => $name,
                'type' => $type === '' ? 'any' : strtolower($type),
                'dataType' => $type === '' ? 'any' : strtolower(trim((string) preg_replace('/\(.*$/s', '', $type))),
                'nullable' => $name !== $rowId && (int) $row['notnull'] === 0,
                'default' => match (true) {
                    $hidden > 1, $default === null, strtoupper($default) === 'NULL' => null,
                    strlen($default) >= 2 && $default[0] === "'" && str_ends_with($default, "'") => str_replace("''", "'", substr($default, 1, -1)),
                    default => $default,
                },
                'key' => (int) $row['pk'] > 0 ? 'PRI' : '',
                'extra' => match (true) {
                    $hidden === 2 => 'VIRTUAL GENERATED',
                    $hidden === 3 => 'STORED GENERATED',
                    $name === $rowId => 'auto_increment',
                    default => '',
                },
                'collation' => null,
                'comment' => '',
                'octetLength' => in_array($affinity, ['text', 'blob'], true) ? self::UNBOUNDED : null,
            ];
        }

        return $columns;
    }

    public function indexes(string $database, string $table): array
    {
        $this->client->useDatabase($database);

        $indexes = [];
        $primary = [];

        foreach ($this->client->select(sprintf('SELECT name, pk FROM pragma_table_xinfo(%s) WHERE pk > 0 ORDER BY pk', $this->client->quote($table))) as $row) {
            $primary[] = ['name' => (string) $row['name'], 'subPart' => null];
        }

        // The primary key is read from the columns: a rowid table keeps no
        // index for it, and where one exists it says nothing more.
        if ($primary !== []) {
            $indexes[] = ['name' => 'PRIMARY', 'unique' => true, 'primary' => true, 'type' => 'BTREE', 'columns' => $primary, 'comment' => ''];
        }

        foreach ($this->client->select(sprintf('SELECT name, "unique", origin, partial FROM pragma_index_list(%s) ORDER BY seq', $this->client->quote($table))) as $row) {
            if ($row['origin'] === 'pk') {
                continue;
            }

            $indexes[] = [
                'name' => (string) $row['name'],
                // A partial index is unique only over the rows its condition
                // covers, so it cannot pick a row out of the whole table.
                'unique' => (int) $row['unique'] === 1 && (int) $row['partial'] === 0,
                'primary' => false,
                'type' => 'BTREE',
                // An expression in the index has no column; an empty name is
                // what Catalog::rowKey() skips such an index by.
                'columns' => array_map(
                    static fn (array $column): array => ['name' => (string) ($column['name'] ?? ''), 'subPart' => null],
                    $this->client->select(sprintf('SELECT name FROM pragma_index_xinfo(%s) WHERE key = 1 ORDER BY seqno', $this->client->quote((string) $row['name']))),
                ),
                'comment' => '',
            ];
        }

        return $indexes;
    }

    public function foreignKeys(string $database, string $table): array
    {
        $this->client->useDatabase($database);

        $keys = [];

        foreach ($this->client->select(sprintf('SELECT id, "table", "from", "to", on_update, on_delete FROM pragma_foreign_key_list(%s) ORDER BY id, seq', $this->client->quote($table))) as $row) {
            $id = (int) $row['id'];

            // SQLite keeps no name for a foreign key, only its place in the table.
            $keys[$id] ??= [
                'name' => '#'.($id + 1),
                'columns' => [],
                'referencedDatabase' => SqliteClient::DATABASE,
                'referencedTable' => (string) $row['table'],
                'referencedColumns' => [],
                'onUpdate' => strtoupper((string) $row['on_update']),
                'onDelete' => strtoupper((string) $row['on_delete']),
            ];

            $keys[$id]['columns'][] = (string) $row['from'];

            // A key that names no column points at the other table's primary key.
            if ($row['to'] !== null) {
                $keys[$id]['referencedColumns'][] = (string) $row['to'];
            }
        }

        foreach ($keys as $id => $key) {
            if ($key['referencedColumns'] === []) {
                $keys[$id]['referencedColumns'] = array_column($this->client->select(sprintf(
                    'SELECT name FROM pragma_table_xinfo(%s) WHERE pk > 0 ORDER BY pk',
                    $this->client->quote($key['referencedTable']),
                )), 'name');
            }
        }

        return array_values($keys);
    }

    public function triggers(string $database, string $table): array
    {
        $this->client->useDatabase($database);

        return array_map(static function (array $row): array {
            $sql = (string) $row['sql'];
            preg_match('/\bTRIGGER\s+(?:IF\s+NOT\s+EXISTS\s+)?(?:"(?:[^"]|"")*"|`[^`]*`|\[[^\]]*\]|\S+)\s+(BEFORE|AFTER|INSTEAD\s+OF)?\s*(DELETE|INSERT|UPDATE)\b/is', $sql, $match);

            return [
                'name' => (string) $row['name'],
                // A trigger that says neither runs before.
                'timing' => strtoupper((string) preg_replace('/\s+/', ' ', ($match[1] ?? '') ?: 'BEFORE')),
                'event' => strtoupper($match[2] ?? ''),
                'statement' => $sql,
            ];
        }, $this->client->select(sprintf(
            "SELECT name, sql FROM main.sqlite_master WHERE type = 'trigger' AND tbl_name = %s ORDER BY name",
            $this->client->quote($table),
        )));
    }

    /**
     * The statement the table was created with, which SQLite keeps as it was
     * written, and the indexes created on it since.
     */
    public function createStatement(string $database, string $table): string
    {
        $this->client->useDatabase($database);

        $statements = array_column($this->client->selectRows(sprintf(
            "SELECT sql FROM main.sqlite_master
             WHERE sql IS NOT NULL AND ((type IN ('table', 'view') AND name = %1\$s) OR (type = 'index' AND tbl_name = %1\$s))
             ORDER BY type = 'index', name",
            $this->client->quote($table),
        )), 0);

        return implode("\n\n", array_map(static fn (string $sql): string => rtrim(trim($sql), ';').';', $statements));
    }

    /**
     * The affinity SQLite gives a column of the declared type.
     */
    private static function affinity(string $type): string
    {
        $type = strtoupper($type);

        return match (true) {
            str_contains($type, 'INT') => 'integer',
            str_contains($type, 'CHAR'), str_contains($type, 'CLOB'), str_contains($type, 'TEXT') => 'text',
            $type === '', str_contains($type, 'BLOB') => 'blob',
            str_contains($type, 'REAL'), str_contains($type, 'FLOA'), str_contains($type, 'DOUB') => 'real',
            default => 'numeric',
        };
    }

    /**
     * The tables and views of the file, without SQLite's own.
     */
    private static function tableQuery(string $condition): string
    {
        return "SELECT name, type FROM main.sqlite_master
                WHERE type IN ('table', 'view') AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\'".$condition.'
                ORDER BY name';
    }

    /**
     * @param  array<string, ?string>  $row
     * @return array<string, mixed>
     */
    private function tableRow(array $row, bool $count): array
    {
        $isView = $row['type'] === 'view';
        $rows = $isView || ! $count ? null : (int) $this->client->value('SELECT COUNT(*) FROM '.$this->client->qualified(SqliteClient::DATABASE, (string) $row['name']));

        return [
            'name' => (string) $row['name'],
            'view' => $isView,
            'engine' => null,
            'rows' => $rows,
            'rowsExact' => $rows !== null,
            'dataLength' => 0,
            'indexLength' => 0,
            'dataFree' => 0,
            'collation' => null,
            'autoIncrement' => null,
            'created' => null,
            'updated' => null,
            'comment' => '',
        ];
    }
}

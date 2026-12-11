<?php

declare(strict_types=1);

namespace DbSimply\Tests;

use DbSimply\Api;
use DbSimply\Client;
use DbSimply\Config;
use DbSimply\Connection;
use DbSimply\Console;
use DbSimply\Editor;
use DbSimply\Export;
use DbSimply\Processes;
use DbSimply\Rows;
use DbSimply\Search;
use DbSimply\Sql\SqliteSplitter;
use DbSimply\UserError;

/**
 * SQLite: browsing, editing rows, the console, search and CSV export,
 * against a file of the test's own. It needs no server, so it always runs.
 */
final class SqliteTest extends TestCase
{
    private const string DB = 'main';

    private const string ITEMS = "CREATE TABLE items (
        id integer PRIMARY KEY AUTOINCREMENT NOT NULL,
        name varchar NOT NULL,
        note text NULL,
        price numeric NOT NULL DEFAULT '0',
        status varchar NOT NULL DEFAULT 'draft',
        payload blob NULL,
        name_length integer GENERATED ALWAYS AS (length(name)) STORED
    )";

    private const string ORDERS = 'CREATE TABLE orders (
        id integer PRIMARY KEY AUTOINCREMENT NOT NULL,
        item_id integer NOT NULL,
        code varchar NOT NULL,
        FOREIGN KEY (item_id) REFERENCES items (id) ON DELETE CASCADE
    )';

    private ?string $directory = null;

    public function tearDown(): void
    {
        parent::tearDown();

        if ($this->directory !== null) {
            array_map(unlink(...), glob($this->directory.'/*') ?: []);
            rmdir($this->directory);
        }
    }

    public function testTheCatalogDescribesTablesInTheShapesMysqlFills(): void
    {
        $client = $this->sqliteClient(self::ITEMS, self::ORDERS, 'CREATE UNIQUE INDEX orders_code_unique ON orders (code)', 'CREATE VIEW cheap AS SELECT id, name FROM items WHERE price < 10', "INSERT INTO items (name) VALUES ('a'), ('b')");
        $catalog = $this->catalog($client);

        self::assertSame([self::DB], $catalog->databaseNames());
        self::assertSame(3, $catalog->databases()[0]['tables']);
        self::assertTrue($catalog->databases()[0]['size'] > 0);

        $tables = array_column($catalog->tables(self::DB), null, 'name');
        self::assertSame(['cheap', 'items', 'orders'], array_keys($tables), 'SQLite\'s own tables are left out.');
        self::assertSame(true, $tables['cheap']['view']);
        self::assertSame(2, $tables['items']['rows']);
        self::assertSame(true, $tables['items']['rowsExact']);

        $columns = array_column($catalog->columns(self::DB, 'items'), null, 'name');
        self::assertSame('integer', $columns['id']['dataType']);
        self::assertSame('auto_increment', $columns['id']['extra']);
        self::assertSame('PRI', $columns['id']['key']);
        self::assertSame(false, $columns['id']['nullable']);
        self::assertSame('draft', $columns['status']['default']);
        self::assertSame(null, $columns['note']['default']);
        self::assertSame('STORED GENERATED', $columns['name_length']['extra']);

        self::assertSame(['id'], $catalog::rowKey($catalog->columns(self::DB, 'orders'), $catalog->indexes(self::DB, 'orders')));

        $indexes = array_column($catalog->indexes(self::DB, 'orders'), null, 'name');
        self::assertSame(true, $indexes['PRIMARY']['primary']);
        self::assertSame(true, $indexes['orders_code_unique']['unique']);
        self::assertSame([['name' => 'code', 'subPart' => null]], $indexes['orders_code_unique']['columns']);

        $keys = $catalog->foreignKeys(self::DB, 'orders');
        self::assertSame(1, count($keys));
        self::assertSame(['item_id'], $keys[0]['columns']);
        self::assertSame('items', $keys[0]['referencedTable']);
        self::assertSame(['id'], $keys[0]['referencedColumns']);
        self::assertSame('CASCADE', $keys[0]['onDelete']);

        $create = $catalog->createStatement(self::DB, 'orders');
        self::assertTrue(str_starts_with($create, 'CREATE TABLE orders ('), $create);
        self::assertTrue(str_contains($create, 'CREATE UNIQUE INDEX orders_code_unique ON orders (code);'), $create);
    }

    public function testATableNamedByTheBrowserMustExist(): void
    {
        $client = $this->sqliteClient(self::ITEMS);
        $catalog = $this->catalog($client);

        self::assertThrows(UserError::class, fn () => $catalog->table(self::DB, 'sqlite_sequence'), 'does not exist');
        self::assertThrows(UserError::class, fn () => $catalog->table(self::DB, 'items"; DROP TABLE items; --'), 'does not exist');
        self::assertThrows(UserError::class, fn () => $catalog->database('temp'), 'does not exist');
    }

    public function testRowsArePagedSortedSearchedAndFiltered(): void
    {
        $client = $this->sqliteClient(self::ITEMS, "INSERT INTO items (name, note, price) VALUES ('Apple', printf('%.*c', 3000, 'x'), 2.50), ('banana', NULL, 1), ('Cherry', 'red', 12), ('100%', 'x', 20)");
        $rows = new Rows($client, $this->catalog($client), 1024, 1048576, 100000);

        $page = $rows->page(self::DB, 'items', ['sort' => 'name', 'direction' => 'desc', 'limit' => 2]);
        self::assertSame(['banana', 'Cherry'], array_column($page['rows'], 1), 'SQLite sorts text by its bytes.');
        self::assertSame(true, $page['hasMore']);
        self::assertSame(['id'], $page['key']);
        self::assertSame(4, $page['total']);

        $apple = $rows->page(self::DB, 'items', ['search' => 'APPLE']);
        self::assertSame(1, count($apple['rows']), 'Search ignores case, as on MariaDB and MySQL.');
        self::assertSame(['$t' => str_repeat('x', 1024), 'len' => 3000], $apple['rows'][0][2], 'A long value is read as its start and its length.');

        $percent = $rows->page(self::DB, 'items', ['search' => '0%']);
        self::assertSame(['100%'], array_column($percent['rows'], 1), 'A wildcard in the term is matched as itself.');

        $cheap = $rows->page(self::DB, 'items', ['filters' => [['column' => 'price', 'operator' => '<', 'value' => '5'], ['column' => 'id', 'operator' => 'contains', 'value' => '2']]]);
        self::assertSame(['banana'], array_column($cheap['rows'], 1), 'A number is compared as a number, and matched by its text.');

        $empty = $rows->page(self::DB, 'items', ['filters' => [['column' => 'note', 'operator' => 'is empty']]]);
        self::assertSame(['banana'], array_column($empty['rows'], 1));

        self::assertSame(str_repeat('x', 3000), $rows->value(self::DB, 'items', 'note', ['id' => 1])['value']);
    }

    public function testRowsAreInsertedUpdatedAndDeleted(): void
    {
        $client = $this->sqliteClient(self::ITEMS, self::ORDERS);
        $editor = new Editor($client, $this->catalog($client), 1048576);

        $fields = array_column($editor->fields(self::DB, 'items'), null, 'name');
        self::assertSame(true, $fields['id']['autoIncrement']);
        self::assertSame(true, $fields['name_length']['generated']);
        self::assertSame(true, $fields['note']['long']);
        self::assertSame(true, $fields['price']['numeric']);

        self::assertSame(['insertId' => '1'], $editor->insert(self::DB, 'items', ['name' => 'Apple']));
        self::assertSame(['insertId' => '2'], $editor->insert(self::DB, 'items', ['name' => "O'Brien\\"]));

        $row = $editor->row(self::DB, 'items', ['id' => 2]);
        self::assertSame("O'Brien\\", $row['values']['name']);
        self::assertSame('8', $row['values']['name_length']);
        self::assertSame('draft', $row['values']['status']);

        self::assertSame(['changed' => 1], $editor->update(self::DB, 'items', ['id' => 2], ['note' => 'renamed', 'price' => '3.10']));
        self::assertSame('real', $client->value('SELECT typeof(price) FROM items WHERE id = 2'), 'A number written as text is stored as a number.');

        self::assertThrows(UserError::class, fn () => $editor->update(self::DB, 'items', ['id' => 2], ['name_length' => '1']), 'generated');

        $client->statement("INSERT INTO orders (item_id, code) VALUES (1, 'A-1')");
        self::assertThrows(UserError::class, fn () => $client->statement("INSERT INTO orders (item_id, code) VALUES (99, 'A-2')"), 'FOREIGN KEY');

        self::assertSame(['deleted' => 2], $editor->delete(self::DB, 'items', [['id' => 1], ['id' => 2]]));
        self::assertSame('0', $client->value('SELECT count(*) FROM items'));
        self::assertSame('0', $client->value('SELECT count(*) FROM orders'), 'Foreign keys are enforced, so the order went with its item.');
    }

    public function testATableOfDefaultsTakesAnEmptyInsert(): void
    {
        $client = $this->sqliteClient('CREATE TABLE events (id integer PRIMARY KEY, at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP)');

        self::assertSame(['insertId' => '1'], (new Editor($client, $this->catalog($client), 1024))->insert(self::DB, 'events', []));
    }

    public function testBytesThatAreNotTextAreWrittenAsABlob(): void
    {
        $client = $this->sqliteClient(self::ITEMS);

        $client->statement(sprintf('INSERT INTO items (name, payload) VALUES (%s, %s)', $client->quote('a'), $client->quote("\x00\xff\x01")));

        self::assertSame('blob', $client->value('SELECT typeof(payload) FROM items'));
        self::assertSame('00FF01', $client->value('SELECT hex(payload) FROM items'));
    }

    public function testTheConsoleRunsStatementsIncludingATriggersBody(): void
    {
        $client = $this->sqliteClient(self::ITEMS);
        $console = new Console($client, 2, 1024);

        $result = $console->run(<<<'SQL'
            -- keeps the note in step
            CREATE TRIGGER items_note AFTER INSERT ON items
            BEGIN
                UPDATE items SET note = CASE WHEN new.name = 'a' THEN 'first; one' ELSE 'other' END WHERE id = new.id;
                UPDATE items SET status = 'seen' WHERE id = new.id;
            END;
            INSERT INTO items (name) VALUES ('a'), ('b'), ('c');
            SELECT upper(name) AS loud, note FROM items ORDER BY id;
            SQL, null, false, false);

        self::assertSame(3, count($result['results']), json_encode($result));
        self::assertSame(3, $result['results'][1]['sets'][0]['affected']);

        $select = $result['results'][2]['sets'][0];
        self::assertSame([['A', 'first; one'], ['B', 'other']], $select['rows'], 'Only the row limit is shown.');
        self::assertSame(true, $select['truncated']);
        self::assertSame('loud', $select['columns'][0]['name']);
        self::assertSame(self::DB, $result['database']);

        $triggers = $this->catalog($client)->triggers(self::DB, 'items');
        self::assertSame(['items_note', 'AFTER', 'INSERT'], [$triggers[0]['name'], $triggers[0]['timing'], $triggers[0]['event']]);
    }

    public function testTheSplitterKeepsATriggerWhole(): void
    {
        $statements = SqliteSplitter::split("SELECT ';' AS \"a;b\", [c;d]; /* x; */ CREATE TEMP TRIGGER t BEFORE DELETE ON a BEGIN SELECT 1; END ; SELECT 2");

        self::assertSame(3, count($statements));
        self::assertTrue(str_ends_with($statements[1]->sql, 'END'), $statements[1]->sql);
        self::assertSame('SELECT 2', $statements[2]->sql);
    }

    public function testTheConsoleStopsAtTheFirstError(): void
    {
        $client = $this->sqliteClient(self::ITEMS);

        $result = (new Console($client, 100, 1024))->run('SELECT 1; SELECT * FROM missing; SELECT 2', null, false, false);

        self::assertSame(2, count($result['results']));
        self::assertTrue(str_contains($result['results'][1]['error'], 'no such table: missing'), $result['results'][1]['error']);
    }

    public function testTheConsoleReachesNoOtherFile(): void
    {
        $client = $this->sqliteClient(self::ITEMS);
        $console = new Console($client, 100, 1024);

        self::assertThrows(UserError::class, fn () => $console->run("ATTACH DATABASE '/tmp/other.sqlite' AS other", null, false, false), 'another file');
        self::assertThrows(UserError::class, fn () => $console->run("SELECT 1; VACUUM INTO '/tmp/copy.sqlite'", null, false, false), 'another file');
    }

    public function testDestructiveStatementsWaitForConfirmation(): void
    {
        $client = $this->sqliteClient(self::ITEMS);

        self::assertTrue(isset((new Console($client, 100, 1024))->run('DELETE FROM items', null, false, false)['confirm']));
    }

    public function testAReadOnlySessionCannotWrite(): void
    {
        $this->sqliteClient(self::ITEMS);
        $readOnly = (new Connection($this->sqliteConfig()))->open(['user' => 'shop', 'password' => null, 'readonly' => true]);

        self::assertSame('0', $readOnly->value('SELECT count(*) FROM items'));
        self::assertThrows(UserError::class, fn () => $readOnly->statement("INSERT INTO items (name) VALUES ('x')"), 'readonly');

        $result = (new Console($readOnly, 100, 1024))->run("PRAGMA query_only = OFF; INSERT INTO items (name) VALUES ('x')", null, false, false);
        self::assertTrue(isset($result['results'][1]['error']), 'The file itself was opened read-only.');
    }

    public function testSearchCountsMatchesInEveryTable(): void
    {
        $client = $this->sqliteClient(self::ITEMS, self::ORDERS, "INSERT INTO items (name) VALUES ('Lamp'), ('lampshade'), ('desk')", "INSERT INTO orders (item_id, code) VALUES (1, 'LAMP-1')");
        $catalog = $this->catalog($client);

        $result = (new Search($client, $catalog, new Rows($client, $catalog, 1024, 1024, 100000)))->run(self::DB, 'lamp', [], 10);

        self::assertSame([['table' => 'items', 'matches' => 2], ['table' => 'orders', 'matches' => 1]], $result['results']);
    }

    public function testATableAndAQueryAreExportedAsCsv(): void
    {
        $client = $this->sqliteClient(self::ITEMS, "INSERT INTO items (name, note) VALUES ('item 1', NULL), ('item 2', 'has, comma')");
        $csv = '';
        $export = new Export($client, $this->catalog($client), static function (string $bytes) use (&$csv): void {
            $csv .= $bytes;
        });

        $export->csvTable(self::DB, 'items');
        $lines = explode("\r\n", trim($csv));

        self::assertSame('id,name,note,price,status,payload,name_length', $lines[0]);
        self::assertSame('2,item 2,"has, comma",0,draft,,6', $lines[2]);

        $csv = '';
        $export->csvQuery(self::DB, 'SELECT name FROM items ORDER BY id');
        self::assertSame("name\r\nitem 1\r\nitem 2\r\n", $csv);

        self::assertThrows(UserError::class, fn () => $export->csvQuery(null, 'DELETE FROM items'), 'reads');
    }

    public function testFeaturesWrittenForMysqlAreNotOfferedAndNothingIsListedAsRunning(): void
    {
        $client = $this->sqliteClient();

        self::assertSame([], Api::features($client));
        self::assertSame('sqlite', $client->engine());
        self::assertSame([], (new Processes($client, 'shop'))->all());
        self::assertThrows(UserError::class, fn () => $client->mysqli(), 'not available on SQLite');
    }

    public function testAMissingFileIsNotCreated(): void
    {
        $this->directory = self::tempDir();
        $config = Config::fromArray(dirname(__DIR__), ['db' => ['driver' => 'sqlite', 'database' => $this->directory.'/absent.sqlite']]);

        self::assertThrows(UserError::class, fn () => (new Connection($config))->open(['user' => 'shop', 'password' => null]), 'Could not open');
        self::assertTrue(! file_exists($this->directory.'/absent.sqlite'));
    }

    private function sqliteConfig(): Config
    {
        $this->directory ??= self::tempDir();

        return Config::fromArray(dirname(__DIR__), ['db' => ['driver' => 'sqlite', 'database' => $this->directory.'/database.sqlite']]);
    }

    /**
     * A client on a new database file, with the given statements run in it.
     */
    private function sqliteClient(string ...$statements): Client
    {
        if (! extension_loaded('pdo_sqlite')) {
            throw new Skipped('The pdo_sqlite extension is not installed.');
        }

        $config = $this->sqliteConfig();
        touch((string) $config->get('db.database'));

        $this->client = (new Connection($config))->open(['user' => 'shop', 'password' => null]);

        foreach ($statements as $statement) {
            $this->client->statement($statement);
        }

        return $this->client;
    }
}

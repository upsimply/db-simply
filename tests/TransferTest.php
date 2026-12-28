<?php

declare(strict_types=1);

namespace DbSimply\Tests;

use DbSimply\Client;
use DbSimply\Config;
use DbSimply\Env;
use DbSimply\Export;
use DbSimply\Import;
use DbSimply\Session;
use DbSimply\UserError;

/**
 * Export and import, and a dump surviving the round trip between them.
 */
final class TransferTest extends TestCase
{
    public function testCsvQuotesOnlyWhatNeedsIt(): void
    {
        self::assertSame("a,\"b,c\",\"say \"\"hi\"\"\",,\"\",\"x\ny\"\r\n", Export::csvLine(['a', 'b,c', 'say "hi"', null, '', "x\ny"]));
    }

    public function testCsvCanEscapeWhatASpreadsheetWouldRun(): void
    {
        $fields = ['=1+1', '@SUM(A1)', '+x', '-2+3', "\tx", '-5', '+1.5', '1e3', 'a=b', ''];

        self::assertSame("'=1+1,'@SUM(A1),'+x,'-2+3,'\tx,-5,+1.5,1e3,a=b,\"\"\r\n", Export::csvLine($fields, true));
        self::assertSame("=1+1,@SUM(A1),+x,-2+3,\tx,-5,+1.5,1e3,a=b,\"\"\r\n", Export::csvLine($fields), 'Off, values are written as they are.');
    }

    public function testDefinersAreLeftOut(): void
    {
        self::assertSame(
            'CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v` AS select 1',
            Export::withoutDefiner('CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`%` SQL SECURITY DEFINER VIEW `v` AS select 1'),
        );
        self::assertSame(
            'CREATE TRIGGER `t` BEFORE INSERT ON `x` FOR EACH ROW SET NEW.a = 1',
            Export::withoutDefiner('CREATE DEFINER=`acct``1`@`local host` TRIGGER `t` BEFORE INSERT ON `x` FOR EACH ROW SET NEW.a = 1'),
        );
    }

    public function testViewsAreOrderedAfterTheViewsTheyUse(): void
    {
        $statements = ['a' => 'CREATE VIEW `a` AS select * from `b`', 'b' => 'CREATE VIEW `b` AS select * from `c`', 'c' => 'CREATE VIEW `c` AS select 1'];

        self::assertSame(['c', 'b', 'a'], array_keys(Export::viewOrder(
            [['name' => 'a'], ['name' => 'b'], ['name' => 'c']],
            static fn (string $name): string => $statements[$name],
        )));
    }

    public function testImportRefusesWhatItShouldNot(): void
    {
        $dir = self::tempDir();
        $import = new Import($dir, 'owner', 1000, 10);

        self::assertThrows(UserError::class, fn () => $import->start('dump.sql', 1001, 'db'), 'larger');
        self::assertThrows(UserError::class, fn () => $import->start('dump.exe', 10, 'db'), '.sql');
        self::assertThrows(UserError::class, fn () => $import->start('dump.sql', 0, 'db'), 'empty');

        $state = $import->start('dump.sql', 4, 'db');

        self::assertThrows(UserError::class, fn () => $import->append($state['id'], 2, 'ab'), 'out of step');
        self::assertThrows(UserError::class, fn () => $import->append($state['id'], 0, ''), 'nothing');
        self::assertThrows(UserError::class, fn () => $import->append($state['id'], 0, "\x1f\x8b\x08"), 'cannot unpack');
        self::assertThrows(UserError::class, fn () => $import->append('../../etc/passwd', 0, 'ab'), 'Unknown');

        // More waiting to be run than the window holds.
        self::assertThrows(UserError::class, fn () => $import->append($state['id'], 0, str_repeat('a', 11)), 'hold at once');

        // Another session cannot see or drive it.
        self::assertThrows(UserError::class, fn () => (new Import($dir, 'someone else', 1000))->status($state['id']), 'Unknown');
    }

    public function testAPartSentTwiceIsStoredOnce(): void
    {
        $dir = self::tempDir();
        $import = new Import($dir, 'owner', 0);
        $state = $import->start('dump.sql', 100, 'db');

        $state = $import->append($state['id'], 0, 'SELECT 1;', 9);
        $again = $import->append($state['id'], 0, 'SELECT 1;', 9);

        self::assertSame(9, $again['received']);
        self::assertSame(9, $again['backlog']);
        self::assertSame(1, count(glob($dir.'/*.part.*') ?: []));

        $state = $import->append($state['id'], 9, '', null, true);

        self::assertSame(true, $state['complete']);
        self::assertSame(100, $state['sent']);
        self::assertThrows(UserError::class, fn () => $import->append($state['id'], 9, 'SELECT 2;'), 'uploaded already');
    }

    public function testASessionHasOneImportAndTheInstanceHasACeiling(): void
    {
        $dir = self::tempDir();
        $mine = new Import($dir, 'owner', 0, 1000, 1);

        $first = $mine->start('one.sql', 10, 'db');
        $mine->append($first['id'], 0, 'SELECT 1;');
        $second = $mine->start('two.sql', 10, 'db');

        // Starting again took the place of the first, parts and all.
        self::assertThrows(UserError::class, fn () => $mine->status($first['id']), 'Unknown');
        self::assertSame([], glob($dir.'/'.$first['id'].'.*'));
        self::assertSame('running', $mine->status($second['id'])['state']);

        self::assertThrows(UserError::class, fn () => (new Import($dir, 'someone else', 0, 1000, 1))->start('three.sql', 10, 'db'), 'Too many imports');
    }

    public function testTheLargestFileIsHeldAgainstWhatArrives(): void
    {
        $import = new Import(self::tempDir(), 'owner', 10, 1000);
        $state = $import->start('dump.sql', 5, 'db');

        $import->append($state['id'], 0, 'SELECT 1;');
        $error = self::assertThrows(UserError::class, fn () => $import->append($state['id'], 9, '--'), 'larger');

        self::assertSame(413, $error->status);
        self::assertSame(9, $import->status($state['id'])['received']);
    }

    public function testEveryImportTogetherHasACeilingOnDisk(): void
    {
        $dir = self::tempDir();
        $mine = new Import($dir, 'owner', 0, 1000, 0, 20);
        $theirs = new Import($dir, 'someone else', 0, 1000, 0, 20);

        $first = $mine->start('one.sql', 100, 'db');
        $mine->append($first['id'], 0, str_repeat('a', 15));

        $second = $theirs->start('two.sql', 100, 'db');
        $error = self::assertThrows(UserError::class, fn () => $theirs->append($second['id'], 0, str_repeat('b', 6)), 'room');

        self::assertSame(429, $error->status);
        self::assertTrue($error->retryAfter !== null, 'The page waits and sends the part again.');
        self::assertSame(0, $theirs->status($second['id'])['received']);

        $theirs->append($second['id'], 0, str_repeat('b', 5));
        $mine->cancel($first['id']);
        $theirs->append($second['id'], 5, str_repeat('b', 15));

        self::assertSame(20, $theirs->status($second['id'])['received']);
    }

    public function testAnImportIsItsAccountsWhoeverSignsInToIt(): void
    {
        $dir = self::tempDir();
        $config = Config::fromArray($dir, ['import' => ['dir' => $dir], 'session' => ['save_path' => $dir]]);
        $account = static fn (string $user): string => (new Session($config))->account(['user' => $user, 'label' => 'Acme', 'account' => 'h014.main']);

        $state = Import::fromConfig($config, $account('login_1'))->start('one.sql', 10, 'db');
        Import::fromConfig($config, $account('login_1'))->append($state['id'], 0, 'SELECT 1;');
        $other = (new Import($dir, 'someone else', 0))->start('two.sql', 10, 'db');

        // The next sign-on, as another user, finds the account's import.
        $again = Import::fromConfig($config, $account('login_2'));
        self::assertSame(9, $again->status($state['id'])['received']);

        self::assertSame(1, $again->discard());
        self::assertSame([], glob($dir.'/'.$state['id'].'.*'));
        self::assertSame('running', (new Import($dir, 'someone else', 0))->status($other['id'])['state']);
    }

    public function testCancellingWaitsForTheRequestThatIsRunningTheImport(): void
    {
        $dir = self::tempDir();
        $import = new Import($dir, 'owner', 0);
        $state = $import->start('dump.sql', 10, 'db');
        $import->append($state['id'], 0, 'SELECT 1;');

        // Another process holds the import's lock, as a request running it does.
        $holder = proc_open(
            [PHP_BINARY, '-r', '$lock = fopen($argv[1], "c"); flock($lock, LOCK_EX); echo "held\n"; usleep(600000); touch($argv[2]);', $dir.'/'.$state['id'].'.lock', $dir.'/'.$state['id'].'.json'],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertTrue(is_resource($holder));
        self::assertSame("held\n", fgets($pipes[1]));

        $started = microtime(true);
        $import->cancel($state['id']);

        self::assertTrue(microtime(true) - $started > 0.3, 'Cancelling must not go ahead of a request still running the import.');
        self::assertSame([], glob($dir.'/'.$state['id'].'.*'), 'What the running request saved at its end is removed too.');

        proc_close($holder);
    }

    public function testImportsNobodyIsDrivingAreRemoved(): void
    {
        $dir = self::tempDir();
        $import = new Import($dir, 'owner', 0, 1000, 0, 0, 600);
        $now = time();

        $state = $import->start('dump.sql', 10, 'db');
        $import->append($state['id'], 0, 'SELECT 1;');

        // Files left without a state, by a request that lost a race with a cancel.
        $orphan = $dir.'/'.str_repeat('0', 32).'.lock';
        touch($orphan, $now - 601);

        $import->prune($now + 600);
        self::assertSame('running', $import->status($state['id'])['state']);
        self::assertTrue(! is_file($orphan));

        // Each part moves the time the import was last heard from.
        touch($dir.'/'.$state['id'].'.json', $now - 300);
        $import->append($state['id'], 9, 'SELECT 2;');
        $import->prune($now + 400);
        self::assertSame(18, $import->status($state['id'])['received']);

        $import->prune($now + 700);
        self::assertSame([], glob($dir.'/*'));
    }

    public function testImportsAreSizedByTheConfiguration(): void
    {
        $config = Config::fromArray(self::tempDir(), []);

        self::assertSame(8, $config->int('import.max_concurrent'));
        self::assertSame(2147483648, $config->int('import.max_total_bytes'));
        self::assertSame(1800, $config->int('import.stale_seconds'));
        self::assertSame(
            ['import' => ['max_total_bytes' => 1024, 'stale_seconds' => 900]],
            Env::overrides(null, ['DB_SIMPLY_IMPORT_MAX_TOTAL_BYTES' => '1024', 'DB_SIMPLY_IMPORT_STALE_SECONDS' => '900']),
        );
    }

    public function testADumpSurvivesTheRoundTrip(): void
    {
        $client = $this->client(...self::schema());
        $db = $this->database();

        $client->query("INSERT INTO b_parent (id, label) VALUES (1, 'one'), (2, 'two')");
        $client->query("INSERT INTO a_child (id, parent_id) VALUES (1, 1), (2, 2), (3, 1)");
        $client->query(sprintf(
            "INSERT INTO kinds (id, txt, bin, flag, js, amount, stamp, created, nothing) VALUES
             (1, %s, 0x00FF10, b'1', '{\"a\": [1, 2]}', 12.50, '2026-01-02 03:04:05', '2026-01-02 03:04:05', NULL),
             (2, '', '', b'0', NULL, -0.01, '2030-12-31 23:59:59', '1999-01-01 00:00:00', NULL)",
            $client->quote("it's \"quoted\"; with -- dashes /* and */ \\ backslash, émoji 🎉, and a\nnewline"),
        ));
        $client->query('INSERT INTO kinds (id, txt) VALUES '.implode(', ', array_map(static fn (int $i): string => "({$i}, REPEAT('x', 5000))", range(3, 400))));

        $snapshot = self::snapshot($client);

        $dump = '';
        (new Export($client, $this->catalog($client), static function (string $bytes) use (&$dump): void {
            $dump .= $bytes;
        }))->sql($db, [], true, true);

        self::assertTrue(! str_contains($dump, 'DEFINER='), 'Definers are left out of the dump.');
        self::assertTrue(substr_count($dump, 'INSERT INTO `kinds`') > 1, 'Long tables are split into several INSERTs.');

        // Start from nothing, then import the dump as the page sends it: in
        // parts, each run a statement at a time before the next arrives, and
        // every slice on a new connection, as in production.
        $client = $this->client();
        $dir = self::tempDir();
        $import = new Import($dir, 'owner', 0);
        $parts = str_split($dump, 7000);
        $state = $import->start('backup.sql', strlen($dump), $db);
        $runs = 0;
        $held = 0;

        $slice = function () use (&$state, &$runs, $import): void {
            $connection = $this->freshClient();
            $state = $import->run($state['id'], $connection, 0.0);
            $connection->close();
            $runs++;

            self::assertTrue($state['state'] !== 'failed', 'The import failed: '.json_encode($state['error']));
        };

        foreach ($parts as $index => $part) {
            $state = $import->append($state['id'], $state['received'], $part, $state['received'] + strlen($part), $index === count($parts) - 1);

            // Run until nothing more can be: what is left is a statement
            // the next part finishes.
            do {
                $before = $state['offset'];
                $slice();
            } while ($state['state'] === 'running' && $state['offset'] > $before);

            $held = max($held, array_sum(array_map(filesize(...), glob($dir.'/*.part.*') ?: [])));
        }

        while ($state['state'] !== 'done' && $runs < 5000) {
            $slice();
        }

        self::assertSame('done', $state['state']);
        self::assertTrue($runs > 10, 'The import ran in many slices.');
        self::assertTrue($held < strlen($dump) * 0.75, sprintf('Only a window of the file was ever on disk, not the file: %d of %d bytes were.', $held, strlen($dump)));
        self::assertSame($snapshot, self::snapshot($client));
        self::assertSame([], glob($dir.'/*'), 'A finished import leaves nothing behind.');
    }

    public function testAFailedStatementCanBeSkipped(): void
    {
        $client = $this->client('CREATE TABLE t (id INT PRIMARY KEY)');
        $import = new Import(self::tempDir(), 'owner', 1024 * 1024);
        $sql = "INSERT INTO t VALUES (1);\nINSERT INTO t VALUES (1);\nINSERT INTO t VALUES (2);\n";

        $state = $import->start('dump.sql', strlen($sql), $this->database());
        $state = $import->append($state['id'], 0, $sql, strlen($sql), true);
        $state = $import->run($state['id'], $client, 30.0);

        self::assertSame('failed', $state['state']);
        self::assertSame(2, $state['error']['line']);
        self::assertTrue(str_contains($state['error']['message'], 'Duplicate'));
        self::assertSame(true, $state['canSkip']);

        $import->skip($state['id']);
        $state = $import->run($state['id'], $client, 30.0);

        self::assertSame('done', $state['state']);
        self::assertSame('1,2', $client->value('SELECT GROUP_CONCAT(id ORDER BY id) FROM t'));
    }

    public function testCsvExportOfATableAndAQuery(): void
    {
        $client = $this->client('CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(20) NULL)');
        $client->query("INSERT INTO t VALUES (1, 'a,b'), (2, NULL), (3, '')");

        $csv = '';
        $export = new Export($client, $this->catalog($client), static function (string $bytes) use (&$csv): void {
            $csv .= $bytes;
        });

        $export->csvTable($this->database(), 't', '`id` < 3');
        self::assertSame("id,name\r\n1,\"a,b\"\r\n2,\r\n", $csv);

        $csv = '';
        $export->csvQuery($this->database(), 'SELECT COUNT(*) AS n FROM t');
        self::assertSame("n\r\n3\r\n", $csv);

        self::assertThrows(UserError::class, fn () => $export->csvQuery($this->database(), 'DELETE FROM t'), 'reads');
        self::assertThrows(UserError::class, fn () => $export->csvQuery($this->database(), 'SELECT 1; SELECT 2'), 'one statement');
    }

    public function testAReadOnlySessionCannotWriteThroughAnExportedQuery(): void
    {
        $this->client(
            'CREATE TABLE t (id INT PRIMARY KEY)',
            'CREATE FUNCTION sneak() RETURNS INT MODIFIES SQL DATA BEGIN INSERT INTO t VALUES (1); RETURN 1; END',
        );

        // A SELECT passes the statement check, but the function it calls
        // writes: the read-only connection is what stops it.
        $target = $this->target();
        $readOnly = (new \DbSimply\Connection($this->config()))->open(['user' => $target['user'], 'password' => $target['password'], 'readonly' => true]);
        $export = new Export($readOnly, $this->catalog($readOnly), static function (string $bytes): void {});

        try {
            self::assertThrows(UserError::class, fn () => $export->csvQuery($this->database(), 'SELECT sneak()'));
            self::assertThrows(UserError::class, fn () => $readOnly->query('INSERT INTO t VALUES (2)'));
        } finally {
            $readOnly->close();
        }

        self::assertSame('0', $this->client?->value('SELECT COUNT(*) FROM t'));
    }

    /**
     * @return list<string>
     */
    private static function schema(): array
    {
        return [
            // The child sorts first, so its rows are dumped before the rows
            // they point to: only FOREIGN_KEY_CHECKS = 0, replayed into every
            // slice of the import, lets them in.
            'CREATE TABLE b_parent (id INT PRIMARY KEY, label VARCHAR(20) NOT NULL) ENGINE=InnoDB',
            'CREATE TABLE a_child (id INT PRIMARY KEY, parent_id INT NOT NULL, CONSTRAINT fk_parent FOREIGN KEY (parent_id) REFERENCES b_parent (id)) ENGINE=InnoDB',
            "CREATE TABLE kinds (
                id INT PRIMARY KEY,
                txt TEXT NULL,
                bin VARBINARY(20) NULL,
                flag BIT(1) NULL,
                js JSON NULL,
                amount DECIMAL(10, 2) NULL,
                stamp TIMESTAMP NULL,
                created DATETIME NULL,
                nothing VARCHAR(5) NULL,
                txt_length INT AS (CHAR_LENGTH(txt)) STORED
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'CREATE TRIGGER kinds_amount BEFORE INSERT ON kinds FOR EACH ROW BEGIN IF NEW.amount IS NULL THEN SET NEW.amount = 0; END IF; END',
            'CREATE VIEW parent_labels AS SELECT label FROM b_parent',
            'CREATE VIEW a_labels AS SELECT label FROM parent_labels',
            "CREATE FUNCTION label_of(x INT) RETURNS VARCHAR(20) READS SQL DATA BEGIN DECLARE l VARCHAR(20); SELECT label INTO l FROM b_parent WHERE id = x; RETURN CONCAT(l, ';'); END",
            'CREATE PROCEDURE bump(IN by_amount DECIMAL(10, 2)) BEGIN UPDATE kinds SET amount = amount + by_amount WHERE id = 1; END',
            'CREATE EVENT tidy ON SCHEDULE EVERY 1 HOUR DISABLE DO DELETE FROM kinds WHERE id > 1000',
        ];
    }

    /**
     * Every table's rows, and every object's name, in a comparable form.
     *
     * @return array<string, mixed>
     */
    private static function snapshot(Client $client): array
    {
        $client->query("SET time_zone = '+00:00'");
        $snapshot = [];

        foreach ($client->select('SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME') as $table) {
            $name = '`'.$table['name'].'`';
            $snapshot[$table['type'].' '.$table['name']] = $client->select("SELECT * FROM {$name} ORDER BY 1");
        }

        $snapshot['triggers'] = $client->select('SELECT TRIGGER_NAME, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()');
        $snapshot['routines'] = $client->select('SELECT ROUTINE_NAME, ROUTINE_TYPE, ROUTINE_DEFINITION FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() ORDER BY ROUTINE_NAME');
        $snapshot['events'] = $client->select('SELECT EVENT_NAME, EVENT_DEFINITION, STATUS FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE()');
        $snapshot['label'] = $client->value('SELECT label_of(1)');

        return $snapshot;
    }

    private function freshClient(): Client
    {
        $target = $this->target();
        return (new \DbSimply\Connection($this->config()))->open(['user' => $target['user'], 'password' => $target['password']]);
    }
}

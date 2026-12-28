<?php

declare(strict_types=1);

namespace DbSimply\Tests;

use DbSimply\AccountLimit;
use DbSimply\Api;
use DbSimply\Catalog;
use DbSimply\Codec;
use DbSimply\Config;
use DbSimply\Connection;
use DbSimply\Env;
use DbSimply\Formatter;
use DbSimply\Identifier;
use DbSimply\Serialized;
use DbSimply\Session;
use DbSimply\SignOnThrottle;
use DbSimply\TokenStore;
use DbSimply\UserError;
use RuntimeException;

/**
 * Everything that needs no database.
 */
final class UnitTest extends TestCase
{
    public function testCellsCarryTextBinaryNullAndTruncation(): void
    {
        self::assertSame(null, Codec::cell(null));
        self::assertSame('plain', Codec::cell('plain'));
        self::assertSame(['$b64' => base64_encode("\x00\xff")], Codec::cell("\x00\xff"));
        self::assertSame(['$t' => 'abc', 'len' => 10], Codec::cell('abc', 10));
        self::assertSame(['$b64' => base64_encode("\x00a"), 'len' => 10], Codec::cell("\x00a", 10));

        // A cut through "é" (two bytes) stays text, minus the half character.
        [$preview, $length] = Codec::preview('aé', 2);
        self::assertSame(['$t' => 'a', 'len' => 3], Codec::cell($preview, $length));
    }

    public function testDecodeRefusesTruncatedValues(): void
    {
        self::assertSame("\x00\xff", Codec::decode(['$b64' => base64_encode("\x00\xff")]));
        self::assertSame('12', Codec::decode(12));
        self::assertSame(null, Codec::decode(null));
        self::assertThrows(UserError::class, fn () => Codec::decode(['$t' => 'abc', 'len' => 10]));
        self::assertThrows(UserError::class, fn () => Codec::decode(['$b64' => 'YQ==', 'len' => 10]));
    }

    public function testIdentifiersAreQuotedWithDoubledBackticks(): void
    {
        self::assertSame('`wp_posts`', Identifier::quote('wp_posts'));
        self::assertSame('`a``b`', Identifier::quote('a`b'));
        self::assertSame('`db`.`t`', Identifier::qualified('db', 't'));
        self::assertThrows(UserError::class, fn () => Identifier::quote(''));
        self::assertThrows(UserError::class, fn () => Identifier::quote("a\0b"));
        self::assertThrows(UserError::class, fn () => Identifier::quote(str_repeat('x', 65)));
    }

    public function testEnvironmentOverridesDotEnvAndListsAreSplit(): void
    {
        $dir = self::tempDir();
        file_put_contents($dir.'/.env', "DB_SIMPLY_DB_PORT=3307\nDB_SIMPLY_DB_HOST=file-host\nDB_SIMPLY_TOKEN_DIR=\nDB_SIMPLY_SESSION_SECURE=false\nDB_SIMPLY_HIDDEN_DATABASES=mysql, sys\n");

        $config = Config::fromArray($dir, Env::overrides($dir.'/.env', ['DB_SIMPLY_DB_HOST' => 'env-host']));

        self::assertSame('env-host', $config->get('db.host'));
        self::assertSame(3307, $config->get('db.port'));
        self::assertSame(false, $config->get('session.secure'));
        self::assertSame(['mysql', 'sys'], $config->get('hidden_databases'));
        self::assertSame($dir.'/storage/sso-tokens', $config->get('sso.token_dir'));
    }

    public function testHomeComesFromTheRealEnvironmentOnly(): void
    {
        $dir = self::tempDir();

        self::assertSame('/app', Env::home('/app', []));
        self::assertSame(realpath($dir), Env::home('/app', ['DB_SIMPLY_HOME' => $dir.'/']));
        self::assertThrows(RuntimeException::class, fn () => Env::home('/app', ['DB_SIMPLY_HOME' => $dir.'/missing']), 'not a directory');
    }

    public function testTokenIsSpentOnFirstUse(): void
    {
        $dir = self::tempDir();
        $token = bin2hex(random_bytes(32));
        file_put_contents($dir.'/'.$token, json_encode(['user' => 'acct', 'password' => 'secret', 'database' => 'acct_shop', 'label' => 'Acme', 'readonly' => true]));

        $store = new TokenStore($dir, 60);

        self::assertSame(
            ['user' => 'acct', 'password' => 'secret', 'database' => 'acct_shop', 'label' => 'Acme', 'readonly' => true, 'account' => null, 'target' => null, 'driver' => null],
            $store->consume($token),
        );
        self::assertThrows(UserError::class, fn () => $store->consume($token), 'already been used');
        self::assertSame([], glob($dir.'/*'));
    }

    public function testTokenNeedsAUserAndDefaultsTheRest(): void
    {
        self::assertSame(
            ['user' => 'acct', 'password' => null, 'database' => null, 'label' => 'acct', 'readonly' => false, 'account' => null, 'target' => null, 'driver' => null],
            TokenStore::validate(['user' => 'acct', 'readonly' => 'yes', 'host' => 'elsewhere']),
        );
        self::assertThrows(UserError::class, fn () => TokenStore::validate(['password' => 'x']));
        self::assertThrows(UserError::class, fn () => (new TokenStore(self::tempDir(), 60))->consume('../'.str_repeat('a', 40)));
    }

    public function testABoundTokenIsSpentOnlyByTheBrowserHoldingItsProof(): void
    {
        $dir = self::tempDir();
        $proof = bin2hex(random_bytes(32));
        $issue = static function (array $payload) use ($dir): string {
            $token = bin2hex(random_bytes(32));
            file_put_contents($dir.'/'.$token, json_encode(['user' => 'acct', ...$payload]));

            return $token;
        };

        $store = new TokenStore($dir, 60);

        self::assertSame('acct', $store->consume($issue(['binding' => TokenStore::binding($proof)]), $proof)['user']);

        // Someone else's link, opened in a browser without the proof, or with another one.
        $foreign = $issue(['binding' => TokenStore::binding($proof)]);
        self::assertThrows(UserError::class, fn () => $store->consume($foreign), 'another browser');
        self::assertThrows(UserError::class, fn () => $store->consume($foreign, $proof), 'already been used');
        self::assertThrows(UserError::class, fn () => $store->consume($issue(['binding' => TokenStore::binding($proof)]), bin2hex(random_bytes(32))), 'another browser');
        self::assertThrows(UserError::class, fn () => $store->consume($issue(['binding' => ['x']]), $proof), 'another browser');

        // Unbound tokens work until binding is required.
        self::assertSame('acct', $store->consume($issue([]))['user']);
        self::assertThrows(UserError::class, fn () => (new TokenStore($dir, 60, true))->consume($issue([]), $proof), 'not issued to a browser');
        self::assertSame([], glob($dir.'/*'));
    }

    public function testSignOnStartsWithAProofOnlyThisBrowserHolds(): void
    {
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false]]));

        self::assertSame(null, $session->signOnProof());

        $binding = $session->startSignOn();
        $proof = $session->signOnProof();

        self::assertTrue($proof !== null && TokenStore::binding($proof) === $binding);
        self::assertTrue(! str_contains($binding, (string) $proof), 'The panel sees the hash, never the proof.');

        $_COOKIE['DbSimplySessionSignOn'] = 'not a proof';
        self::assertSame(null, $session->signOnProof());
        unset($_COOKIE['DbSimplySessionSignOn']);
    }

    public function testAnAddressWhoseSignOnsKeepFailingIsTurnedAwayForTheWindow(): void
    {
        $dir = self::tempDir().'/throttle';
        $throttle = new SignOnThrottle($dir, 3, 300);
        $now = 1_800_000_000;

        self::assertSame(null, $throttle->retryAfter('203.0.113.7', $now));

        $throttle->hit('203.0.113.7', $now);
        $throttle->hit('203.0.113.7', $now + 10);
        self::assertSame(null, $throttle->retryAfter('203.0.113.7', $now + 10));

        $throttle->hit('203.0.113.7', $now + 20);
        self::assertSame(280, $throttle->retryAfter('203.0.113.7', $now + 20));

        // Another address is not held back for it.
        self::assertSame(null, $throttle->retryAfter('203.0.113.8', $now + 20));

        // Free again once the oldest failure has aged out, and held again by
        // the next one while the other two still count.
        self::assertSame(null, $throttle->retryAfter('203.0.113.7', $now + 300));
        $throttle->hit('203.0.113.7', $now + 300);
        self::assertSame(10, $throttle->retryAfter('203.0.113.7', $now + 300));

        // Records nobody has added to within the window are removed.
        touch($dir.'/'.SignOnThrottle::key('203.0.113.7'), $now);
        $throttle->prune($now + 301);
        self::assertSame([], glob($dir.'/*'));
    }

    public function testAnIpv6ClientIsCountedByItsNetworkAndTheLimiterCanBeOff(): void
    {
        $dir = self::tempDir().'/throttle';
        $throttle = new SignOnThrottle($dir, 1, 60);

        $throttle->hit('2001:db8:1:2::1', 1_800_000_000);

        self::assertTrue($throttle->retryAfter('2001:db8:1:2:ffff::9', 1_800_000_000) !== null, 'One /64 must not get a fresh allowance per address.');
        self::assertSame(null, $throttle->retryAfter('2001:db8:1:3::1', 1_800_000_000));
        self::assertTrue(preg_match('/^[a-f0-9]{64}$/', SignOnThrottle::key('../../etc/passwd')) === 1);

        $off = new SignOnThrottle(self::tempDir().'/off', 0, 60);
        $off->hit('203.0.113.7');
        self::assertSame(null, $off->retryAfter('203.0.113.7'));
        self::assertTrue(! is_dir(dirname($dir).'/off') || glob(dirname($dir).'/off/*') === []);
    }

    public function testExpiredTokenIsRejectedAndRemoved(): void
    {
        $dir = self::tempDir();
        $token = bin2hex(random_bytes(32));
        file_put_contents($dir.'/'.$token, json_encode(['user' => 'acct']));
        touch($dir.'/'.$token, time() - 120);

        self::assertThrows(UserError::class, fn () => (new TokenStore($dir, 60))->consume($token), 'expired');
        self::assertSame([], glob($dir.'/*'));
    }

    public function testSessionKeepsThePasswordEncryptedUnderTheCookieKey(): void
    {
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false]]));

        $session->signIn(['user' => 'acct', 'password' => 'hunter2', 'database' => null, 'label' => 'Acme', 'readonly' => false]);

        self::assertSame(null, $_SESSION['grant']['password']);
        self::assertTrue(! str_contains(serialize($_SESSION), 'hunter2'), 'The password must not be stored in the session in the clear.');
        self::assertSame('hunter2', $session->grant()['password'] ?? null);

        // Without the key cookie, the session is worthless.
        unset($_COOKIE['DbSimplySessionKey']);
        self::assertSame(null, $session->grant());

        session_write_close();
    }

    public function testAVisitorWithoutASessionCookieLeavesNoSessionFile(): void
    {
        $dir = self::tempDir();
        $config = Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false, 'slots' => true]]);
        $grant = ['user' => 'acct', 'password' => 'hunter2', 'database' => null, 'label' => 'Acme', 'readonly' => false];
        $slot = Session::slotFor($grant);

        // Another account's cookie, and the proof of a sign-on under way,
        // are not this slot's session.
        $_COOKIE['DbSimplySession-'.str_repeat('0', 16)] = 'someone-elses';
        $_COOKIE['DbSimplySessionSignOn'] = bin2hex(random_bytes(32));

        foreach ([new Session($config), new Session($config, $slot)] as $session) {
            self::assertSame(null, $session->grant());
            self::assertSame('', $session->csrf());
            self::assertTrue(! $session->verifyCsrf(''));
            $session->signOut();
        }

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], glob($dir.'/*'));

        (new Session($config, $slot))->signIn($grant);
        session_write_close();

        self::assertSame(1, count(glob($dir.'/sess_*') ?: []));
        self::assertSame('1', ini_get('session.gc_probability'), 'Expired session files must be collected by PHP itself.');
        self::assertSame('100', ini_get('session.gc_divisor'));

        // The request that carries the slot's cookie reads the session back.
        $_COOKIE['DbSimplySession-'.$slot] = session_id();
        self::assertSame('hunter2', (new Session($config, $slot))->grant()['password'] ?? null);
        session_write_close();

        unset($_COOKIE['DbSimplySession-'.str_repeat('0', 16)], $_COOKIE['DbSimplySessionSignOn'], $_COOKIE['DbSimplySession-'.$slot], $_COOKIE['DbSimplySessionKey-'.$slot]);
        session_name('DbSimplySession');
    }

    public function testAnAccountIsHeldToSoManyRequestsOfAKindAtOnce(): void
    {
        $dir = self::tempDir().'/locks';
        $requests = [new AccountLimit($dir), new AccountLimit($dir), new AccountLimit($dir)];

        self::assertTrue($requests[0]->acquire('acct-one', AccountLimit::REQUESTS, 2));
        self::assertTrue($requests[1]->acquire('acct-one', AccountLimit::REQUESTS, 2));
        self::assertTrue(! $requests[2]->acquire('acct-one', AccountLimit::REQUESTS, 2), 'A third request of the account must be refused.');

        // Another kind of request, and another account, have places of their own.
        self::assertTrue($requests[2]->acquire('acct-one', AccountLimit::EXPORTS, 1));
        self::assertTrue($requests[2]->acquire('acct-two', AccountLimit::REQUESTS, 2));
        self::assertTrue(! (new AccountLimit($dir))->acquire('acct-one', AccountLimit::EXPORTS, 1));

        // A request that ended has given its place back.
        $requests[0]->release();
        self::assertTrue((new AccountLimit($dir))->acquire('acct-one', AccountLimit::REQUESTS, 2));

        // 0 switches a limit off, and leaves no file behind.
        $off = self::tempDir().'/off';
        self::assertTrue((new AccountLimit($off))->acquire('acct-one', AccountLimit::REQUESTS, 0));
        self::assertTrue(! is_dir($off));

        // Where the directory cannot be used, nothing is held back.
        $file = self::tempDir().'/file';
        touch($file);
        self::assertTrue((new AccountLimit($file.'/locks'))->acquire('acct-one', AccountLimit::EXPORTS, 1));
        self::assertTrue((new AccountLimit($file.'/locks'))->acquire('acct-one', AccountLimit::EXPORTS, 1));
    }

    public function testTheApiTurnsARequestAwayWhileTheAccountsPlacesAreTaken(): void
    {
        $dir = self::tempDir();
        // An SQLite file that is not there: a request that is let in gets as
        // far as opening the database, and no further.
        $config = Config::fromArray($dir, [
            'db' => ['driver' => 'sqlite', 'database' => $dir.'/missing.db'],
            'session' => ['save_path' => $dir.'/sessions', 'secure' => false],
            'limits' => ['concurrent_requests' => 1, 'concurrent_queries' => 1],
        ]);
        mkdir($dir.'/sessions');

        $grant = ['user' => 'acct', 'password' => null, 'database' => null, 'label' => 'Acme', 'readonly' => false];
        $session = new Session($config);
        $session->signIn($grant);
        $csrf = $session->csrf();
        // What the browser sends back on every later request.
        $_COOKIE[session_name()] = session_id();
        $api = new Api($config, $session, new Connection($config));

        $other = new AccountLimit($dir.'/storage/locks');
        self::assertTrue($other->acquire($session->account($grant), AccountLimit::REQUESTS, 1));

        $error = self::assertThrows(UserError::class, fn () => $api->handle('GET', 'tables', [], []), 'busy with your other requests');
        self::assertSame([429, 1], [$error->status, $error->retryAfter]);

        // The console is counted on its own, and a request that ended has
        // given its place back: neither is turned away here.
        foreach ([1, 2] as $attempt) {
            self::assertSame(503, self::assertThrows(UserError::class, fn () => $api->handle('POST', 'query', [], ['sql' => 'SELECT 1'], $csrf))->status);
        }

        self::assertTrue($other->acquire($session->account($grant), AccountLimit::QUERIES, 1));
        $error = self::assertThrows(UserError::class, fn () => $api->handle('POST', 'query', [], ['sql' => 'SELECT 1'], $csrf), 'still running your other queries');
        self::assertSame(429, $error->status);

        $other->release();
        self::assertSame(503, self::assertThrows(UserError::class, fn () => $api->handle('GET', 'tables', [], []))->status);

        session_write_close();
        unset($_COOKIE[session_name()]);
    }

    public function testLockFilesAreNamedByAHashAndThoseLeftUnusedAreRemoved(): void
    {
        $dir = self::tempDir().'/locks';
        $held = new AccountLimit($dir);
        $ended = new AccountLimit($dir);

        self::assertTrue($held->acquire('../../etc/passwd', AccountLimit::REQUESTS, 3));
        self::assertTrue($ended->acquire('acct-two', AccountLimit::REQUESTS, 3));
        $ended->release();

        $files = glob($dir.'/*') ?: [];
        self::assertSame(2, count($files));

        foreach ($files as $file) {
            self::assertTrue(preg_match('/^[a-f0-9]{32}\.[0-9]+$/', basename($file)) === 1, basename($file));
        }

        // Nothing is removed within the day, and never a file a request holds.
        $ended->prune();
        self::assertSame(2, count(glob($dir.'/*') ?: []));

        $ended->prune(time() + 2 * 86400);
        self::assertSame(1, count(glob($dir.'/*') ?: []));
        self::assertTrue(! (new AccountLimit($dir))->acquire('../../etc/passwd', AccountLimit::REQUESTS, 1));
    }

    public function testAnAccountIsItsSlotOrItsUserAndLabelNeverItsTarget(): void
    {
        $dir = self::tempDir();
        $config = Config::fromArray($dir, ['session' => ['save_path' => $dir]]);
        $grant = ['user' => 'acct', 'label' => 'Acme', 'target' => 'first-sign-on'];

        $account = (new Session($config))->account($grant);

        self::assertSame(Session::slotFor($grant), $account);
        self::assertSame($account, (new Session($config))->account([...$grant, 'target' => 'second-sign-on']));
        self::assertTrue($account !== (new Session($config))->account([...$grant, 'label' => 'Other']));
        self::assertSame('0123456789abcdef', (new Session($config, '0123456789abcdef'))->account($grant));
    }

    public function testATokensAccountNamesTheSlotWhateverUserSignsOn(): void
    {
        $dir = self::tempDir();
        $config = Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false]]);
        $first = TokenStore::validate(['user' => 'login_1', 'label' => 'Acme', 'account' => 'h014.main']);
        $second = TokenStore::validate(['user' => 'login_2', 'label' => 'Acme again', 'account' => 'h014.main']);

        self::assertSame('h014.main', $first['account']);
        self::assertSame(Session::slotFor($first), Session::slotFor($second));
        self::assertSame((new Session($config))->account($first), (new Session($config))->account($second));
        self::assertTrue(Session::slotFor($first) !== Session::slotFor([...$second, 'account' => 'h015.main']));

        // Without one the account is the user and label, as it was.
        $plain = TokenStore::validate(['user' => 'acct', 'label' => 'Acme']);
        self::assertSame(substr(hash('sha256', "acct\nAcme"), 0, 16), Session::slotFor($plain));
        self::assertTrue(Session::slotFor($plain) !== Session::slotFor([...$plain, 'account' => 'acct']));

        // One that is not a name is refused, never dropped.
        foreach (['', 'two words', '../other', "name\n", str_repeat('a', 65), ['a'], 42] as $account) {
            self::assertThrows(UserError::class, fn () => TokenStore::validate(['user' => 'acct', 'account' => $account]), 'Invalid sign-on link');
        }

        // The session keeps it for the requests that follow.
        $session = new Session($config);
        $session->signIn($first);
        self::assertSame('h014.main', $session->grant()['account'] ?? null);

        session_write_close();
        unset($_COOKIE['DbSimplySessionKey']);
    }

    public function testARequestMadeFromInsideAnotherSitesPageIsNotASignOn(): void
    {
        self::assertTrue(SignOnThrottle::isForeignSubrequest('cross-site', 'no-cors'));
        self::assertTrue(SignOnThrottle::isForeignSubrequest('Cross-Site', 'cors'));
        self::assertTrue(SignOnThrottle::isForeignSubrequest('cross-site', null));

        // The panel sending the browser here is how sign-on works.
        self::assertTrue(! SignOnThrottle::isForeignSubrequest('cross-site', 'navigate'));
        self::assertTrue(! SignOnThrottle::isForeignSubrequest('same-site', 'no-cors'));
        self::assertTrue(! SignOnThrottle::isForeignSubrequest('same-origin', 'cors'));
        self::assertTrue(! SignOnThrottle::isForeignSubrequest('none', 'navigate'));
        // A client that sends neither header is not a browser on someone's page.
        self::assertTrue(! SignOnThrottle::isForeignSubrequest(null, null));
    }

    public function testAnIpv4AddressWrittenAsIpv6IsCountedAsItself(): void
    {
        self::assertSame(SignOnThrottle::key('192.0.2.1'), SignOnThrottle::key('::ffff:192.0.2.1'));
        self::assertSame(SignOnThrottle::key('192.0.2.1'), SignOnThrottle::key('::ffff:c000:201'));
        self::assertTrue(SignOnThrottle::key('::ffff:192.0.2.1') !== SignOnThrottle::key('::ffff:203.0.113.99'));
        self::assertTrue(SignOnThrottle::key('::ffff:192.0.2.1') !== SignOnThrottle::key('::1'));

        $throttle = new SignOnThrottle(self::tempDir().'/throttle', 1, 60);
        $throttle->hit('::ffff:192.0.2.1', 1_800_000_000);

        self::assertTrue($throttle->retryAfter('192.0.2.1', 1_800_000_000) !== null);
        self::assertSame(null, $throttle->retryAfter('::ffff:203.0.113.99', 1_800_000_000), 'One failing IPv4 address must not hold back every other.');
    }

    public function testATokenIsToldByItsShapeBeforeItIsLookedFor(): void
    {
        self::assertTrue(TokenStore::isWellFormed(bin2hex(random_bytes(32))));

        foreach (['', 'abc', str_repeat('g', 64), '../'.str_repeat('a', 40), str_repeat('a', 129)] as $token) {
            self::assertTrue(! TokenStore::isWellFormed($token));
        }
    }

    public function testSecureSessionCookiesCannotBeSetFromASiblingSubdomain(): void
    {
        $dir = self::tempDir();
        $session = new Session(Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => true]]));

        $session->signIn(['user' => 'acct', 'password' => 'hunter2', 'database' => null, 'label' => 'Acme', 'readonly' => false]);

        self::assertSame('__Host-DbSimplySession', session_name());
        self::assertTrue(isset($_COOKIE['__Host-DbSimplySessionKey']));
        self::assertSame('', session_get_cookie_params()['domain']);

        session_write_close();
        session_name('DbSimplySession');
    }

    public function testTokenNamesItsTargetByAnIdentifierNeverAPath(): void
    {
        $grant = TokenStore::validate(['user' => 'acct', 'target' => 'a1b2c3', 'driver' => 'pgsql']);

        self::assertSame('a1b2c3', $grant['target']);
        self::assertSame('pgsql', $grant['driver']);

        foreach (['../other', 'a/b', '', str_repeat('a', 65), ['a']] as $target) {
            self::assertSame(null, TokenStore::validate(['user' => 'acct', 'target' => $target])['target']);
        }

        // SQLite opens a file as whoever PHP runs as: never a token's to ask for.
        self::assertSame(null, TokenStore::validate(['user' => 'acct', 'driver' => 'sqlite'])['driver']);
    }

    public function testTheTokensDriverCountsOnlyWhereSessionsHaveTargets(): void
    {
        $dir = self::tempDir();
        $single = new Connection(Config::fromArray($dir, []));
        $many = new Connection(Config::fromArray($dir, ['db' => ['target_dir' => $dir.'/{target}']]));

        self::assertSame('mysql', $single->driver(['driver' => 'pgsql']));
        self::assertSame('pgsql', $many->driver(['driver' => 'pgsql']));
        self::assertSame('mysql', $many->driver(['driver' => 'sqlite']));
        self::assertSame('mysql', $many->driver([]));
    }

    public function testASessionWhoseTargetIsGoneOrMissingHasEnded(): void
    {
        $dir = self::tempDir();
        $connection = new Connection(Config::fromArray($dir, ['db' => ['target_dir' => $dir.'/{target}']]));

        foreach ([[], ['target' => '../'.basename($dir)], ['target' => 'closed']] as $extra) {
            foreach (['mysql', 'pgsql'] as $driver) {
                self::assertThrows(
                    UserError::class,
                    fn () => $connection->open(['user' => 'acct', 'password' => 'x', 'driver' => $driver, ...$extra]),
                    'session has ended',
                );
            }
        }
    }

    public function testEachAccountKeepsASessionOfItsOwnWhereSlotsAreOn(): void
    {
        $dir = self::tempDir();
        $config = Config::fromArray($dir, ['session' => ['save_path' => $dir, 'secure' => false, 'slots' => true]]);
        $grant = static fn (string $user): array => ['user' => $user, 'password' => 'pw-'.$user, 'database' => null, 'label' => $user, 'readonly' => false];

        $first = Session::slotFor($grant('one'));
        $second = Session::slotFor($grant('two'));

        self::assertTrue($first !== $second && preg_match('/^[a-f0-9]{16}$/', $first) === 1);
        self::assertSame($first, Session::slotFor($grant('one')));

        (new Session($config, $first))->signIn($grant('one'));
        session_write_close();
        $_COOKIE['DbSimplySession-'.$first] = session_id();

        // One process stands in for two requests here, and PHP would carry
        // the first request's session id into the second.
        session_id(session_create_id());

        (new Session($config, $second))->signIn($grant('two'));
        session_write_close();
        $_COOKIE['DbSimplySession-'.$second] = session_id();

        // Signing the second account in left the first one's cookies alone.
        self::assertTrue(isset($_COOKIE['DbSimplySessionKey-'.$first], $_COOKIE['DbSimplySessionKey-'.$second]));

        foreach ([[$first, 'one'], [$second, 'two']] as [$slot, $user]) {
            $_SERVER['REQUEST_URI'] = '/s/'.$slot.'/api.php?x=1';
            $_SESSION = [];
            session_id($_COOKIE['DbSimplySession-'.$slot]);

            $session = Session::forRequest($config);

            self::assertSame($slot, $session->slot());
            self::assertSame('pw-'.$user, $session->grant()['password'] ?? null);

            session_write_close();
        }

        // A request outside any slot belongs to no session.
        foreach (['/', '/api.php', '/s/nothex/', '/x/s/'.$first.'/'] as $uri) {
            $_SERVER['REQUEST_URI'] = $uri;

            self::assertSame(null, Session::forRequest($config)->slot());
        }

        unset($_SERVER['REQUEST_URI'], $_COOKIE['DbSimplySession-'.$first], $_COOKIE['DbSimplySession-'.$second], $_COOKIE['DbSimplySessionKey-'.$first], $_COOKIE['DbSimplySessionKey-'.$second]);
        session_name('DbSimplySession');
    }

    public function testRowKeyPrefersThePrimaryKeyThenANotNullUniqueIndex(): void
    {
        $columns = [
            ['name' => 'id', 'nullable' => false],
            ['name' => 'email', 'nullable' => false],
            ['name' => 'nick', 'nullable' => true],
        ];

        $unique = static fn (string $name, array $columns, bool $primary = false): array => [
            'unique' => true,
            'primary' => $primary,
            'columns' => array_map(static fn (string $column): array => ['name' => $column, 'subPart' => null], $columns),
        ];

        self::assertSame(['id'], Catalog::rowKey($columns, [$unique('email', ['email']), $unique('PRIMARY', ['id'], true)]));
        self::assertSame(['email'], Catalog::rowKey($columns, [$unique('nick', ['nick']), $unique('email', ['email'])]));
        self::assertSame(null, Catalog::rowKey($columns, [$unique('nick', ['nick'])]));
        self::assertSame(null, Catalog::rowKey($columns, [
            ['unique' => true, 'primary' => false, 'columns' => [['name' => 'email', 'subPart' => 10]]],
        ]));
    }

    public function testFormatterDecodesSerializedWordPressOptionsWithoutInstantiatingClasses(): void
    {
        $formatter = new Formatter;
        $described = $formatter->describe(serialize(['siteurl' => 'https://example.com', 'widget' => new \ArrayObject([1])]));

        self::assertSame('serialized', $described['format']);
        self::assertTrue(str_contains((string) $described['pretty'], '"__class": "ArrayObject"'));
        self::assertSame('json', $formatter->describe('{"a":1}')['format']);
    }

    public function testSerializedValuesAreReadWithoutUnserialize(): void
    {
        self::assertSame(
            [['__class' => 'Plugin_Settings', 'public' => 1, 'kept' => [1.5, true], 'secret' => 'a\x00b']],
            Serialized::decode('O:15:"Plugin_Settings":3:{s:6:"public";i:1;s:7:"'."\0*\0".'kept";a:2:{i:0;d:1.5;i:1;b:1;}s:23:"'."\0Plugin_Settings\0".'secret";s:3:"a'."\0".'b";}'),
        );
        self::assertSame([false], Serialized::decode('b:0;'));
        self::assertSame([null], Serialized::decode('N;'));
        self::assertSame([['a', '(reference to value 2)']], Serialized::decode('a:2:{i:0;s:1:"a";i:1;R:2;}'));
        self::assertSame([['__class' => 'Legacy', '__data' => 'x:1']], Serialized::decode('C:6:"Legacy":3:{x:1}'));

        self::assertSame(null, Serialized::decode('s:5:"abc";'), 'A wrong length is not serialized data.');
        self::assertSame(null, Serialized::decode('a:1:{i:0;N;}trailing'));
        self::assertSame(null, Serialized::decode(str_repeat('a:1:{i:0;', 100).'N;'.str_repeat('}', 100)), 'Nesting is limited.');
    }
}

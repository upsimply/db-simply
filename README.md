# DB Simply

A small, self-hosted web UI for MariaDB, MySQL, PostgreSQL and SQLite, built to sit next to a hosting control panel the way phpMyAdmin does: the panel signs the user in with a one-time link, and the session connects to the one server the app is configured for, as the one database user the link was issued for.

- Databases and tables with row counts, sizes, engine, collation and overhead
- Browse any table page by page: sort by any column, filter with conditions, search every text column; long and binary values are shown safely, and opened in full on click
- JSON and PHP-serialized values (WordPress options and meta) are decoded for reading, without `unserialize()`; classes are never instantiated
- Edit, insert, copy and delete rows. Rows are always picked out by their primary or unique key, and every change touches one row per key at most
- Structure: columns, indexes, foreign keys, triggers and the `CREATE` statement, and changing it: add, change and drop columns, indexes and foreign keys, table options, new tables. Every change shows the statement it will run first
- Stored procedures and functions, triggers, events and views: list them, show their definitions, open them in the SQL editor to change them, drop them
- Search a whole database for a value, table by table, and open the matching rows
- Find and replace across a whole database, safe for serialized PHP: WordPress options, meta and widgets keep working after a domain change. Preview with examples first, then it runs in resumable slices
- See your own queries running on the server, and stop them
- Table operations: rename, empty, truncate, drop, optimize, analyze, check and repair, one table or several at once
- SQL console with syntax highlighting: runs several statements in order, stops at the first error, cuts long results off, and asks before anything that throws data away (`DROP`, `TRUNCATE`, `DELETE` or `UPDATE` without `WHERE`)
- Export a database or some of its tables as an SQL dump (optionally gzipped), a table's rows or a query's result as CSV. A whole database takes its procedures, functions and events along. Exports stream, so their size is not limited by memory
- Import `.sql` and `.sql.gz` files of any size: run while they upload, a few seconds of statements per request, with only a window of the file ever on the server, and resumable past a failed statement. A gzipped file is unpacked in the browser
- Read-only sessions, for support access
- The URL records the database, table, tab, page, sort and filters, so a reload lands on the same view, the browser's Back and Forward buttons step between the tables and tabs that were open, and every tab can work in a database of its own
- No build step, no runtime dependencies: plain PHP 8.3+, mysqli, pgsql or pdo_sqlite, and a vendored copy of Alpine.js

### PostgreSQL

On PostgreSQL, DB Simply covers the everyday work: databases and the tables of their current schema (`public`, unless the role's `search_path` says otherwise), browsing, sorting, filtering and searching rows, editing, inserting and deleting them by key, the structure read-only (columns, indexes, foreign keys, triggers and a rebuilt `CREATE` statement), the SQL console (dollar-quoted function bodies included; a `SELECT` is read through a cursor so only the rows shown are fetched), searching a whole database, CSV export, and your own running queries.

The console refuses `COPY … FROM STDIN` and `COPY … TO STDOUT`, whose rows travel on the connection itself: export a table or a query as CSV instead. A statement the server has not answered a few seconds after `DB_SIMPLY_DB_READ_TIMEOUT` (which is also the connection's `statement_timeout`) is given up on, and its connection closed.

Not yet on PostgreSQL, and hidden there: changing the structure, SQL dumps and imports (use `pg_dump` and `psql`/`pg_restore`), find and replace, functions and triggers as objects, and table maintenance.

### SQLite

With `DB_SIMPLY_DB_DRIVER=sqlite`, DB Simply opens one database file, the one `DB_SIMPLY_DB_DATABASE` names, for every session. There is no server and no database user: the file is opened as the user PHP runs as, so run the pool as the file's owner, and give each file an install (or a `DB_SIMPLY_HOME`) and a pool of its own. The sign-on's `user` is only a name, and its `password` is not used; `readonly` opens the file read-only.

It covers what PostgreSQL does: browsing, sorting, filtering and searching rows, editing, inserting and deleting them by key, the structure read-only (columns, indexes, foreign keys, triggers and the stored `CREATE` statements), the SQL console (trigger bodies included), searching the database and CSV export. Foreign keys are enforced on every connection. A file that does not exist is refused, never created.

Not on SQLite: changing the structure outside the console, SQL dumps and imports (use the `sqlite3` tool's `.dump` and `.read`), find and replace, table maintenance and the process list. The console refuses `ATTACH`, `DETACH` and `VACUUM INTO`, so a session stays in its one file.

## Requirements

- PHP 8.3 or newer with the `mbstring`, `session` and `sodium` extensions, and `mysqli` for MariaDB and MySQL, `pgsql` for PostgreSQL or `pdo_sqlite` for SQLite
- MariaDB 10.6+, MySQL 8.4+, PostgreSQL 14+, or SQLite 3.31+
- A web server that serves only the `public/` directory

## Install

Download the zip from the [latest release](https://github.com/upsimply/db-simply/releases/latest). It holds only the files a server needs, inside a single `db-simply/` directory:

```sh
version=0.4.0
curl -fsSLO "https://github.com/upsimply/db-simply/releases/download/v${version}/db-simply-${version}.zip"
curl -fsSLO "https://github.com/upsimply/db-simply/releases/download/v${version}/db-simply-${version}.zip.sha256"
sha256sum -c "db-simply-${version}.zip.sha256"
unzip -q "db-simply-${version}.zip" -d /var/www
cd /var/www/db-simply && cp .env.example .env
```

Cloning the repository works too, but brings the tests and CI files along.

### With Composer

```sh
composer create-project upsimply/db-simply /var/www/db-simply
```

This installs the runtime files and leaves out the tests, examples and CI files, like the release zip. It also copies `.env.example` to `.env` and sets the storage directories to `0700`.

To pin DB Simply in another project instead, `composer require upsimply/db-simply`, and set `DB_SIMPLY_HOME` in the real environment (the PHP-FPM pool's `env[...]`) to a directory outside `vendor/` that holds `.env`, `config.php` and `storage/`. `DB_SIMPLY_HOME` can't be set in `.env`, because it decides where `.env` is read from.

### Permissions

Make the storage directories writable by the PHP-FPM pool user and nobody else:

```sh
chown -R www-data:www-data storage
chmod 700 storage/sessions storage/sso-tokens storage/imports
```

`storage/throttle` and `storage/locks` are made at runtime, `0700`, when they are first needed.

Point the web server at `public/`, and let it run `index.php`, `sso.php`, `api.php`, `export.php`, `import.php` and `logout.php`. Imports upload in 8 MB chunks, so allow request bodies of at least 9 MB, in the web server and in PHP's `post_max_size`. There are examples for nginx and PHP-FPM in [`examples/`](examples).

## Configure

Configuration comes from three layers, each overriding the one before:

1. the defaults in `src/Config.php`
2. `DB_SIMPLY_*` environment variables, read from `.env` and the real environment (the real environment wins)
3. `config.php`, if present (copy `config.example.php`)

The settings that matter:

| Variable | Purpose |
| --- | --- |
| `DB_SIMPLY_DB_DRIVER` | `mysql` for MariaDB and MySQL (the default), `pgsql` for PostgreSQL, or `sqlite` for one SQLite file. |
| `DB_SIMPLY_DB_HOST`, `DB_SIMPLY_DB_PORT` | The server every session connects to. The port defaults to the driver's own, 3306 or 5432. |
| `DB_SIMPLY_DB_SOCKET` | A Unix socket to use instead of host and port. For PostgreSQL, the socket's directory, e.g. `/var/run/postgresql`. |
| `DB_SIMPLY_DB_DATABASE` | SQLite: the path of the database file. PostgreSQL: the database a session starts in when its sign-on names none. A PostgreSQL connection is to one database, and moving to another reconnects. Default `postgres`. Not used by MariaDB and MySQL. |
| `DB_SIMPLY_DB_SSL`, `DB_SIMPLY_DB_SSL_CA`, `DB_SIMPLY_DB_SSL_VERIFY` | TLS to the server. |
| `DB_SIMPLY_HIDDEN_DATABASES` | Databases never listed or opened in the browser, comma separated. Defaults to MariaDB's and MySQL's system schemas; on PostgreSQL set it to `postgres` (template databases and those the role cannot connect to are never listed). This tidies the list; it is not access control, see the security notes. |
| `DB_SIMPLY_TOKEN_DIR` | Where the control panel drops sign-on tokens. Defaults to `storage/sso-tokens`. |
| `DB_SIMPLY_TOKEN_TTL` | Seconds a token stays valid. Default 60. |
| `DB_SIMPLY_SSO_ISSUE_URL` | The panel page `sso.php?start` sends the browser to, for a token bound to it. See below. |
| `DB_SIMPLY_SSO_REQUIRE_BINDING` | `true` refuses tokens that are not bound to a browser. Default `false`. |
| `DB_SIMPLY_SSO_MAX_ATTEMPTS`, `DB_SIMPLY_SSO_ATTEMPT_WINDOW` | Sign-on attempts that may fail from one address within the window before it is answered 429. Default 20 in 300 seconds; 0 switches the limit off. |
| `DB_SIMPLY_PANEL_URL` | Linked from the signed-out page. |
| `DB_SIMPLY_SESSION_SECURE` | Keep `true` in production; `false` only for local HTTP. |
| `DB_SIMPLY_DB_TARGET_DIR` | For one instance in front of many servers: a directory per sign-on, with `{target}` in it, holding the socket that session connects through. See "One instance for many servers". |
| `DB_SIMPLY_SESSION_SLOTS` | `true` keeps one session per account under `/s/<slot>/`, so two accounts open in two tabs do not replace each other. Needs a rewrite in the web server. Default `false`. |
| `DB_SIMPLY_IMPORT_MAX_BYTES` | The largest file an import accepts. Enforced on the server against the SQL that arrives, so a gzipped file counts by its unpacked size, and an upload that passes the limit is refused whatever size the browser named. Default 0, any size: a file is run while it uploads and never stored whole. |
| `DB_SIMPLY_IMPORT_WINDOW_BYTES` | The most of an import that may wait on disk to be run, which is also the largest single statement a file may hold. Default 256 MB. |
| `DB_SIMPLY_IMPORT_MAX_CONCURRENT` | Imports held at once across every account. Default 8; 0 for any number. An account has one at a time either way. |
| `DB_SIMPLY_IMPORT_MAX_TOTAL_BYTES` | The most every import together may have waiting on disk. A part that would pass it is answered 429, and the page sends it again once others have run. Default 2 GiB; 0 for no ceiling. |
| `DB_SIMPLY_IMPORT_STALE_SECONDS` | How long an import is kept after the last part it was sent or ran. Default 1800, half an hour. |
| `DB_SIMPLY_IMPORT_BUDGET` | Seconds each import request runs statements before it reports progress. Default 20; keep it well under the web server's timeout. |
| `DB_SIMPLY_CONCURRENT_REQUESTS`, `DB_SIMPLY_CONCURRENT_QUERIES`, `DB_SIMPLY_CONCURRENT_EXPORTS`, `DB_SIMPLY_CONCURRENT_IMPORTS` | Requests one account may have running at once: the page's own short ones (default 3), SQL console runs (2), exports (1), and the requests that run an import's statements (1). One more is answered 429 with `Retry-After`; the page waits and sends it again. 0 switches a limit off. |
| `DB_SIMPLY_LOCK_DIR` | Where the lock files that count them are kept, a handful per account. Defaults to `storage/locks`. |
| `DB_SIMPLY_CSV_ESCAPE_FORMULAS` | `true` prefixes a quote to CSV values a spreadsheet would run as a formula (`=`, `+`, `-`, `@`), for exports opened in Excel or Sheets. Numbers are left alone. Default `false`, so a CSV holds exactly what the database does. |

See [`.env.example`](.env.example) for all of them.

## Signing users in

There is no login form. Your control panel authorises the user, writes a token file and redirects them. Each token is bound to the browser that asked for it, so a link can only be used by the person it was issued to:

1. The panel's "Open database" button sends the browser to `https://db.example.com/sso.php?start`, with any parameters the panel needs to know which account is meant (`&account=42`).
2. DB Simply gives the browser a random proof in a cookie and sends it on to `DB_SIMPLY_SSO_ISSUE_URL` with those parameters and `binding=<hash of the proof>`.
3. The panel checks that the user is signed in to the panel and that the account is theirs, then writes a token:
   1. Generate a random token: 32–64 bytes, hex-encoded.
   2. Write `<token-dir>/<token>` containing JSON, readable by the PHP-FPM pool:

      ```json
      {
        "user": "acct42",
        "password": "…",
        "database": "acct42_shop",
        "label": "example.com",
        "readonly": false,
        "binding": "<the binding it was sent>"
      }
      ```

      | Field | |
      | --- | --- |
      | `user` | Required. The database user to connect as. |
      | `password` | Its password. |
      | `database` | Optional: the database to open. |
      | `label` | Optional: shown in the header. |
      | `readonly` | Optional: `true` allows reading only. |
      | `account` | Optional: a lasting name for the account (`A-Z a-z 0-9 _ . -`, up to 64), for a panel that makes a new `user` for every sign-on. The account's session slot, its request limits and its import then go by this name, not by `user` and `label`. A token whose `account` is not such a name is refused. |
      | `binding` | The `binding` parameter, exactly as received. The token is then spent only by the browser holding the proof. |
      | `target`, `driver` | Only with `DB_SIMPLY_DB_TARGET_DIR`: which socket the session connects through, and `mysql` or `pgsql`. See below. |

4. The panel redirects the browser to `https://db.example.com/sso.php?token=<token>`. Never show the link or let it be copied.

The token is spent on first use, whoever opens it, and expires after `DB_SIMPLY_TOKEN_TTL` seconds either way. The token never names a server: where the connection goes is configuration only.

Without the binding, anyone given a link can open it, and whoever issued it can sign someone else into their own account. A token without `binding` is still accepted, so a panel can move to bound tokens at its own pace; once it binds every token, set `DB_SIMPLY_SSO_REQUIRE_BINDING=true` to refuse any that are not.

[`examples/issue-token.php`](examples/issue-token.php) shows the panel side. If it is reached without a `binding`, it sends the browser to `sso.php?start` first, so the panel's existing button can keep pointing at it.

## One instance for many servers

By default one install serves one database server, the one in its configuration. A single install can instead sit in front of many, without being able to reach any of them over the network: something else (an SSH tunnel manager, say) opens a Unix socket per sign-on, and the token says which one.

- Set `DB_SIMPLY_DB_TARGET_DIR` to a directory with `{target}` in it, such as `/run/tunnels/db/{target}`. A session whose token says `"target": "9f2c…"` connects to `/run/tunnels/db/9f2c…/mysql.sock`, or with `"driver": "pgsql"` to the PostgreSQL socket in that directory (`.s.PGSQL.5432`). A target is an identifier (`A-Z a-z 0-9 _ -`), never a path, and a token without one is refused. Once the directory is gone the session has ended.
- With the driver coming from the token, list both families' system databases in `DB_SIMPLY_HIDDEN_DATABASES` (`information_schema,performance_schema,mysql,sys,postgres`), and install both `mysqli` and `pgsql`.
- Set `DB_SIMPLY_SESSION_SLOTS=true`, so a person with two accounts open has a session for each. Sessions then live under `/s/<slot>/`, and the web server strips that prefix before PHP sees the path (`rewrite "^/s/[0-9a-f]{16}/(.*)$" /$1 last;` in nginx, see [`examples/nginx.conf`](examples/nginx.conf)). The same account opened again takes the place of its earlier session; where the `user` differs from one sign-on to the next, name the account in the token's `account`.
- Set `DB_SIMPLY_SSO_REQUIRE_BINDING=true`: with one hostname for every account, a sign-on link that worked in any browser would be worth stealing.
- Give the pool at least a few more workers than one account can hold: by default 7 (`DB_SIMPLY_CONCURRENT_*`: 3 requests, 2 console runs, an export and an import). An account is its session's slot, so every sign-on of one account shares the same places.
- Where the code is read-only, point everything that is written at a directory that is not: `DB_SIMPLY_SESSION_PATH`, `DB_SIMPLY_TOKEN_DIR`, `DB_SIMPLY_SSO_THROTTLE_DIR`, `DB_SIMPLY_IMPORT_DIR` and `DB_SIMPLY_LOCK_DIR`.
- Run the PHP-FPM pool with no network access at all (systemd's `RestrictAddressFamilies=AF_UNIX` and `IPAddressDeny=any`). The sockets are then the only thing it can reach, and each still asks for its account's password.

## Security notes

- **Scope the database user.** What a session can reach is exactly what its user's privileges allow. Give each account a user with privileges on its own databases only, and no global privileges such as `FILE`, `PROCESS` or `SUPER`.
- The password is kept in the server-side session encrypted, under a key held only in a cookie of its own. The session file alone does not reveal it.
- `LOAD DATA LOCAL INFILE` is switched off on every connection, so a query cannot read files the web server can see.
- Read-only sessions refuse any statement that is not a read, and every connection they open is held to read-only transactions on the server as well, so a stored function called from a `SELECT` cannot write either. On PostgreSQL, where a session can change that default for itself, each statement is sent as a single command inside a `BEGIN READ ONLY` transaction that is rolled back after it, and a read-only session cannot open or end a transaction. They cannot edit rows, change structure, drop objects, run table operations or import.
- The PHP-FPM pool is shared by every account an install serves, so no account may hold more than a few workers at once: its requests are counted by kind (`DB_SIMPLY_CONCURRENT_REQUESTS` and the three beside it), and one more than the limit is answered 429 before it has done anything. An account is the token's `account`, or without one the sign-on's `user` and `label` together. Set `request_terminate_timeout` on the pool as a backstop.
- A visitor who is not signed in is given no session: only a sign-on creates a session file, and PHP's own collector removes the files of sessions that have ended, whatever the distribution's cron job sweeps.
- Hidden databases are left out of the lists and cannot be opened in the browser, but the SQL console reaches whatever the user's privileges allow. Keep a database from a user by not granting it, not by hiding it.
- Structure changes are built from checked parts, never from text the browser sends: types come from a fixed list, lengths must be numbers, names are quoted, values are quoted literals, and the only default expression is `CURRENT_TIMESTAMP`. Anything else is written in the SQL editor, where it is plain to see.
- The process list shows only the signed-in user's own connections, and only those can be stopped.
- Nothing read from the database is ever passed to `unserialize()`. Serialized values are shown, and rewritten by find and replace, by reading the format itself, so nothing in them is instantiated.
- A CSV export holds values exactly as stored, so a value such as `=HYPERLINK(…)` is a live formula when the file is opened in a spreadsheet. Set `DB_SIMPLY_CSV_ESCAPE_FORMULAS=true` if exports are opened that way.
- Find and replace changes rows only through their row key, a table without one is left alone, and the key columns themselves are never rewritten.
- An import is run while it uploads. What has arrived and not yet run is kept in `storage/imports`, readable by the pool user only, and deleted as soon as it has run; it belongs to the account that started it (the token's `account`, or its `user` and `label`), which has one import at a time, so signing on again finds or replaces it. Finished and cancelled imports leave nothing behind, and abandoned ones are removed half an hour after their last part (`DB_SIMPLY_IMPORT_STALE_SECONDS`). What waits on disk is capped by `DB_SIMPLY_IMPORT_WINDOW_BYTES` per import and by `DB_SIMPLY_IMPORT_MAX_TOTAL_BYTES` for all of them, so the directory needs no more room than the smaller of that ceiling and a window for each of the `DB_SIMPLY_IMPORT_MAX_CONCURRENT` imports.
- Dumps leave `DEFINER` clauses out, so views and triggers import as the importing user. On MySQL with binary logging, creating a trigger needs `SUPER` unless the server sets `log_bin_trust_function_creators = 1`.
- There is no password form and no other way in than a token the panel wrote: set `DB_SIMPLY_SSO_REQUIRE_BINDING=true` and every sign-on also has to come from the browser the panel issued it to. An address whose sign-on attempts keep failing is turned away for a few minutes (`DB_SIMPLY_SSO_MAX_ATTEMPTS`), except for a browser that brings a token together with the proof of a sign-on it started, which is still tried; the address is the one the web server reports, so behind a proxy of your own pass the client's on. A request another site makes from inside one of its pages (`Sec-Fetch-Site: cross-site`, other than a navigation) is refused and not counted.
- Tokens are single-use and short-lived, and bound to the browser that asked for them. Pages are sent with `Referrer-Policy: no-referrer`, so the token URL doesn't leak to other sites.
- Over HTTPS the session cookies carry the `__Host-` prefix and no domain, so a site on a sibling subdomain (another account's, on a shared server) cannot plant a session in the user's browser.
- Every change needs the session's CSRF token. Sessions end after `DB_SIMPLY_SESSION_IDLE_TIMEOUT` seconds of inactivity, or after `DB_SIMPLY_SESSION_LIFETIME` seconds regardless.
- The Content-Security-Policy allows scripts only from this origin. Alpine.js needs `'unsafe-eval'` to evaluate its directives. No directive is ever built from database data, and values are only ever rendered as text.

## Development

```sh
php -S 127.0.0.1:8080 -t public     # with DB_SIMPLY_SESSION_SECURE=false in .env
php tests/run.php                   # unit tests only; the SQLite tests among them, on a file of their own; CI also runs them against MariaDB 10.6–11.4, MySQL 8.4 and PostgreSQL 16–18
```

The database tests need a server. They drop every table in the test database, so never point them at one holding data you care about:

```sh
docker run -d --rm --name db-simply-test -p 127.0.0.1:33306:3306 \
    -e MARIADB_ROOT_PASSWORD=root -e MARIADB_DATABASE=dbsimply_test -e MARIADB_USER=tester -e MARIADB_PASSWORD=secret mariadb:11.4

DB_SIMPLY_TEST_HOST=127.0.0.1 DB_SIMPLY_TEST_PORT=33306 DB_SIMPLY_TEST_USER=tester DB_SIMPLY_TEST_PASSWORD=secret php tests/run.php
```

The PostgreSQL tests read variables of their own, so both servers can be tested in one run. They need a role owning two databases, and recreate the first one's `public` schema:

```sh
docker run -d --rm --name db-simply-test-pg -p 127.0.0.1:35432:5432 -e POSTGRES_PASSWORD=root postgres:18
docker exec db-simply-test-pg psql -U postgres -c "CREATE ROLE tester LOGIN PASSWORD 'secret'" \
    -c 'CREATE DATABASE dbsimply_test OWNER tester' -c 'CREATE DATABASE dbsimply_other OWNER tester'

DB_SIMPLY_TEST_PGSQL_HOST=127.0.0.1 DB_SIMPLY_TEST_PGSQL_PORT=35432 DB_SIMPLY_TEST_PGSQL_USER=tester DB_SIMPLY_TEST_PGSQL_PASSWORD=secret php tests/run.php
```

To get a session locally, drop a token into `storage/sso-tokens/` and open `/sso.php?token=…`:

```sh
t=$(php -r 'echo bin2hex(random_bytes(32));'); echo '{"user":"tester","password":"secret"}' > storage/sso-tokens/$t; echo "http://127.0.0.1:8080/sso.php?token=$t"
```

## Releasing

Set the new version in `VERSION`, commit, then push a tag:

```sh
git tag v0.1.0 && git push origin v0.1.0
```

The release workflow runs the test suite, then builds `db-simply-<version>.zip` with `build/release.sh` and attaches it, with its SHA-256 checksum, to a GitHub release. Tags with a suffix, such as `v0.2.0-rc.1`, are published as prereleases.

## Roadmap

- Integration with the upsimply panel, replacing phpMyAdmin

## License

MIT. Alpine.js is bundled under its own MIT license, see `public/assets/vendor/alpine.LICENSE.md`.

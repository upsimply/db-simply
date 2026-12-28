/*
 * DB Simply UI (upsimply database). Plain Alpine.js, no build step.
 *
 * Cells from the API are null, a string, {"$b64": "..."} for binary data, or
 * {"$t" | "$b64": "...", "len": n} for the start of a longer value.
 */
document.addEventListener('alpine:init', () => {
    // The console's history is the account's: where each account has a path
    // of its own (/s/<slot>/), each has a history of its own in the tab too.
    const SLOT = (window.location.pathname.match(/^\/s\/([a-f0-9]{16})\//) || [])[1] || '';
    const HISTORY_KEY = 'db-simply:history' + (SLOT === '' ? '' : ':' + SLOT);
    const HISTORY_SIZE = 30;

    const isObject = (value) => value !== null && typeof value === 'object';

    const quoteIdentifier = (name) => '`' + String(name).replace(/`/g, '``') + '`';

    const readHistory = () => {
        try {
            const stored = JSON.parse(window.sessionStorage.getItem(HISTORY_KEY) || '[]');
            return Array.isArray(stored) ? stored.filter((entry) => typeof entry === 'string') : [];
        } catch {
            return [];
        }
    };

    // An import is sent as plain SQL in parts of this size, and the page holds
    // back while more than the high-water mark waits on the server to be run.
    const IMPORT_CHUNK = 8 * 1024 * 1024;
    const IMPORT_HIGH_WATER = 32 * 1024 * 1024;

    const sleep = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

    const emptyEditor = () => ({ mode: 'edit', loading: false, discarding: false, fields: [], texts: {}, modes: {}, locked: {}, original: { texts: {}, modes: {} }, key: null });

    const TYPE_GROUPS = [
        ['Numbers', ['TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'BIGINT', 'DECIMAL', 'FLOAT', 'DOUBLE', 'BIT']],
        ['Text', ['CHAR', 'VARCHAR', 'TINYTEXT', 'TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'JSON', 'ENUM', 'SET']],
        ['Binary', ['BINARY', 'VARBINARY', 'TINYBLOB', 'BLOB', 'MEDIUMBLOB', 'LONGBLOB']],
        ['Date and time', ['DATE', 'DATETIME', 'TIMESTAMP', 'TIME', 'YEAR']],
    ];

    const LENGTH_TYPES = ['TINYINT', 'SMALLINT', 'MEDIUMINT', 'INT', 'BIGINT', 'DECIMAL', 'FLOAT', 'DOUBLE', 'BIT', 'CHAR', 'VARCHAR', 'BINARY', 'VARBINARY', 'DATETIME', 'TIMESTAMP', 'TIME'];

    /**
     * The length a type starts with when it is picked: what a new column of
     * that type is most often given, or nothing.
     */
    const DEFAULT_LENGTHS = { VARCHAR: '255', VARBINARY: '255', CHAR: '1', BINARY: '1', DECIMAL: '10,2' };

    const TEXT_TYPES = ['CHAR', 'VARCHAR', 'TINYTEXT', 'TEXT', 'MEDIUMTEXT', 'LONGTEXT', 'ENUM', 'SET'];

    const OBJECT_TEMPLATES = {
        view: (table) => `CREATE VIEW \`new_view\` AS\nSELECT * FROM \`${table}\`;\n`,
        procedure: () => 'DELIMITER ;;\nCREATE PROCEDURE `new_procedure`(IN amount INT)\nBEGIN\n    SELECT amount;\nEND;;\nDELIMITER ;\n',
        function: () => 'DELIMITER ;;\nCREATE FUNCTION `new_function`(x INT) RETURNS INT\nDETERMINISTIC\nBEGIN\n    RETURN x * 2;\nEND;;\nDELIMITER ;\n',
        trigger: (table) => `DELIMITER ;;\nCREATE TRIGGER \`new_trigger\` BEFORE INSERT ON \`${table}\`\nFOR EACH ROW\nBEGIN\n    -- SET NEW.column = ...;\nEND;;\nDELIMITER ;\n`,
        event: (table) => `CREATE EVENT \`new_event\`\nON SCHEDULE EVERY 1 DAY\nDO\n    DELETE FROM \`${table}\` WHERE 0;\n`,
    };

    /**
     * A CREATE statement without its DEFINER clause, so it runs as whoever
     * runs it; the server refuses another definer without SUPER.
     */
    const withoutDefiner = (sql) => sql.replace(/\sDEFINER\s*=\s*(?:`(?:[^`]|``)*`|\S+?)@(?:`(?:[^`]|``)*`|\S+)(?=\s)/i, '');

    const SQL_KEYWORDS = new Set(`
        ADD AFTER ALGORITHM ALL ALTER ANALYZE AND AS ASC AUTO_INCREMENT BEFORE BEGIN BETWEEN BIGINT BINARY BLOB BOTH BY CALL CASCADE CASE CAST
        CHANGE CHAR CHARACTER CHARSET CHECK COLLATE COLUMN COLUMNS COMMENT COMMIT CONSTRAINT CONVERT CREATE CROSS CURRENT_TIMESTAMP DATABASE
        DATABASES DATE DATETIME DECIMAL DECLARE DEFAULT DEFINER DELETE DELIMITER DESC DESCRIBE DETERMINISTIC DISABLE DISTINCT DO DOUBLE DROP
        DUPLICATE EACH ELSE ELSEIF ENABLE END ENGINE ENUM EVENT EVERY EXISTS EXPLAIN FALSE FIRST FLOAT FOR FOREIGN FROM FULL FULLTEXT FUNCTION
        GRANT GROUP HAVING HOUR IF IGNORE IN INDEX INNER INOUT INSERT INT INTEGER INTERVAL INTO IS ITERATE JOIN JSON KEY KEYS KILL LEAVE LEFT
        LIKE LIMIT LOCK LONGBLOB LONGTEXT LOOP MEDIUMINT MEDIUMTEXT MODIFY NOT NULL OFFSET ON OPTIMIZE OR ORDER OUT OUTER PRIMARY PROCEDURE
        READS REFERENCES REGEXP RENAME REPAIR REPEAT REPLACE RESTRICT RETURN RETURNS RIGHT ROLLBACK ROW SCHEDULE SECURITY SELECT SET SHOW
        SIGNED SMALLINT SQL START TABLE TABLES TEMPORARY TEXT THEN TIME TIMESTAMP TINYINT TINYTEXT TO TRANSACTION TRIGGER TRUE TRUNCATE UNION
        UNIQUE UNLOCK UNSIGNED UPDATE USE USING VALUES VARBINARY VARCHAR VIEW WHEN WHERE WHILE WITH YEAR ZEROFILL
    `.trim().split(/\s+/));

    /**
     * Split SQL into highlighted pieces: [kind, text] pairs that together
     * are exactly the input. Close enough to the server's own rules to read
     * well; the Splitter on the server is what decides what runs.
     */
    const tokenizeSql = (sql) => {
        const pattern = /(--[ \t][^\n]*|--$|#[^\n]*|\/\*[\s\S]*?(?:\*\/|$))|('(?:[^'\\]|\\[\s\S]|'')*(?:'|$)|"(?:[^"\\]|\\[\s\S]|"")*(?:"|$))|(`(?:[^`]|``)*(?:`|$))|(\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b|\b0x[0-9a-fA-F]+\b)|(@@?[\w.$]+)|([A-Za-z_][\w$]*)/gm;
        const tokens = [];
        let last = 0;

        for (const match of sql.matchAll(pattern)) {
            if (match.index > last) {
                tokens.push(['', sql.slice(last, match.index)]);
            }

            const kind = match[1] ? 'comment'
                : match[2] ? 'string'
                : match[3] ? 'identifier'
                : match[4] ? 'number'
                : match[5] ? 'variable'
                : (SQL_KEYWORDS.has(match[6].toUpperCase()) ? 'keyword' : '');

            tokens.push([kind, match[0]]);
            last = match.index + match[0].length;
        }

        if (last < sql.length) {
            tokens.push(['', sql.slice(last)]);
        }

        return tokens;
    };

    const emptyBrowse = () => ({ columns: [], rows: [], key: null, offset: 0, hasMore: false, total: null, exact: true, error: '' });

    const SIZE_COLUMNS = ['rows', 'dataLength', 'indexLength', 'dataFree'];

    // The database, table and tab the address last named: a change of these
    // is a step that Back returns from.
    let lastPlace = null;

    // What held the keyboard before a dialog opened, to hand it back.
    let focusBefore = null;

    Alpine.data('dbSimply', () => ({
        csrf: document.querySelector('meta[name="csrf-token"]').content,
        isMac: /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent),
        session: { label: '', readonly: false, operators: [], limits: { pageSize: 50 } },
        sessionReady: false,
        databases: [],
        db: '',
        tables: [],
        tablesLoading: false,
        tableFilter: '',
        tableSort: { column: 'name', dir: 'asc' },
        table: null,
        tab: 'tables',
        // On a narrow screen one pane shows at a time: the tables, or what is open.
        pane: 'list',

        // Browse: what is being edited, and what the grid is showing.
        search: '',
        appliedSearch: '',
        filters: [],
        appliedFilters: [],
        filterOpen: false,
        sort: null,
        dir: 'asc',
        offset: 0,
        limit: 50,
        browse: emptyBrowse(),
        rowsLoading: false,
        rowsRequest: 0,

        structure: null,
        structureLoading: false,

        sql: '',
        sqlResults: [],
        sqlTotal: 0,
        history: readHistory(),
        confirmation: [],

        modal: null,
        modalTitle: '',
        cell: { loading: false, value: null, format: null, pretty: null, view: 'raw' },

        selectedRows: [],
        tableSelection: [],
        editor: emptyEditor(),
        danger: { message: '', phrase: '', typed: '', label: '', run: null },
        renameTo: '',
        messages: [],
        exportOptions: { tables: [], structure: true, data: true, gzip: false },
        importJob: null,
        importFeed: null,
        importCancelled: false,
        lastSql: '',

        typeGroups: TYPE_GROUPS,
        design: null,
        designLoading: false,
        collations: [],
        column: null,
        indexForm: { kind: 'index', name: '', columns: [] },
        optionsForm: { engine: 'InnoDB', collation: '', comment: '', convert: false },
        newTable: { name: '', engine: 'InnoDB', collation: '', columns: [] },
        review: { sql: '', change: null, destructive: false, back: null, backTitle: '' },
        objects: null,
        objectsLoading: false,
        definition: { type: '', name: '', sql: null },
        dbSearch: { term: '', result: null },
        processes: [],
        processesLoading: false,
        referentialActions: ['RESTRICT', 'CASCADE', 'SET NULL', 'NO ACTION'],
        foreignKey: { name: '', referencedTable: '', onDelete: 'RESTRICT', onUpdate: 'RESTRICT', pairs: [], referencedColumns: [] },
        searchMode: 'find',
        replacer: { search: '', replace: '', preview: null, running: false, done: false, stop: false, changed: {} },

        urlReady: false,
        pending: 0,
        action: null,
        toasts: [],
        signedOut: false,

        get busy() {
            return this.pending > 0 || this.action !== null;
        },

        async init() {
            const url = new URLSearchParams(window.location.search);

            window.addEventListener('popstate', () => this.travel());
            this.$watch('modal', (modal, before) => this.modalChanged(modal, before));
            this.$watch('table', () => this.$nextTick(() => this.$refs.tables.querySelector('li.active')?.scrollIntoView({ block: 'nearest' })));

            try {
                this.session = await this.api('session');
                this.limit = this.session.limits.pageSize;
                this.databases = await this.api('databases');

                const names = this.databases.map((database) => database.name);
                const wanted = url.get('db');

                this.db = names.includes(wanted) ? wanted : (names.includes(this.session.database) ? this.session.database : (names[0] || ''));
                this.sessionReady = true;

                if (this.db) {
                    await this.loadTables();
                    await this.restore(url);
                }
            } catch (error) {
                this.fail(error);
            } finally {
                this.sessionReady = true;
                this.urlReady = true;
            }
        },

        /**
         * Reopen the table, tab, page, sort and filters the URL names.
         */
        async restore(url) {
            const table = url.get('table');
            const tab = url.get('tab');

            if (!table || !this.tables.some((item) => item.name === table)) {
                if (tab === 'sql') {
                    this.openSql(null);
                } else if (tab === 'objects' && this.can('routines')) {
                    await this.openObjects();
                } else if (tab === 'search') {
                    this.openSearch();
                }

                return;
            }

            this.search = this.appliedSearch = url.get('q') || '';
            this.sort = url.get('sort') || null;
            this.dir = url.get('dir') === 'desc' ? 'desc' : 'asc';

            const offset = Number.parseInt(url.get('offset') || '', 10);
            this.offset = Number.isInteger(offset) && offset > 0 ? offset : 0;

            const limit = Number.parseInt(url.get('limit') || '', 10);
            if ([25, 50, 100, 250, 500].includes(limit)) {
                this.limit = limit;
            }

            try {
                const filters = JSON.parse(url.get('f') || '[]');
                if (Array.isArray(filters)) {
                    this.filters = filters.filter((f) => isObject(f) && typeof f.column === 'string' && typeof f.operator === 'string')
                        .map((f) => ({ column: f.column, operator: f.operator, value: String(f.value ?? '') }));
                    this.appliedFilters = this.filters.map((f) => ({ ...f }));
                }
            } catch {
                // A mangled filter in the URL is dropped, not an error.
            }

            await this.openTable(table, { tab: ['browse', 'structure', 'sql'].includes(tab) ? tab : 'browse', keepState: true });
        },

        /**
         * Step to the view the address names, after Back or Forward.
         */
        async travel() {
            const url = new URLSearchParams(window.location.search);
            const database = url.get('db');
            const table = url.get('table');

            this.urlReady = false;

            if (!this.modalLocked()) {
                this.modal = null;
            }

            try {
                if (database !== this.db && this.databases.some((item) => item.name === database)) {
                    this.db = database;
                    await this.selectDatabase();
                }

                this.resetBrowse(table === this.table);

                if (!table || !this.tables.some((item) => item.name === table)) {
                    this.table = null;
                    this.tab = 'tables';
                    this.pane = 'list';
                }

                await this.restore(url);
            } finally {
                lastPlace = this.place();
                this.urlReady = true;
            }
        },

        place() {
            return [this.db, this.table || '', this.tab].join('\n');
        },

        /**
         * Write what the page is showing into its URL, so a reload lands on
         * the same view. Another database, table or tab is a new history
         * entry, which Back returns from; a search, a sort or a page rewrites
         * the entry it is on. Run from x-effect.
         */
        syncUrl() {
            if (!this.urlReady) {
                return;
            }

            const params = new URLSearchParams();

            if (this.db) {
                params.set('db', this.db);
            }

            if (this.table) {
                params.set('table', this.table);
            }

            if (this.tab !== (this.table ? 'browse' : 'tables')) {
                params.set('tab', this.tab);
            }

            if (this.table && this.tab === 'browse') {
                if (this.appliedSearch) params.set('q', this.appliedSearch);
                if (this.appliedFilters.length) params.set('f', JSON.stringify(this.appliedFilters));
                if (this.sort) params.set('sort', this.sort);
                if (this.sort && this.dir === 'desc') params.set('dir', 'desc');
                if (this.offset > 0) params.set('offset', String(this.offset));
                if (this.limit !== this.session.limits.pageSize) params.set('limit', String(this.limit));
            }

            const search = params.toString();
            const next = window.location.pathname + (search === '' ? '' : '?' + search);
            const place = this.place();

            if (next !== window.location.pathname + window.location.search) {
                if (lastPlace !== null && place !== lastPlace) {
                    window.history.pushState(null, '', next);
                } else {
                    window.history.replaceState(window.history.state, '', next);
                }
            }

            lastPlace = place;
        },

        // ---- API ---------------------------------------------------------

        async api(action, { query = {}, body = null } = {}) {
            const params = new URLSearchParams({ action });
            Object.entries(query).forEach(([name, value]) => {
                if (value !== null && value !== undefined && value !== '') {
                    params.set(name, value);
                }
            });

            const options = body === null
                ? { headers: { Accept: 'application/json' } }
                : {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrf },
                    body: JSON.stringify(body),
                };

            this.pending++;

            try {
                const response = await this.send('api.php?' + params.toString(), { credentials: 'same-origin', ...options });
                return await this.unwrap(response);
            } finally {
                this.pending--;
            }
        },

        /**
         * Send a request, waiting out a 429. The server holds an account to
         * a few requests at once and turns one more away before doing any
         * of it, so the same request is sent again after the wait it names.
         * Past the last try the refusal is returned, and shown as an error.
         */
        async send(url, options, tries = 3) {
            for (let attempt = 1; ; attempt++) {
                const response = await fetch(url, options);

                if (response.status !== 429 || attempt >= tries) {
                    return response;
                }

                await sleep(Math.min(10, Math.max(1, Number(response.headers.get('Retry-After')) || 1)) * 1000);
            }
        },

        async unwrap(response) {
            let payload = null;

            try {
                payload = await response.json();
            } catch {
                throw new Error(`Unexpected response from the server (${response.status}).`);
            }

            if (response.status === 401) {
                this.signedOut = true;
            }

            if (!response.ok) {
                throw new Error(payload.error || `Request failed (${response.status}).`);
            }

            return payload.data;
        },

        /**
         * Run an action made of one or more requests, with its button showing
         * a spinner and every other control disabled until it is done.
         */
        async run(callback, name) {
            if (this.action !== null) {
                return undefined;
            }

            this.action = name;

            try {
                return await callback();
            } catch (error) {
                this.fail(error);
                return undefined;
            } finally {
                this.action = null;
            }
        },

        // ---- Databases and tables -----------------------------------------

        async selectDatabase() {
            this.tableSelection = [];
            this.replacer = { ...this.replacer, preview: null, done: false, changed: {} };
            this.dbSearch = { ...this.dbSearch, result: null };
            this.table = null;
            this.tab = 'tables';
            this.pane = 'list';
            this.tableFilter = '';
            this.sqlResults = [];
            this.resetBrowse();
            await this.loadTables();
        },

        async loadTables() {
            if (!this.db) {
                return;
            }

            const db = this.db;
            this.tablesLoading = true;

            try {
                const tables = await this.api('tables', { query: { db } });

                if (db === this.db) {
                    this.tables = tables;
                    this.tableSelection = this.tableSelection.filter((name) => tables.some((item) => item.name === name));
                }
            } catch (error) {
                this.fail(error);
            } finally {
                this.tablesLoading = false;
            }
        },

        filteredTables() {
            const needle = this.tableFilter.trim().toLowerCase();
            return needle === '' ? this.tables : this.tables.filter((item) => item.name.toLowerCase().includes(needle));
        },

        /**
         * The overview's tables in the order its headings ask for. The list
         * at the side stays in the server's order.
         */
        overviewTables() {
            const { column, dir } = this.tableSort;
            const tables = this.filteredTables();

            if (column === 'name' && dir === 'asc') {
                return tables;
            }

            const sized = SIZE_COLUMNS.includes(column);
            const sign = dir === 'desc' ? -1 : 1;
            const value = (item) => {
                if (sized) {
                    return item.view || item[column] === null || item[column] === undefined ? null : Number(item[column]);
                }

                return item[column] ? String(item[column]) : null;
            };

            return [...tables].sort((a, b) => {
                const x = value(a);
                const y = value(b);

                // What has no value comes last, whichever way the rest runs.
                if (x === null || y === null) {
                    return x === y ? a.name.localeCompare(b.name) : (x === null ? 1 : -1);
                }

                const order = sized ? x - y : x.localeCompare(y);

                return order === 0 ? a.name.localeCompare(b.name) : order * sign;
            });
        },

        /**
         * Sizes start with the largest and names with A; a third press goes
         * back to the tables by name.
         */
        sortTables(column) {
            const first = SIZE_COLUMNS.includes(column) ? 'desc' : 'asc';

            if (this.tableSort.column !== column) {
                this.tableSort = { column, dir: first };
            } else if (this.tableSort.dir === first) {
                this.tableSort = { column, dir: first === 'asc' ? 'desc' : 'asc' };
            } else {
                this.tableSort = { column: 'name', dir: 'asc' };
            }
        },

        tableSortMark(column) {
            const { column: sorted, dir } = this.tableSort;

            if (sorted !== column || (column === 'name' && dir === 'asc')) {
                return '';
            }

            return dir === 'desc' ? '▼' : '▲';
        },

        /**
         * Enter in the filter opens the table at the top of what it left.
         */
        openFirstMatch() {
            const first = this.filteredTables()[0];

            if (first && this.tableFilter.trim() !== '') {
                this.openTable(first.name);
            }
        },

        currentTable() {
            return this.tables.find((item) => item.name === this.table) || null;
        },

        tablesStatus() {
            if (!this.db) {
                return [];
            }

            const shown = this.filteredTables().length;
            const count = this.tables.length;
            const size = this.bytes(this.totalOf('dataLength') + this.totalOf('indexLength'));

            return [shown === count ? `${count} table${count === 1 ? '' : 's'}` : `${shown} of ${count} tables`, size];
        },

        totalOf(field) {
            return this.tables.reduce((sum, item) => sum + (item.view ? 0 : Number(item[field] || 0)), 0);
        },

        totalRows() {
            return this.tables.reduce((sum, item) => sum + (item.view ? 0 : Number(item.rows || 0)), 0);
        },

        openOverview() {
            this.table = null;
            this.tab = 'tables';
            this.pane = 'detail';
            this.structure = null;
            this.loadTables();
        },

        closeTable() {
            this.table = null;
            this.tab = 'tables';
            this.pane = 'list';
        },

        async openTable(name, { tab = 'browse', keepState = false } = {}) {
            if (!keepState || this.table !== name) {
                if (!keepState) {
                    this.resetBrowse();
                }

                this.structure = null;
                this.sqlResults = [];
                this.sql = `SELECT * FROM ${quoteIdentifier(name)} LIMIT 100;`;
            }

            this.table = name;
            this.pane = 'detail';
            await this.setTab(tab);
        },

        async setTab(tab) {
            this.tab = tab;

            if (tab === 'browse') {
                await this.loadRows();
            } else if (tab === 'structure' && !this.structure) {
                await this.loadStructure();
            } else if (tab === 'sql') {
                this.$nextTick(() => this.$refs.sqlEditor.focus());
            }
        },

        openSql(table) {
            if (table === null && this.table !== null) {
                this.table = null;
                this.sqlResults = [];
            }

            this.tab = 'sql';
            this.pane = 'detail';
            this.$nextTick(() => this.$refs.sqlEditor.focus());
        },

        // ---- Browse -------------------------------------------------------

        resetBrowse(keepRows = false) {
            if (!keepRows) {
                this.browse = emptyBrowse();
            }

            this.search = '';
            this.appliedSearch = '';
            this.filters = [];
            this.appliedFilters = [];
            this.filterOpen = false;
            this.sort = null;
            this.dir = 'asc';
            this.offset = 0;
        },

        async loadRows() {
            if (!this.table) {
                return;
            }

            const request = ++this.rowsRequest;
            this.rowsLoading = true;

            try {
                const data = await this.api('rows', {
                    query: {
                        db: this.db,
                        table: this.table,
                        offset: this.offset,
                        limit: this.limit,
                        sort: this.sort,
                        dir: this.dir,
                        q: this.appliedSearch,
                        filters: this.appliedFilters.length ? JSON.stringify(this.appliedFilters) : null,
                    },
                });

                // A response to an older request never lands over a newer one.
                if (request === this.rowsRequest) {
                    this.browse = { ...data, error: '' };
                    this.selectedRows = [];
                }
            } catch (error) {
                if (request === this.rowsRequest) {
                    this.browse = { ...this.browse, rows: [], error: error.message };
                }
            } finally {
                if (request === this.rowsRequest) {
                    this.rowsLoading = false;
                }
            }
        },

        applySearch() {
            this.appliedSearch = this.search.trim();
            this.offset = 0;
            this.loadRows();
        },

        clearSearch() {
            this.search = '';

            if (this.appliedSearch) {
                this.applySearch();
            }
        },

        /**
         * Drop the search and the filters, back to every row.
         */
        showAllRows() {
            this.search = '';
            this.appliedSearch = '';
            this.filters = [];
            this.appliedFilters = [];
            this.offset = 0;
            this.loadRows();
        },

        /**
         * The blank slate under a grid without rows: what it says, and the
         * one way out of it that it offers.
         */
        emptyRows() {
            if (this.offset > 0) {
                return {
                    title: 'No Rows on This Page',
                    text: 'The rows end before this page starts.',
                    action: 'Go to the First Page',
                    run: () => {
                        this.offset = 0;
                        this.loadRows();
                    },
                };
            }

            if (this.appliedSearch || this.appliedFilters.length) {
                const what = this.appliedSearch && this.appliedFilters.length
                    ? 'Search and Filters'
                    : (this.appliedSearch ? 'Search' : 'Filters');
                const texts = {
                    'Search': 'Try a different search, or clear it to see every row again.',
                    'Filters': 'Loosen a condition, or clear the filters to see every row again.',
                    'Search and Filters': 'Try a different search or loosen a condition, or clear both to see every row again.',
                };

                return {
                    title: 'No Rows Match Your ' + what,
                    text: texts[what],
                    action: 'Clear ' + what,
                    run: () => this.showAllRows(),
                };
            }

            if (this.isView()) {
                return { title: 'This View Has No Rows', text: 'Rows are listed here once the query behind the view finds some.', action: '', run: () => {} };
            }

            return {
                title: 'This Table Has No Rows',
                text: 'Rows are listed here once the table has some.',
                action: this.canWrite() ? 'Insert Row' : '',
                run: () => this.openInsert(),
            };
        },

        /**
         * The filters open with a first condition to fill in.
         */
        toggleFilters() {
            this.filterOpen = !this.filterOpen;

            if (this.filterOpen && this.filters.length === 0) {
                this.addFilter();
            }
        },

        addFilter() {
            const column = this.browse.columns[0];
            this.filters.push({ column: column ? column.name : '', operator: '=', value: '' });
        },

        applyFilters() {
            this.appliedFilters = this.filters.filter((f) => f.column).map((f) => ({ ...f }));
            this.offset = 0;
            this.loadRows();
        },

        clearFilters() {
            this.filters = [];
            this.appliedFilters = [];
            this.offset = 0;
            this.loadRows();
        },

        toggleSort(column) {
            if (this.sort !== column) {
                this.sort = column;
                this.dir = 'asc';
            } else if (this.dir === 'asc') {
                this.dir = 'desc';
            } else {
                this.sort = null;
                this.dir = 'asc';
            }

            this.offset = 0;
            this.loadRows();
        },

        page(step) {
            this.offset = Math.max(0, this.offset + step * this.limit);
            this.loadRows();
        },

        pageLabel() {
            const count = this.browse.rows.length;

            if (count === 0) {
                return this.browse.total === 0 || this.offset === 0 ? 'No rows' : 'No rows on this page';
            }

            const from = (this.offset + 1).toLocaleString();
            const to = (this.offset + count).toLocaleString();

            if (this.browse.total === null) {
                return `Rows ${from}–${to}`;
            }

            return `Rows ${from}–${to} of ${this.browse.exact ? '' : '~'}${this.browse.total.toLocaleString()}`;
        },

        // ---- Cells --------------------------------------------------------

        async openCell(r, c) {
            const cell = this.browse.rows[r][c];
            const column = this.browse.columns[c];
            const key = this.rowKey(this.browse.rows[r]);

            this.showCell(cell, column.name);

            // With a row key, the whole value is fetched, and decoded when it
            // holds JSON or serialized PHP.
            if (key === null || cell === null) {
                return;
            }

            this.cell.loading = true;

            try {
                const data = await this.api('value', {
                    query: { db: this.db, table: this.table, column: column.name, key: JSON.stringify(key) },
                });

                if (this.modal === 'cell') {
                    this.cell = { ...this.cell, ...data, view: data.pretty ? 'pretty' : 'raw', loading: false };
                }
            } catch (error) {
                this.cell.loading = false;
                this.fail(error);
            }
        },

        showCell(cell, name) {
            this.cell = { loading: false, value: cell, format: null, pretty: null, view: 'raw' };
            this.modalTitle = name;
            this.modal = 'cell';
        },

        /**
         * The row key's values for a row, or null when the table has none or
         * one of them was cut off.
         */
        rowKey(row) {
            if (!this.browse.key) {
                return null;
            }

            const key = {};

            for (const name of this.browse.key) {
                const index = this.browse.columns.findIndex((column) => column.name === name);
                const value = row[index];

                if (index < 0 || (isObject(value) && 'len' in value)) {
                    return null;
                }

                key[name] = value;
            }

            return key;
        },

        cellText(cell) {
            if (cell === null) {
                return 'NULL';
            }

            if (typeof cell === 'string') {
                return cell.length > 300 ? cell.slice(0, 300) + '…' : cell;
            }

            if ('$t' in cell) {
                return cell.$t.slice(0, 300) + '…';
            }

            return `[binary, ${this.bytes('len' in cell ? cell.len : Math.floor(cell.$b64.length * 3 / 4))}]`;
        },

        cellFullText(cell) {
            if (cell === null) {
                return 'NULL';
            }

            if (typeof cell === 'string') {
                return cell;
            }

            if ('$t' in cell) {
                return cell.$t;
            }

            return cell.$b64;
        },

        cellTruncated(cell) {
            return isObject(cell) && 'len' in cell;
        },

        cellClass(cell, column) {
            return {
                cell: true,
                num: column && column.numeric,
                null: cell === null,
                binary: isObject(cell) && '$b64' in cell,
            };
        },

        cellMeta() {
            const value = this.cell.value;

            if (value === null) {
                return ['NULL'];
            }

            const parts = [];

            if (isObject(value) && '$b64' in value) {
                parts.push('binary, shown as base64');
            } else if (this.cell.format) {
                parts.push(this.cell.format);
            }

            if (this.cellTruncated(value)) {
                parts.push(this.bytes(value.len));
            }

            return parts;
        },

        // ---- Structure ----------------------------------------------------

        async loadStructure() {
            this.structureLoading = true;

            try {
                this.structure = await this.api('structure', { query: { db: this.db, table: this.table } });
            } catch (error) {
                this.fail(error);
            } finally {
                this.structureLoading = false;
            }
        },

        // ---- SQL ----------------------------------------------------------

        /**
         * Draw the highlighted copy of the editor's text behind it. Built
         * from text nodes, never HTML, so nothing in a query can become
         * markup.
         */
        paintSql(sql) {
            const target = this.$refs.sqlHighlight;

            if (!target) {
                return;
            }

            const fragment = document.createDocumentFragment();

            tokenizeSql(sql).forEach(([kind, text]) => {
                if (kind === '') {
                    fragment.appendChild(document.createTextNode(text));
                    return;
                }

                const span = document.createElement('span');
                span.className = 'sql-' + kind;
                span.textContent = text;
                fragment.appendChild(span);
            });

            // A final newline needs a line after it to take up room, as it
            // does in the textarea.
            fragment.appendChild(document.createTextNode('\n'));
            target.replaceChildren(fragment);
            this.$nextTick(() => this.syncSqlScroll());
        },

        syncSqlScroll() {
            const editor = this.$refs.sqlEditor;
            const target = this.$refs.sqlHighlight;

            if (editor && target) {
                target.scrollTop = editor.scrollTop;
                target.scrollLeft = editor.scrollLeft;
            }
        },

        sqlKeydown(event) {
            if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
                event.preventDefault();
                this.runSql(false);
            }

            // Tab indents rather than leaving the editor.
            if (event.key === 'Tab' && !event.shiftKey && !event.metaKey && !event.ctrlKey && !event.altKey) {
                event.preventDefault();
                const editor = event.target;
                const start = editor.selectionStart;
                this.sql = this.sql.slice(0, start) + '    ' + this.sql.slice(editor.selectionEnd);
                this.$nextTick(() => { editor.selectionStart = editor.selectionEnd = start + 4; });
            }
        },

        explainSql() {
            const text = this.sql.trim().replace(/;\s*$/, '');

            if (text.includes(';')) {
                this.notify('Explain works on one statement at a time.', 'error');
                return;
            }

            this.execute('EXPLAIN ' + text, false);
        },

        runSql(confirmed) {
            this.execute(this.sql, confirmed);
        },

        async execute(sql, confirmed) {
            await this.run(async () => {
                const data = await this.api('query', { query: { db: this.db }, body: { sql, confirmed } });

                if (data.confirm) {
                    this.confirmation = data.confirm;
                    this.modalTitle = 'Run These Statements?';
                    this.modal = 'confirm';
                    return;
                }

                this.remember(this.sql);
                this.lastSql = sql;
                this.sqlResults = data.results;
                this.sqlTotal = data.total;

                // A USE among the statements, or a table created or dropped.
                if (data.database && data.database !== this.db && this.databases.some((d) => d.name === data.database)) {
                    this.db = data.database;
                    this.table = null;
                }

                this.loadTables();
            }, 'sql');
        },

        /**
         * Signing out takes the console's history along: its statements may
         * hold data, and the tab may be someone else's next.
         */
        forgetHistory() {
            this.history = [];

            try {
                window.sessionStorage.removeItem(HISTORY_KEY);
            } catch {
                // Nothing was kept in a blocked store.
            }
        },

        remember(sql) {
            const entry = sql.trim();

            if (entry === '') {
                return;
            }

            this.history = [entry, ...this.history.filter((item) => item !== entry)].slice(0, HISTORY_SIZE);

            try {
                window.sessionStorage.setItem(HISTORY_KEY, JSON.stringify(this.history));
            } catch {
                // History is a convenience; a full or blocked store is fine.
            }
        },

        sqlStopped() {
            const last = this.sqlResults[this.sqlResults.length - 1];

            if (!last || !last.error) {
                return '';
            }

            const ran = this.sqlResults.length - 1;
            const skipped = this.sqlTotal - this.sqlResults.length;

            return `Stopped at statement ${last.index + 1}.`
                + (ran > 0 ? ` The ${ran === 1 ? 'statement' : ran + ' statements'} before it did run.` : '')
                + (skipped > 0 ? ` ${skipped} after it did not.` : '');
        },

        affectedLabel(set) {
            const parts = [`${set.affected.toLocaleString()} row${set.affected === 1 ? '' : 's'} affected`];

            if (set.insertId) {
                parts.push(`insert id ${set.insertId}`);
            }

            if (set.info) {
                parts.push(set.info);
            }

            return parts;
        },

        rowCountLabel(set) {
            if (set.truncated) {
                return `Showing ${set.rows.length.toLocaleString()} rows; the result has more.`;
            }

            return `${set.rowCount.toLocaleString()} row${set.rowCount === 1 ? '' : 's'}`;
        },

        // ---- Editing rows -------------------------------------------------

        canWrite() {
            return !this.session.readonly;
        },

        /**
         * Whether the server offers a feature. Everything is on MariaDB and
         * MySQL; PostgreSQL leaves out the features written for those alone
         * (structure editing, SQL dumps and imports, routines, find and
         * replace, table maintenance). A session from before the list existed
         * offers everything, as it did.
         */
        can(feature) {
            const features = this.session && this.session.server ? this.session.server.features : undefined;
            return !Array.isArray(features) || features.includes(feature);
        },

        isView() {
            const current = this.currentTable();
            return Boolean(current && current.view);
        },

        rowsEditable() {
            return this.canWrite() && Array.isArray(this.browse.key) && !this.isView();
        },

        fieldModes(field) {
            const modes = ['value'];

            if (field.nullable) {
                modes.push('null');
            }

            if (this.editor.mode === 'insert') {
                modes.push('default');
            }

            return modes;
        },

        async openEditor(r, focus = null) {
            const key = this.rowKey(this.browse.rows[r]);

            if (key === null) {
                this.notify('This row cannot be picked out on its own, so it cannot be edited here.', 'error');
                return;
            }

            this.editor = { ...emptyEditor(), loading: true, key };
            this.modalTitle = `Edit Row in ${this.table}`;
            this.modal = 'row';

            try {
                const data = await this.api('row', { query: { db: this.db, table: this.table, key: JSON.stringify(key) } });
                const texts = {};
                const modes = {};
                const locked = {};

                data.fields.forEach((field) => {
                    const value = data.values[field.name];
                    locked[field.name] = isObject(value) && 'len' in value;
                    modes[field.name] = value === null ? 'null' : 'value';
                    texts[field.name] = value === null ? '' : (typeof value === 'string' ? value : (value.$b64 ?? value.$t));
                });

                this.editor = { ...this.editor, loading: false, fields: data.fields, texts, modes, locked, original: { texts: { ...texts }, modes: { ...modes } } };

                if (focus !== null) {
                    this.$nextTick(() => document.getElementById('field-' + focus)?.focus());
                }
            } catch (error) {
                this.modal = null;
                this.fail(error);
            }
        },

        async openInsert() {
            this.editor = { ...emptyEditor(), mode: 'insert', loading: true };
            this.modalTitle = `Insert a Row into ${this.table}`;
            this.modal = 'row';

            try {
                const fields = await this.api('fields', { query: { db: this.db, table: this.table } });
                const texts = {};
                const modes = {};

                fields.forEach((field) => {
                    texts[field.name] = field.options && field.dataType === 'enum' && !field.nullable ? field.options[0] : '';
                    modes[field.name] = field.autoIncrement || field.default !== null ? 'default' : (field.nullable ? 'null' : 'value');
                });

                this.editor = { ...this.editor, loading: false, fields, texts, modes, original: { texts: { ...texts }, modes: { ...modes } } };
                this.$nextTick(() => this.focusModal('[id^="field-"]'));
            } catch (error) {
                this.modal = null;
                this.fail(error);
            }
        },

        /**
         * Whether the row editor holds anything that was not saved.
         */
        editorDirty() {
            const { fields, texts, modes, original } = this.editor;

            return fields.some((field) => texts[field.name] !== original.texts[field.name] || modes[field.name] !== original.modes[field.name]);
        },

        /**
         * The value a field sends, or undefined to leave the column out.
         */
        fieldValue(field) {
            const mode = this.editor.modes[field.name];

            if (field.generated || this.editor.locked[field.name] || mode === 'default') {
                return undefined;
            }

            if (mode === 'null') {
                return null;
            }

            const text = this.editor.texts[field.name] ?? '';

            if (field.binary) {
                const b64 = text.replace(/\s+/g, '');

                try {
                    atob(b64);
                } catch {
                    throw new Error(`${field.name} is not valid base64.`);
                }

                return { $b64: b64 };
            }

            return text;
        },

        async saveRow(asNew) {
            await this.run(async () => {
                const values = {};
                const inserting = this.editor.mode === 'insert' || asNew;

                this.editor.fields.forEach((field) => {
                    // A copy gets a new auto-increment number, not the old one.
                    if (asNew && field.autoIncrement) {
                        return;
                    }

                    const changed = this.editor.modes[field.name] !== this.editor.original.modes[field.name]
                        || this.editor.texts[field.name] !== this.editor.original.texts[field.name];

                    if (!inserting && !changed) {
                        return;
                    }

                    const value = this.fieldValue(field);

                    if (value !== undefined) {
                        values[field.name] = value;
                    }
                });

                if (asNew && this.editor.fields.some((field) => this.editor.locked[field.name])) {
                    throw new Error('This row has values too long to copy here.');
                }

                if (inserting) {
                    const data = await this.api('insert', { query: { db: this.db, table: this.table }, body: { values } });
                    this.notify(data.insertId ? `Row inserted (id ${data.insertId}).` : 'Row inserted.');
                } else {
                    if (Object.keys(values).length === 0) {
                        this.notify('Nothing was changed.');
                        this.modal = null;
                        return;
                    }

                    await this.api('update', { query: { db: this.db, table: this.table }, body: { key: this.editor.key, values } });
                    this.notify('Row saved.');
                }

                this.modal = null;
                await Promise.all([this.loadRows(), this.loadTables()]);
            }, asNew ? 'duplicate' : 'save');
        },

        confirmDeleteRow() {
            const key = this.editor.key;

            this.confirmDanger({
                title: 'Delete This Row?',
                message: `The row is removed from ${this.table} for good.`,
                label: 'Delete Row',
                run: () => this.deleteRows([key]),
            });
        },

        confirmDeleteRows() {
            const keys = this.selectedRows.map((index) => this.rowKey(this.browse.rows[index]));

            if (keys.some((key) => key === null)) {
                this.notify('Some of the selected rows cannot be picked out on their own.', 'error');
                return;
            }

            this.confirmDanger({
                title: `Delete ${keys.length} Row${keys.length === 1 ? '' : 's'}?`,
                message: `The selected rows are removed from ${this.table} for good.`,
                label: 'Delete',
                run: () => this.deleteRows(keys),
            });
        },

        async deleteRows(keys) {
            const data = await this.api('delete', { query: { db: this.db, table: this.table }, body: { keys } });
            this.notify(`${data.deleted} row${data.deleted === 1 ? '' : 's'} deleted.`);
            await Promise.all([this.loadRows(), this.loadTables()]);
        },

        confirmDanger(options) {
            this.danger = { phrase: '', typed: '', label: 'Continue', ...options };
            this.modalTitle = options.title;
            this.modal = 'danger';
        },

        async runDanger() {
            if (this.danger.phrase && this.danger.typed !== this.danger.phrase) {
                return;
            }

            await this.run(async () => {
                await this.danger.run();
                this.modal = null;
            }, 'danger');
        },

        // ---- Table operations ---------------------------------------------

        confirmTableOperation(tables, operation) {
            const list = tables.length === 1 ? tables[0] : `${tables.length} Tables`;
            const text = {
                empty: [`Empty ${list}?`, 'Every row is deleted, one by one, so triggers run and the auto-increment counter is kept.', 'Empty'],
                truncate: [`Truncate ${list}?`, 'Every row is removed at once and the auto-increment counter starts again from 1.', 'Truncate'],
                drop: [`Drop ${list}?`, 'The table and all of its rows are removed for good.', 'Drop'],
            }[operation];

            this.confirmDanger({
                title: text[0],
                message: text[1] + (tables.length > 1 ? ' Tables: ' + tables.join(', ') + '.' : ''),
                label: text[2],
                phrase: tables.length === 1 ? tables[0] : this.db,
                run: async () => {
                    await this.api('table', { query: { db: this.db }, body: { tables, operation } });
                    this.notify(`${text[2]}: done.`);
                    this.tableSelection = [];

                    if (operation === 'drop' && tables.includes(this.table)) {
                        this.openOverview();
                        return;
                    }

                    await this.loadTables();

                    if (this.table && this.tab === 'browse') {
                        await this.loadRows();
                    }
                },
            });
        },

        async maintain(tables, operation) {
            await this.run(async () => {
                const data = await this.api('table', { query: { db: this.db }, body: { tables, operation } });
                this.messages = data.messages;
                this.modalTitle = operation.charAt(0).toUpperCase() + operation.slice(1);
                this.modal = 'messages';
                await this.loadTables();
            }, 'maintain');
        },

        openRename() {
            this.renameTo = this.table;
            this.modalTitle = `Rename ${this.table}`;
            this.modal = 'rename';
        },

        async rename() {
            await this.run(async () => {
                const name = this.renameTo.trim();
                await this.api('table', { query: { db: this.db }, body: { tables: [this.table], operation: 'rename', name } });
                this.modal = null;
                this.notify(`Renamed to ${name}.`);
                this.table = name;
                this.structure = null;
                await this.loadTables();
                await this.setTab(this.tab);
            }, 'rename');
        },

        // ---- Export ---------------------------------------------------------

        openExport(tables) {
            this.exportOptions = { tables: [...tables], structure: true, data: true, gzip: false };
            this.modalTitle = tables.length === 1 ? `Export ${tables[0]}` : `Export ${this.db}`;
            this.modal = 'export';
        },

        submitExport() {
            this.download({
                format: 'sql',
                db: this.db,
                tables: JSON.stringify(this.exportOptions.tables),
                structure: this.exportOptions.structure ? '1' : '',
                data: this.exportOptions.data ? '1' : '',
                gzip: this.exportOptions.gzip ? '1' : '',
            });
            this.modal = null;
        },

        exportCsv() {
            this.download({
                format: 'csv',
                db: this.db,
                table: this.table,
                filters: JSON.stringify(this.appliedFilters),
                q: this.appliedSearch,
            });
        },

        exportQueryCsv() {
            this.download({ format: 'csv', db: this.db, sql: this.lastSql });
        },

        /**
         * Downloads are a plain form post: the browser streams the file to
         * disk itself, however large it is.
         */
        download(fields) {
            const form = document.createElement('form');
            form.method = 'post';
            form.action = 'export.php';
            form.hidden = true;

            Object.entries({ csrf: this.csrf, ...fields }).forEach(([name, value]) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                input.value = value ?? '';
                form.appendChild(input);
            });

            document.body.appendChild(form);
            form.submit();
            form.remove();
            this.notify('The download will start in a moment.');
        },

        // ---- Import ---------------------------------------------------------

        openImport() {
            this.importJob = null;
            this.modalTitle = `Import into ${this.db}`;
            this.modal = 'import';
        },

        async importRequest(action, { id = null, offset = null, sent = null, last = false, json = null, body = null } = {}) {
            const params = new URLSearchParams({ action });

            if (id !== null) params.set('id', id);
            if (offset !== null) params.set('offset', String(offset));
            if (sent !== null) params.set('sent', String(sent));
            if (last) params.set('last', '1');

            const headers = { Accept: 'application/json', 'X-CSRF-Token': this.csrf };

            if (json !== null) {
                headers['Content-Type'] = 'application/json';
            }

            this.pending++;

            try {
                // A part of the import that is still running, after an
                // answer that never arrived, may take its whole budget.
                const response = await this.send('import.php?' + params.toString(), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers,
                    body: json !== null ? JSON.stringify(json) : body,
                }, 30);

                return await this.unwrap(response);
            } finally {
                this.pending--;
            }
        },

        async startImport() {
            const file = this.$refs.importFile && this.$refs.importFile.files[0];

            if (!file) {
                return;
            }

            this.importCancelled = false;

            await this.importing(async () => {
                this.importFeed = await this.openImportFeed(file);
                this.importJob = await this.importRequest('start', { json: { name: file.name, size: file.size, db: this.db } });

                await this.pumpImport();
            });
        },

        async skipImport() {
            await this.importing(async () => {
                this.importJob = await this.importRequest('skip', { id: this.importJob.id });

                await this.pumpImport();
            });
        },

        /**
         * Open the chosen file as a stream of plain SQL. A gzipped file is
         * unpacked here, in the page, so the server is only ever sent SQL
         * and never has to hold the archive. What tells a gzipped file is
         * its first two bytes, not its name.
         */
        async openImportFeed(file) {
            const magic = new Uint8Array(await file.slice(0, 2).arrayBuffer());
            const gzipped = magic[0] === 0x1f && magic[1] === 0x8b;

            if (gzipped && typeof DecompressionStream === 'undefined') {
                throw new Error('This browser cannot unpack a .gz file. Unpack it and upload the .sql file.');
            }

            // read: bytes of the file taken so far, for the progress bar.
            // rest: SQL read past the end of a part. part: the part being
            // sent, kept until the server has it.
            const feed = { gzipped, read: 0, ended: false, rest: null, part: null, reader: null };

            let stream = file.stream().pipeThrough(new TransformStream({
                transform(chunk, controller) {
                    feed.read += chunk.byteLength;
                    controller.enqueue(chunk);
                },
            }));

            if (gzipped) {
                stream = stream.pipeThrough(new DecompressionStream('gzip'));
            }

            feed.reader = stream.getReader();

            return feed;
        },

        /**
         * Read the next part of the file: up to IMPORT_CHUNK bytes of SQL,
         * and empty once the file has ended on a part's boundary.
         */
        async nextImportPart(feed) {
            const pieces = feed.rest ? [feed.rest] : [];
            let size = feed.rest ? feed.rest.byteLength : 0;

            feed.rest = null;

            while (size < IMPORT_CHUNK && !feed.ended) {
                let result;

                try {
                    result = await feed.reader.read();
                } catch (error) {
                    throw new Error(feed.gzipped ? 'The file is not a valid gzip archive.' : `The file could not be read: ${error.message}`);
                }

                if (result.done) {
                    feed.ended = true;
                } else {
                    pieces.push(result.value);
                    size += result.value.byteLength;
                }
            }

            const blob = new Blob(pieces);

            if (blob.size <= IMPORT_CHUNK) {
                return blob;
            }

            feed.rest = new Uint8Array(await blob.slice(IMPORT_CHUNK).arrayBuffer());

            return blob.slice(0, IMPORT_CHUNK);
        },

        /**
         * Send the part the feed holds. The server stores it and runs what
         * it can before it answers.
         *
         * A request that fails without an answer may still have got there,
         * so the import is asked where it stands before the part is sent
         * again: one the server has is not stored twice, and an answer that
         * was lost (a statement that failed, say) is not lost with it.
         */
        async sendImportPart(job, feed) {
            const last = feed.ended && feed.rest === null;

            for (let attempt = 0; ; attempt++) {
                try {
                    return await this.importRequest('chunk', { id: job.id, offset: job.received, sent: feed.read, last, body: feed.part });
                } catch (error) {
                    let status = null;

                    try {
                        status = await this.importRequest('status', { id: job.id });
                    } catch {
                        // Not reachable either: counted as one more attempt.
                    }

                    if (status !== null && status.received === job.received + feed.part.size && (!last || status.complete)) {
                        return status;
                    }

                    if ((status !== null && status.state !== 'running') || attempt >= 3 || this.importCancelled) {
                        throw error;
                    }

                    await sleep(2000 * (attempt + 1));
                }
            }
        },

        /**
         * Feed the import and run it until it is done, fails or is stopped.
         *
         * Parts are sent while little is waiting on the server. Once much
         * is, the page only asks the server to run, until the backlog is
         * down again. A run that got nowhere with the file still open means
         * a statement larger than the high-water mark, which needs the next
         * part to be finished: that part is sent, and the server refuses
         * one that would outgrow what it may hold.
         */
        async pumpImport() {
            const feed = this.importFeed;
            let job = this.importJob;
            let stalled = false;

            while (job.state === 'running' && !this.importCancelled) {
                if (!job.complete && (job.backlog <= IMPORT_HIGH_WATER || stalled)) {
                    feed.part = feed.part || await this.nextImportPart(feed);
                    job = await this.sendImportPart(job, feed);
                    feed.part = null;
                    stalled = false;
                } else {
                    const offset = job.offset;

                    job = await this.importRequest('run', { id: job.id });

                    if (job.busy) {
                        await sleep(1000);
                    } else {
                        stalled = job.offset === offset && !job.complete;
                    }
                }

                if (!this.importCancelled) {
                    this.importJob = job;
                }
            }

            if (job.state === 'done' && !this.importCancelled) {
                this.closeImportFeed();
                this.notify(`Import finished: ${job.statements.toLocaleString()} statements.`);
            }
        },

        /**
         * Let go of the file once nothing more will be read from it.
         */
        closeImportFeed() {
            const feed = this.importFeed;

            this.importFeed = null;

            if (feed && feed.reader) {
                feed.reader.cancel().catch(() => {});
            }
        },

        /**
         * Run an import step, turning a failed request into a failed job
         * rather than a lost one, and refreshing what it may have changed.
         */
        async importing(step) {
            try {
                await step();
            } catch (error) {
                if (!this.importCancelled) {
                    this.importJob = { ...(this.importJob || { name: '', statements: 0 }), state: 'failed', canSkip: false, error: { line: '?', message: error.message, sql: '' } };
                }
            } finally {
                this.loadTables();
            }
        },

        async cancelImport() {
            this.importCancelled = true;
            const job = this.importJob;
            this.importJob = { ...job, state: 'cancelled' };
            this.closeImportFeed();

            if (job && job.id) {
                try {
                    await this.importRequest('cancel', { id: job.id });
                } catch {
                    // Already finished or gone: there is nothing left to stop.
                }
            }
        },

        /**
         * Close the dialog. A failed import that is not going to be carried
         * on is removed now rather than waiting on the server for a day.
         */
        async closeImport() {
            const job = this.importJob;
            this.importJob = null;
            this.modal = null;
            this.closeImportFeed();

            if (job && job.id && job.state === 'failed') {
                this.importCancelled = true;

                try {
                    await this.importRequest('cancel', { id: job.id });
                } catch {
                    // Gone already.
                }
            }
        },

        /**
         * How far the import is: the share of the file that has been read,
         * scaled by how much of what was sent has been run. The size of the
         * SQL inside a gzipped file is not known until it has all been read.
         */
        importPercent() {
            const job = this.importJob;

            if (!job) return 0;
            if (job.state === 'done') return 100;
            if (!job.size || !job.received) return 0;

            return Math.min(99, Math.floor((job.sent / job.size) * (job.offset / job.received) * 100));
        },

        importStatus() {
            const job = this.importJob;
            const statements = `${(job.statements || 0).toLocaleString()} statement${job.statements === 1 ? '' : 's'}`;

            return {
                running: job.complete
                    ? `Running… ${statements} so far, ${this.bytes(job.backlog || 0)} to go`
                    : `Uploading and running… ${statements} so far, ${this.bytes(job.sent || 0)} of ${this.bytes(job.size)} sent`,
                done: `Finished: ${statements} ran.`,
                failed: `Stopped at an error after ${statements}. Those statements stay applied.`,
                cancelled: `Stopped after ${statements}. Those statements stay applied.`,
            }[job.state] || '';
        },

        // ---- Structure ------------------------------------------------------

        structureEditable() {
            return this.canWrite() && this.can('structure-editing') && this.structure !== null && !this.structure.table.view;
        },

        defaultLength(type) {
            return DEFAULT_LENGTHS[type] || '';
        },

        typeTakesLength(type) {
            return LENGTH_TYPES.includes(type);
        },

        typeIsText(type) {
            return TEXT_TYPES.includes(type);
        },

        async loadDesign() {
            this.designLoading = true;

            try {
                this.design = await this.api('design', { query: { db: this.db, table: this.table } });
                this.collations = this.design.collations;
            } finally {
                this.designLoading = false;
            }
        },

        async loadCollations() {
            if (this.collations.length === 0) {
                try {
                    this.collations = await this.api('collations', { query: { db: this.db } });
                } catch {
                    // Only suggestions; the field still takes any name.
                }
            }
        },

        async openColumn(name) {
            this.column = null;
            this.modalTitle = name === null ? `Add a Column to ${this.table}` : `Change Column ${name}`;
            this.modal = 'column';

            try {
                await this.loadDesign();
            } catch (error) {
                this.modal = null;
                this.fail(error);
                return;
            }

            if (name === null) {
                this.column = {
                    name: '', type: 'VARCHAR', length: '255', valuesText: '', unsigned: false, nullable: true,
                    default: { kind: 'none', value: '' }, onUpdateCurrentTimestamp: false, autoIncrement: false,
                    collation: '', comment: '', original: null, position: 'last',
                };
                return;
            }

            const described = this.design.columns.find((column) => column.name === name);

            if (described.generated) {
                this.modal = null;
                this.notify('A generated column is changed with ALTER TABLE in the SQL tab.', 'error');
                return;
            }

            this.column = { ...described, default: { ...described.default }, valuesText: described.values.join('\n'), original: name, position: 'keep' };
        },

        columnPositions() {
            if (!this.design || !this.column) {
                return [];
            }

            const others = this.design.columns.map((column) => column.name).filter((name) => name !== this.column.original);
            const first = this.column.original === null ? [['last', 'At the end'], ['first', 'First']] : [['keep', 'Where it is'], ['first', 'First']];

            return [...first, ...others.map((name) => ['after:' + name, 'After ' + name])];
        },

        columnPayload(column) {
            return {
                name: column.name.trim(),
                type: column.type,
                length: ['ENUM', 'SET'].includes(column.type) ? '' : String(column.length || '').trim(),
                values: String(column.valuesText || '').split('\n').map((value) => value.trim()).filter((value) => value !== ''),
                unsigned: Boolean(column.unsigned),
                nullable: Boolean(column.nullable),
                default: { kind: column.default.kind, value: column.default.value },
                onUpdateCurrentTimestamp: Boolean(column.onUpdateCurrentTimestamp),
                autoIncrement: Boolean(column.autoIncrement),
                collation: TEXT_TYPES.includes(column.type) ? String(column.collation || '').trim() : '',
                comment: column.comment || '',
            };
        },

        submitColumn() {
            const position = this.column.position === 'first'
                ? 'first'
                : (String(this.column.position).startsWith('after:') ? { after: this.column.position.slice(6) } : null);

            const change = this.column.original === null
                ? { operation: 'add-column', column: this.columnPayload(this.column), position }
                : { operation: 'modify-column', name: this.column.original, column: this.columnPayload(this.column), position };

            this.reviewSchema(change, this.modalTitle, false, 'column');
        },

        openIndex() {
            this.indexForm = { kind: 'index', name: '', columns: [{ name: this.structure.columns[0].name, length: '' }] };
            this.modalTitle = `Add an Index to ${this.table}`;
            this.modal = 'index';
        },

        submitIndex() {
            this.reviewSchema({ operation: 'add-index', index: this.indexForm }, this.modalTitle, false, 'index');
        },

        openTableOptions() {
            const table = this.structure.table;
            this.optionsForm = { engine: table.engine || 'InnoDB', collation: table.collation || '', comment: table.comment || '', convert: false };
            this.modalTitle = `Options of ${this.table}`;
            this.modal = 'options';
            this.loadCollations();
        },

        submitTableOptions() {
            const table = this.structure.table;
            const change = { operation: 'options' };

            // Only what changed: even ENGINE=InnoDB on an InnoDB table rebuilds it.
            if (this.optionsForm.engine !== table.engine) change.engine = this.optionsForm.engine;
            if (this.optionsForm.collation.trim() !== (table.collation || '')) change.collation = this.optionsForm.collation.trim();
            if (this.optionsForm.comment !== (table.comment || '')) change.comment = this.optionsForm.comment;

            if (this.optionsForm.convert && this.optionsForm.collation.trim() !== '') {
                change.collation = this.optionsForm.collation.trim();
                change.convert = true;
            }

            if (Object.keys(change).length === 1) {
                this.notify('Nothing was changed.');
                return;
            }

            this.reviewSchema(change, this.modalTitle, false, 'options');
        },

        blankColumn() {
            return { name: '', type: 'VARCHAR', length: '255', defaultText: '', nullable: true, autoIncrement: false, primary: false, unsigned: false };
        },

        openCreateTable() {
            this.newTable = {
                name: '',
                engine: 'InnoDB',
                collation: '',
                columns: [
                    { name: 'id', type: 'INT', length: '', defaultText: '', nullable: false, autoIncrement: true, primary: true, unsigned: true },
                    this.blankColumn(),
                ],
            };
            this.modalTitle = `New Table in ${this.db}`;
            this.modal = 'create-table';
            this.loadCollations();
        },

        submitCreateTable() {
            const columns = this.newTable.columns.filter((column) => column.name.trim() !== '').map((column) => {
                const text = column.defaultText.trim();
                const upper = text.toUpperCase();
                const list = ['ENUM', 'SET'].includes(column.type);

                return {
                    name: column.name.trim(),
                    type: column.type,
                    length: list ? '' : column.length,
                    values: list ? column.length.split(',').map((value) => value.trim()).filter((value) => value !== '') : [],
                    unsigned: Boolean(column.unsigned),
                    nullable: column.nullable,
                    default: text === ''
                        ? { kind: 'none' }
                        : (upper === 'NULL' ? { kind: 'null' } : (/^CURRENT_TIMESTAMP(\(\))?$/.test(upper) ? { kind: 'current_timestamp' } : { kind: 'value', value: column.defaultText })),
                    autoIncrement: column.autoIncrement,
                    primary: column.primary,
                };
            });

            this.reviewSchema({
                operation: 'create-table',
                name: this.newTable.name.trim(),
                engine: this.newTable.engine,
                collation: this.newTable.collation.trim(),
                columns,
            }, this.modalTitle, false, 'create-table');
        },

        /**
         * Build a structure change on the server without running it, and
         * show the statement for the user to run or go back from.
         */
        async reviewSchema(change, title, destructive, back = null) {
            await this.run(async () => {
                const full = change.operation === 'create-table' ? change : { ...change, table: this.table };
                const data = await this.api('schema', { query: { db: this.db }, body: { change: full, preview: true } });

                this.review = { sql: data.sql, change: full, destructive, back, backTitle: this.modalTitle };
                this.modalTitle = title;
                this.modal = 'review';
            }, 'preview');
        },

        backFromReview() {
            if (this.review.back) {
                this.modal = this.review.back;
                this.modalTitle = this.review.backTitle;
            } else {
                this.modal = null;
            }
        },

        async runSchema() {
            await this.run(async () => {
                const change = this.review.change;
                await this.api('schema', { query: { db: this.db }, body: { change, preview: false } });

                this.modal = null;
                this.notify('Done.');
                await this.loadTables();

                if (change.operation === 'create-table') {
                    await this.openTable(change.name, { tab: 'structure' });
                    return;
                }

                this.structure = null;
                this.browse = emptyBrowse();
                await this.loadStructure();
            }, 'schema');
        },

        openForeignKey() {
            const candidates = this.tables.filter((item) => !item.view);
            const other = candidates.find((item) => item.name !== this.table) || candidates[0];

            this.foreignKey = {
                name: '',
                referencedTable: other ? other.name : this.table,
                onDelete: 'RESTRICT',
                onUpdate: 'RESTRICT',
                pairs: [{ column: this.structure.columns[0].name, referenced: '' }],
                referencedColumns: [],
            };
            this.modalTitle = `Add a Foreign Key to ${this.table}`;
            this.modal = 'foreign-key';
            this.loadReferencedColumns();
        },

        async loadReferencedColumns() {
            try {
                const fields = await this.api('fields', { query: { db: this.db, table: this.foreignKey.referencedTable } });
                const names = fields.map((field) => field.name);
                // The referenced side is almost always the key: start there.
                const preferred = (fields.find((field) => field.autoIncrement) || fields[0] || { name: '' }).name;

                this.foreignKey.referencedColumns = names;
                this.foreignKey.pairs.forEach((pair) => {
                    if (!names.includes(pair.referenced)) {
                        pair.referenced = preferred;
                    }
                });
            } catch (error) {
                this.fail(error);
            }
        },

        submitForeignKey() {
            const key = this.foreignKey;

            this.reviewSchema({
                operation: 'add-foreign-key',
                foreignKey: {
                    name: key.name.trim(),
                    referencedTable: key.referencedTable,
                    columns: key.pairs.map((pair) => pair.column),
                    referencedColumns: key.pairs.map((pair) => pair.referenced),
                    onDelete: key.onDelete,
                    onUpdate: key.onUpdate,
                },
            }, this.modalTitle, false, 'foreign-key');
        },

        // ---- Routines and events --------------------------------------------

        async openObjects() {
            this.table = null;
            this.tab = 'objects';
            this.pane = 'detail';
            await this.loadObjects();
        },

        async loadObjects() {
            this.objectsLoading = true;

            try {
                this.objects = await this.api('objects', { query: { db: this.db } });
            } catch (error) {
                this.fail(error);
            } finally {
                this.objectsLoading = false;
            }
        },

        objectGroups() {
            return [
                { type: 'procedure', title: 'Procedures', items: this.objects.procedures },
                { type: 'function', title: 'Functions', items: this.objects.functions },
                { type: 'trigger', title: 'Triggers', items: this.objects.triggers },
                { type: 'event', title: 'Events', items: this.objects.events },
                { type: 'view', title: 'Views', items: this.objects.views },
            ];
        },

        objectSummary(type, item) {
            return {
                procedure: () => (item.comment || ''),
                function: () => 'returns ' + item.returns,
                trigger: () => `${item.timing.toLowerCase()} ${item.event.toLowerCase()} on ${item.table}`,
                event: () => `${item.schedule}, ${item.status.toLowerCase()}` + (item.lastRun ? `, last ran ${item.lastRun}` : ''),
                view: () => '',
            }[type]();
        },

        async showDefinition(type, name) {
            await this.run(async () => {
                const data = await this.api('definition', { query: { db: this.db, type, name } });
                this.definition = { type, name, sql: data.sql };
                this.modalTitle = `${type.charAt(0).toUpperCase() + type.slice(1)} ${name}`;
                this.modal = 'definition';
            }, 'definition');
        },

        /**
         * Open an object's definition in the SQL editor as a script that
         * replaces it: drop, then create again.
         */
        async editDefinition(type, name, sql = null) {
            if (sql === null) {
                try {
                    sql = (await this.api('definition', { query: { db: this.db, type, name } })).sql;
                } catch (error) {
                    this.fail(error);
                    return;
                }
            }

            if (sql === null) {
                this.notify('The server does not show this definition to you.', 'error');
                return;
            }

            const drop = `DROP ${type.toUpperCase()} IF EXISTS ${quoteIdentifier(name)};\n`;

            this.modal = null;
            this.table = null;
            this.sqlResults = [];
            this.sql = type === 'view'
                ? `${drop}${withoutDefiner(sql)};\n`
                : `${drop}DELIMITER ;;\n${withoutDefiner(sql)};;\nDELIMITER ;\n`;
            this.openSql(null);
        },

        newObject(kind) {
            const table = this.tables.find((item) => !item.view);

            this.table = null;
            this.sqlResults = [];
            this.sql = OBJECT_TEMPLATES[kind](table ? table.name : 'table_name');
            this.openSql(null);
        },

        confirmDropObject(type, name) {
            this.confirmDanger({
                title: `Drop the ${type.charAt(0).toUpperCase() + type.slice(1)} ${name}?`,
                message: `The ${type} is removed for good. Anything that uses it stops working.`,
                label: 'Drop',
                phrase: name,
                run: async () => {
                    await this.api('drop-object', { query: { db: this.db }, body: { type, name } });
                    this.notify(`Dropped ${name}.`);
                    await Promise.all([this.loadObjects(), this.loadTables()]);
                },
            });
        },

        // ---- Search ---------------------------------------------------------

        openSearch() {
            this.table = null;
            this.tab = 'search';
            this.pane = 'detail';
            this.$nextTick(() => this.$refs.databaseSearch.focus());
        },

        async searchDatabase() {
            const term = this.dbSearch.term.trim();

            await this.run(async () => {
                const result = await this.api('search', { query: { db: this.db, q: term } });
                this.dbSearch = { term, result: { ...result, term } };
            }, 'search');
        },

        searchSummary() {
            const result = this.dbSearch.result;
            const tables = result.results.length;

            if (tables === 0) {
                return `"${result.term}" was not found in the ${result.searched} tables searched.`;
            }

            const rows = result.results.reduce((sum, hit) => sum + hit.matches, 0);

            return `"${result.term}" is in ${rows.toLocaleString()} row${rows === 1 ? '' : 's'} of ${tables} table${tables === 1 ? '' : 's'}.`;
        },

        async openSearchHit(table) {
            this.resetBrowse();
            this.search = this.appliedSearch = this.dbSearch.result.term;
            await this.openTable(table, { tab: 'browse', keepState: true });
        },

        // ---- Find and replace ---------------------------------------------------

        async previewReplace() {
            const { search, replace } = this.replacer;

            await this.run(async () => {
                const preview = await this.api('replace-preview', { query: { db: this.db, q: search, r: replace } });
                this.replacer = { ...this.replacer, preview: { ...preview, search, replace }, done: false, changed: {} };
            }, 'replace-preview');
        },

        replaceSummary() {
            const preview = this.replacer.preview;
            const rows = preview.tables.reduce((sum, hit) => sum + hit.rows, 0);

            if (rows === 0 && preview.skipped.length === 0) {
                return `"${preview.search}" was not found in any table.`;
            }

            return `"${preview.search}" is in ${rows.toLocaleString()} row${rows === 1 ? '' : 's'} of ${preview.tables.length} table${preview.tables.length === 1 ? '' : 's'}. `
                + (this.replacer.done ? 'It has been replaced.' : 'Nothing has changed yet.');
        },

        replacedTotal() {
            return Object.values(this.replacer.changed).reduce((sum, count) => sum + count, 0);
        },

        confirmReplace() {
            const { search, replace } = this.replacer.preview;

            this.confirmDanger({
                title: 'Replace Everywhere?',
                message: `Every "${search}" in ${this.db} becomes "${replace}". This cannot be undone: if you have no backup, download one first.`,
                label: 'Replace',
                phrase: this.db,
                // Started, not awaited: it reports its own progress on the page.
                run: async () => { this.runReplace(); },
            });
        },

        /**
         * Replace in slices until the server says it is done, or the user
         * stops it. What has been replaced stays replaced either way.
         */
        async runReplace() {
            const { search, replace } = this.replacer.preview;
            let cursor = null;

            this.replacer = { ...this.replacer, running: true, done: false, stop: false, changed: {} };

            try {
                while (true) {
                    const data = await this.api('replace', { query: { db: this.db }, body: { search, replace, tables: [], cursor } });

                    Object.entries(data.changed).forEach(([table, count]) => {
                        this.replacer.changed[table] = (this.replacer.changed[table] || 0) + count;
                    });

                    if (data.done) {
                        this.replacer.done = true;
                        this.notify(`Replaced in ${this.replacedTotal().toLocaleString()} rows.`);
                        break;
                    }

                    if (this.replacer.stop) {
                        this.notify('Stopped. The rows already changed stay changed.');
                        break;
                    }

                    cursor = data.cursor;
                }
            } catch (error) {
                this.fail(error);
            } finally {
                this.replacer.running = false;
                this.loadTables();
            }
        },

        // ---- Processes --------------------------------------------------------

        async openProcesses() {
            this.processes = [];
            this.modalTitle = 'Processes';
            this.modal = 'processes';
            await this.loadProcesses();
        },

        async loadProcesses() {
            this.processesLoading = true;

            try {
                this.processes = await this.api('processes');
            } catch (error) {
                this.fail(error);
            } finally {
                this.processesLoading = false;
            }
        },

        async killProcess(id, connection) {
            await this.run(async () => {
                await this.api('kill', { body: { id, connection } });
                this.notify(connection ? 'Disconnected.' : 'Query stopped.');
                await this.loadProcesses();
            }, 'kill');
        },

        // ---- Modals and notices --------------------------------------------

        /**
         * Close the dialog. Escape or a press beside it can be a slip, so with
         * unsaved changes in the row editor those ask first.
         */
        closeModal(slip = false) {
            if (this.modalLocked()) {
                return;
            }

            if (slip && this.modal === 'row' && this.editorDirty()) {
                this.editor.discarding = true;
                return;
            }

            this.modal = null;
        },

        /**
         * A dialog takes the keyboard when it opens, and gives it back to what
         * opened it when it closes.
         */
        modalChanged(modal, before) {
            if (modal) {
                if (!before) {
                    focusBefore = document.activeElement;
                }

                this.$nextTick(() => this.focusModal());
            } else if (focusBefore) {
                if (focusBefore.isConnected) {
                    focusBefore.focus();
                }

                focusBefore = null;
            }
        },

        /**
         * Put the keyboard in the dialog's first field, or on the dialog when
         * it has none. A touch screen gets the dialog, so that it does not
         * raise its keyboard unasked.
         */
        focusModal(fields = 'input:not([type="hidden"]):not([type="checkbox"]):not([type="file"]), textarea, select') {
            const modal = this.$refs.modal;

            if (!this.modal) {
                return;
            }

            const field = window.matchMedia('(hover: hover)').matches
                ? [...modal.querySelectorAll(fields)].find((element) => element.offsetParent !== null && !element.disabled && !element.readOnly)
                : null;

            (field || modal).focus();

            if (field && field.tagName === 'INPUT') {
                field.select();
            }
        },

        /**
         * Tab stays inside the open dialog.
         */
        trapFocus(event) {
            const modal = this.$refs.modal;
            const stops = [...modal.querySelectorAll('button, input:not([type="hidden"]), select, textarea, a[href]')]
                .filter((element) => element.offsetParent !== null && !element.disabled);

            if (stops.length === 0) {
                event.preventDefault();
                return;
            }

            const first = stops[0];
            const last = stops[stops.length - 1];

            if (event.shiftKey && [first, modal].includes(document.activeElement)) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        },

        /**
         * A dialog whose work is running cannot be walked away from; the
         * import has a Stop button of its own for that.
         */
        modalLocked() {
            return this.action === 'danger'
                || this.action === 'schema'
                || (this.modal === 'import' && this.importJob !== null && this.importJob.state === 'running');
        },

        async copy(text) {
            try {
                await navigator.clipboard.writeText(text ?? '');
                this.notify('Copied.');
            } catch {
                this.notify('Copying is blocked in this browser.', 'error');
            }
        },

        notify(message, kind = 'success') {
            const id = Date.now() + Math.random();
            this.toasts.push({ id, message, kind });
            setTimeout(() => this.dismiss(id), kind === 'error' ? 7000 : 3000);
        },

        dismiss(id) {
            this.toasts = this.toasts.filter((toast) => toast.id !== id);
        },

        fail(error) {
            this.notify(error && error.message ? error.message : String(error), 'error');
        },

        shortcut(event) {
            const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(event.target.tagName);

            if (typing || this.modal || event.metaKey || event.ctrlKey || event.altKey) {
                return;
            }

            if (event.key === '/') {
                event.preventDefault();
                this.$refs.tableFilter.focus();
            }
        },

        // ---- Formatting ----------------------------------------------------

        rowsShort(item) {
            if (item.rows === null) {
                return '';
            }

            const n = item.rows;
            const prefix = item.rowsExact ? '' : '~';

            if (n < 1000) return prefix + n;
            if (n < 1e6) return prefix + (n / 1e3).toFixed(n < 1e4 ? 1 : 0) + 'k';
            return prefix + (n / 1e6).toFixed(n < 1e7 ? 1 : 0) + 'M';
        },

        rowsLong(item) {
            if (item.rows === null) {
                return '';
            }

            return `${item.rowsExact ? '' : '~'}${item.rows.toLocaleString()} rows`;
        },

        bytes(size) {
            if (size === null || size === undefined) {
                return '—';
            }

            const units = ['B', 'KB', 'MB', 'GB', 'TB'];
            let value = Number(size);
            let unit = 0;

            while (value >= 1024 && unit < units.length - 1) {
                value /= 1024;
                unit++;
            }

            return `${unit === 0 ? value : value.toFixed(1)} ${units[unit]}`;
        },
    }));

    // The database crumb in the top bar; reads databases and db from dbSimply.
    Alpine.data('dbPicker', () => ({
        open: false,
        query: '',
        active: 0,

        matches() {
            const query = this.query.trim().toLowerCase();
            return query ? this.databases.filter((database) => database.name.toLowerCase().includes(query)) : this.databases;
        },

        toggle() {
            if (this.open) {
                this.close();
                return;
            }

            this.query = '';
            this.active = Math.max(0, this.databases.findIndex((database) => database.name === this.db));
            this.open = true;
            this.$nextTick(() => {
                this.$refs.filter.focus();
                this.scrollToActive();
            });
        },

        close(refocus = false) {
            this.open = false;

            if (refocus) {
                this.$refs.trigger.focus();
            }
        },

        move(step) {
            const count = this.matches().length;

            if (count > 0) {
                this.active = (this.active + step + count) % count;
                this.$nextTick(() => this.scrollToActive());
            }
        },

        scrollToActive() {
            this.$refs.list.children[this.active]?.scrollIntoView({ block: 'nearest' });
        },

        choose(database) {
            if (!database) {
                return;
            }

            this.close(true);

            if (database.name !== this.db) {
                this.db = database.name;
                this.selectDatabase();
            }
        },
    }));
});

<?php

declare(strict_types=1);

namespace SitesSaver;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- This class is the database backup and restore engine: it dumps, creates, renames and drops whole tables, so it must query $wpdb directly and uncached. Table names come from SHOW TABLES or the plugin's own staging prefix and are backtick-escaped; values go through $wpdb->prepare() or esc_sql().
// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives, SQL dumps and chunked uploads with byte offsets, file locks and atomic renames inside the plugin's own backup folder; WP_Filesystem has no streaming, seek or lock API and may need FTP credentials that a background worker cannot supply.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are never echoed raw; they are logged or returned through wp_send_json_* and escaped at render time in admin.js (escapeHtml).

/**
 * Database export & import using wpdb.
 */
final class Database {

    /**
     * Source/target table prefixes for the current import (empty = no rewrite).
     * Held statically so execute_statement() can see them without widening
     * its already long signature.
     */
    private static string $prefix_from = '';
    private static string $prefix_to   = '';


    /**
     * Optional liveness callback, called after every chunk of rows written.
     *
     * Signature: fn(string $table, int $rows_done_in_table): void
     *
     * The export step that dumps the database can run for many minutes on a
     * large site. Without a heartbeat from inside that loop, the export's
     * last_update stays frozen for the whole dump and the UI's stall detector
     * (Export::STALL_SECONDS) declares a perfectly healthy export dead.
     *
     * @var callable|null
     */
    private static $progress = null;

    public static function set_progress(?callable $cb): void {
        self::$progress = $cb;
    }

    /** Rows fetched per SELECT while dumping a table. */
    private const CHUNK_ROWS = 250;

    /**
     * Export all tables to a SQL file in one go.
     */
    public static function export(string $output_file): bool {
        $cursor = self::export_resumable($output_file, []);
        return !empty($cursor['done']);
    }

    /** Per-table facts looked up once per request (key column, filters). */
    private static array $table_meta = [];

    /**
     * Export all tables to a SQL file, in slices that survive the request
     * being cut short.
     *
     * Some shared hosts stop every PHP request after ~30 s no matter what the
     * plugin asks for. A dump that has to finish inside one request then dies
     * on the first large table, and a retry starts again from the top and
     * dies in the same place. Here the position (table, last key, bytes
     * written) is handed to $commit after every page; the next request passes
     * it back in and the file is cut back to the last committed size and
     * continued. Rows are never written twice and never skipped.
     *
     * @param array<string, mixed> $cursor     [] to start, or a cursor from $commit.
     * @param callable|null        $should_stop fn(): bool, checked after every page.
     * @param callable|null        $commit      fn(array $cursor, bool $force): void.
     * @return array<string, mixed> Cursor; `done` is true when the dump is complete,
     *                              `error` is set when the file could not be opened.
     */
    public static function export_resumable(string $output_file, array $cursor, ?callable $should_stop = null, ?callable $commit = null): array {
        global $wpdb;

        if (empty($cursor['tables'])) {
            $handle = @fopen($output_file, 'wb');
            if ($handle === false) {
                return ['error' => 'open'];
            }
            self::write_dump_header($wpdb, $handle);
            $cursor = [
                'tables'  => self::tables_for_current_site($wpdb),
                't'       => 0,
                'started' => false,
                'key'     => null,
                'offset'  => 0,
                'rows'    => 0,
                'bytes'   => 0,
            ];
        } else {
            $handle = @fopen($output_file, 'c+b');
            if ($handle === false) {
                return ['error' => 'open'];
            }
            // Drop anything written after the last commit: a request killed
            // mid-page leaves a partial page that the cursor does not cover.
            ftruncate($handle, (int) $cursor['bytes']);
            fseek($handle, 0, SEEK_END);
        }

        $save = static function (bool $force) use (&$cursor, $handle, $commit): void {
            fflush($handle);
            $cursor['bytes'] = (int) ftell($handle);
            if ($commit !== null) {
                $commit($cursor, $force);
            }
        };
        $save(true);

        while ($cursor['t'] < count($cursor['tables'])) {
            $table = (string) $cursor['tables'][$cursor['t']];

            if (empty($cursor['started'])) {
                self::export_table_head($wpdb, $handle, $table);
                $cursor['started'] = true;
                $cursor['key']     = null;
                $cursor['offset']  = 0;
                $cursor['rows']    = 0;
            }

            if (!self::export_table_page($wpdb, $handle, $table, $cursor)) {
                fwrite($handle, "\n");
                $cursor['t']++;
                $cursor['started'] = false;
            }

            $save(false);

            if ($should_stop !== null && $cursor['t'] < count($cursor['tables']) && $should_stop()) {
                $save(true);
                fclose($handle);
                return $cursor;
            }
        }

        fwrite($handle, "\nSET FOREIGN_KEY_CHECKS = 1;\n");
        fflush($handle);
        $cursor['bytes'] = (int) ftell($handle);
        fclose($handle);
        $cursor['done'] = true;

        return $cursor;
    }

    /**
     * @param resource $handle
     */
    private static function write_dump_header(\wpdb $wpdb, $handle): void {
        // Header.
        fwrite($handle, "-- SitesSaver Database Export\n");
        fwrite($handle, "-- Generated: " . gmdate('Y-m-d H:i:s') . " UTC\n");
        fwrite($handle, "-- WordPress: " . get_bloginfo('version') . "\n");
        fwrite($handle, "-- Site URL: " . home_url() . "\n\n");
        fwrite($handle, "SET NAMES utf8mb4;\n");
        fwrite($handle, "SET FOREIGN_KEY_CHECKS = 0;\n");
        fwrite($handle, "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

        // Get all tables with the WP prefix (escaped LIKE to avoid `_` wildcard
        // accidentally matching neighbouring-prefix tables).
        //
        // Multisite: a plain `LIKE {$wpdb->prefix}%` is only safe on a
        // single-site install. The network's main site (blog ID 1) uses the
        // bare base prefix (e.g. `wp_`) and every subsite's tables
        // (`wp_2_posts`, ...) start with that same string, so `wp_%` would
        // also take every other subsite's tables and the network tables
        // (wp_users, wp_blogs, wp_site, ...), and a restore would then drop
        // and reload them. tables_for_current_site() scopes this correctly
        // for both the main site and any subsite.
        // (Applied in export_resumable(), which builds the table list.)
    }

    /**
     * Resolve exactly the tables that belong to the CURRENT site, and no
     * others. Single-site installs get the pre-existing behaviour (every
     * table under $wpdb->prefix; there's nothing else in the DB to
     * confuse it with). Multisite requires real disambiguation; see the
     * warning in export() for why a bare LIKE match is unsafe there.
     *
     * @return list<string>
     */
    private static function tables_for_current_site(\wpdb $wpdb): array {
        if (!is_multisite()) {
            return $wpdb->get_col(
                $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%')
            );
        }

        // ms_global_tables PLUS global_tables (wp_users, wp_usermeta,
        // wp_blogs, wp_site, wp_sitemeta, wp_signups, wp_blogmeta,
        // wp_registration_log, ...) are network-wide and deliberately never
        // included in a per-site export/import. They aren't "this site's"
        // data, and DROP+reinsert on restore would clobber every other
        // site on the network.
        //
        // $wpdb->ms_global_tables alone is NOT enough. WP
        // core keeps `users`/`usermeta` in a SEPARATE `$wpdb->global_tables`
        // property (it exists on single-site too, just unused there), while
        // `ms_global_tables` only holds `blogs`/`blogmeta`/`site`/
        // `sitemeta`/`signups`/`registration_log`. Checking only
        // ms_global_tables misses users/usermeta entirely and lets a
        // "per-site" backup silently capture every account on the network.
        // wpdb::tables('global', false) returns the correct UNION of both,
        // unprefixed. That's what must be used here, not either property
        // read in isolation. A future network-scoped backup mode (out of
        // scope here) would need to opt into them explicitly instead of
        // inheriting this exclusion.
        $global_tables = array_map(
            static fn(string $t): string => $wpdb->base_prefix . $t,
            $wpdb->tables('global', false)
        );

        $blog_id = get_current_blog_id();

        if ($blog_id === 1) {
            // Main site: its own tables sit under the bare base prefix with
            // no numeric suffix. Every OTHER subsite's tables also start
            // with that literal string (`{base_prefix}{blog_id}_...`), so
            // they must be explicitly excluded by pattern, not just by a
            // LIKE match on the prefix.
            $all = $wpdb->get_col(
                $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->base_prefix) . '%')
            );

            $subsite_pattern = '/^' . preg_quote($wpdb->base_prefix, '/') . '\d+_/';

            return array_values(array_filter($all, static function (string $table) use ($global_tables, $subsite_pattern): bool {
                if (in_array($table, $global_tables, true)) {
                    return false;
                }
                return preg_match($subsite_pattern, $table) !== 1;
            }));
        }

        // Any other subsite: $wpdb->prefix is already blog-scoped
        // (`{base_prefix}{blog_id}_`), which cannot collide with the main
        // site's tables or another subsite's tables, and never matches the
        // (unsuffixed) global tables either.
        return $wpdb->get_col(
            $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->prefix) . '%')
        );
    }

    /**
     * Guard against restoring a dump onto multisite that carries tables
     * outside this site's own scope (another subsite's tables, or the
     * ms-global tables). Without this, a DROP TABLE IF EXISTS in the dump
     * silently destroys another site's data on the same network the moment
     * an admin imports what looks like an ordinary single-site backup,
     * e.g. a backup without table scoping, or one copied from a different
     * subsite's Backups list.
     *
     * Cheap line scan, not the full tokenizer: the dump format is generated
     * by export_table() above and always emits `-- Table: {name}` directly
     * before each table's statements, so a plain fgets() loop is enough to
     * build the table list without paying tokenizer cost on a multi-GB file.
     *
     * @throws \RuntimeException
     */
    private static function assert_import_scope_is_safe(string $sql_file, \wpdb $wpdb): void {
        $allowed = array_flip(self::tables_for_current_site($wpdb));

        $global_tables = array_flip(array_map(
            static fn(string $t): string => $wpdb->base_prefix . $t,
            $wpdb->tables('global', false)
        ));

        $handle = fopen($sql_file, 'rb');
        if ($handle === false) {
            // Can't scan it; import() will fail moments later on the same
            // fopen() anyway, so let that path report the real error.
            return;
        }

        $offending = [];

        while (($line = fgets($handle)) !== false) {
            if (!str_starts_with($line, '-- Table: ')) {
                continue;
            }

            $table = trim(substr($line, strlen('-- Table: ')));
            if ($table === '' || isset($allowed[$table])) {
                continue;
            }

            $offending[] = $table;

            // Cap how much we collect for the error message. The guard's
            // job is to refuse the import, not enumerate every table in a
            // rogue network-wide dump.
            if (count($offending) >= 10) {
                break;
            }
        }

        fclose($handle);

        if ($offending === []) {
            return;
        }

        $blog_id = get_current_blog_id();
        $kind    = array_intersect_key($global_tables, array_flip($offending)) !== []
            ? 'network-wide'
            : 'another site\'s';

        throw new \RuntimeException(sprintf(
            /* Not user-facing __() text. The restore job catches this
               and wraps it in a translated, non-technical message. Keeping
               table names here only for debug.log / support diagnosis. */
            'SitesSaver refused to import this backup into site #%d: it contains %s tables (%s). ' .
            'This usually means the backup predates per-site scoping, or was taken on a different ' .
            'subsite. Restoring it here would overwrite that other data. Re-export from the correct ' .
            'site and try again.',
            $blog_id,
            $kind,
            implode(', ', $offending)
        ));
    }

    /**
     * Start a table in the dump: DROP + CREATE.
     *
     * @param resource $handle
     */
    private static function export_table_head(\wpdb $wpdb, $handle, string $table): void {
        $escaped_table = esc_sql($table);

        fwrite($handle, "-- Table: {$table}\n");
        fwrite($handle, "DROP TABLE IF EXISTS `{$escaped_table}`;\n");

        $create = $wpdb->get_row("SHOW CREATE TABLE `{$escaped_table}`", ARRAY_N);
        if ($create && isset($create[1])) {
            fwrite($handle, $create[1] . ";\n\n");
        }
    }

    /**
     * Dump ONE page of a table's rows, continuing from $cursor.
     *
     * @param resource             $handle
     * @param array<string, mixed> $cursor key/offset/rows are advanced in place.
     * @return bool True if the table may have more rows.
     */
    private static function export_table_page(\wpdb $wpdb, $handle, string $table, array &$cursor): bool {
        $escaped_table = esc_sql($table);

        if (!isset(self::$table_meta[$table])) {
            self::$table_meta[$table] = [
                'generated' => self::generated_columns($wpdb, $table),
                'filter'    => self::row_filter_for($wpdb, $table),
                'order'     => self::pagination_key($wpdb, $table),
            ];
        }

        // Generated (STORED/VIRTUAL) columns must be omitted from the column
        // list: MySQL rejects any INSERT that supplies a value for them with
        // "The value specified for generated column ... is not allowed", and
        // the whole row is then lost on restore. WooCommerce lookup tables and
        // several analytics plugins use generated columns, so this silently
        // dropped real customer data.
        $generated = self::$table_meta[$table]['generated'];

        // Data, chunked to keep memory use flat.
        $chunk_size = self::CHUNK_ROWS;

        // The options table gets a WHERE clause that drops this plugin's own
        // in-flight export state. Without it, the transients describing the
        // export that is CREATING this backup are captured inside it, and a
        // restore then resurrects a phantom "export in progress" on the target
        // site (progress modal reappears, cancel button does nothing).
        $filter = self::$table_meta[$table]['filter'];

        // Pagination MUST be ordered. `LIMIT/OFFSET` without `ORDER BY` gives
        // MySQL licence to return rows in any order, and OFFSET counts
        // positions in *that* unspecified order. WordPress writes to
        // wp_options constantly (including this plugin's own progress
        // transient after every export step, plus WP expiring other
        // transients on read), so rows shift between pages mid-dump. A row
        // that moves across a page boundary is emitted twice, and the restore
        // then fails with "Duplicate entry for key PRIMARY" and silently
        // drops whatever row took its place.
        //
        // Observed on a stock WP 7.1 install: 142 INSERTs for 120 distinct
        // option_ids, i.e. 22 duplicated rows and 22 rows lost.
        //
        // Ordering by the primary key makes the sequence total and stable.
        $order_col = self::$table_meta[$table]['order'];

        // KEYSET pagination whenever there is a usable key: continue from the
        // last key seen (`WHERE key > last ORDER BY key LIMIT n`) instead of
        // `LIMIT n OFFSET m`. OFFSET makes MySQL walk and discard m rows on
        // every page, so a table's dump costs O(rows^2): on a 427k-row log
        // table the late pages took seconds each and the whole database step
        // ran for tens of minutes, visibly slowing down as it went. A keyset
        // read is an index range scan: every page costs the same, however
        // deep into the table it is. It is also immune to rows being inserted
        // or deleted mid-dump, which OFFSET is not even when ordered.
        //
        // Tables without a usable single-column key fall back to OFFSET
        // (unordered).
        $rows_done = (int) ($cursor['rows'] ?? 0);
        $last_key  = isset($cursor['key']) ? (string) $cursor['key'] : null;
        $offset    = (int) ($cursor['offset'] ?? 0);

        {
            if ($order_col !== null) {
                $col   = '`' . esc_sql($order_col) . '`';
                $conds = [];
                if ($filter !== '') {
                    $conds[] = '(' . $filter . ')';
                }
                if ($last_key !== null) {
                    $conds[] = $wpdb->prepare("{$col} > %s", $last_key);
                }
                $where = $conds !== [] ? 'WHERE ' . implode(' AND ', $conds) : '';
                $rows  = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT * FROM `{$escaped_table}` {$where} ORDER BY {$col} LIMIT %d",
                        $chunk_size
                    ),
                    ARRAY_A
                );
            } else {
                $where = $filter !== '' ? 'WHERE ' . $filter : '';
                $rows  = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT * FROM `{$escaped_table}` {$where} LIMIT %d OFFSET %d",
                        $chunk_size,
                        $offset
                    ),
                    ARRAY_A
                );
            }

            if (empty($rows)) {
                return false;
            }

            foreach ($rows as $row) {
                if ($order_col !== null && array_key_exists($order_col, $row)) {
                    // Read BEFORE generated columns are stripped. The key is
                    // never generated, but keep the invariant obvious.
                    $last_key = (string) $row[$order_col];
                }
                if ($generated !== []) {
                    $row = array_diff_key($row, array_flip($generated));
                }
                if ($row === []) {
                    continue;
                }

                $values = array_map(static function ($val): string {
                    if ($val === null) {
                        return 'NULL';
                    }
                    return "'" . self::escape_sql_value((string) $val) . "'";
                }, $row);

                $columns = implode('`, `', array_keys($row));
                $vals    = implode(', ', $values);

                fwrite($handle, "INSERT INTO `{$escaped_table}` (`{$columns}`) VALUES ({$vals});\n");
            }

            $rows_done += count($rows);
            $offset    += $chunk_size;

            $cursor['rows']   = $rows_done;
            $cursor['key']    = $last_key;
            $cursor['offset'] = $offset;

            if (self::$progress !== null) {
                (self::$progress)($table, $rows_done);
            }

            // A short page means the table is exhausted; skip the extra
            // empty round trip.
            return count($rows) >= $chunk_size;
        }
    }

    /**
     * Per-table row filter applied during export.
     *
     * Only the options table is filtered, and only to exclude SitesSaver's own
     * transient export/import state. Everything else is dumped verbatim.
     *
     * Returns a bare boolean condition, no `WHERE` (or an empty string). The
     * fragment contains no user input (the LIKE patterns are literals), so it
     * is safe to interpolate.
     */
    private static function row_filter_for(\wpdb $wpdb, string $table): string {
        if ($table !== $wpdb->options) {
            return '';
        }

        return "option_name NOT LIKE '\\_transient\\_sitessaver\\_%'"
             . " AND option_name NOT LIKE '\\_transient\\_timeout\\_sitessaver\\_%'"
             . " AND option_name NOT LIKE '\\_site\\_transient\\_sitessaver\\_%'"
             . " AND option_name NOT LIKE '\\_site\\_transient\\_timeout\\_sitessaver\\_%'"
             . " AND option_name <> 'sitessaver_pending_finalize'";
    }

    /**
     * Column to order pagination by: the single-column PRIMARY KEY when there
     * is one, otherwise the first UNIQUE NOT NULL column, otherwise null.
     *
     * Only a deterministic total order makes OFFSET pagination safe on a table
     * that is being written to concurrently. Returning null degrades to the
     * previous (unordered) behaviour rather than failing the export.
     */
    private static function pagination_key(\wpdb $wpdb, string $table): ?string {
        $indexes = $wpdb->get_results("SHOW INDEX FROM `" . esc_sql($table) . "`", ARRAY_A);
        if (!is_array($indexes) || $indexes === []) {
            return null;
        }

        // Group by index name so we can reject composite keys, whose first
        // column alone is not a total order.
        $by_index = [];
        foreach ($indexes as $row) {
            $name = (string) ($row['Key_name'] ?? '');
            if ($name === '') {
                continue;
            }
            $by_index[$name][] = $row;
        }

        if (isset($by_index['PRIMARY']) && count($by_index['PRIMARY']) === 1) {
            return (string) $by_index['PRIMARY'][0]['Column_name'];
        }

        foreach ($by_index as $name => $cols) {
            if ($name === 'PRIMARY' || count($cols) !== 1) {
                continue;
            }
            // Non_unique === '0' means UNIQUE; Null === '' means NOT NULL.
            if ((string) ($cols[0]['Non_unique'] ?? '1') === '0'
                && (string) ($cols[0]['Null'] ?? 'YES') === ''
            ) {
                return (string) $cols[0]['Column_name'];
            }
        }

        return null;
    }

    /**
     * Names of generated (STORED or VIRTUAL) columns for a table.
     *
     * Returns an empty array when information_schema is unavailable, which
     * degrades to the previous behaviour rather than aborting the export.
     *
     * @return string[]
     */
    private static function generated_columns(\wpdb $wpdb, string $table): array {
        $cols = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                  WHERE TABLE_SCHEMA = %s
                    AND TABLE_NAME = %s
                    AND GENERATION_EXPRESSION IS NOT NULL
                    AND GENERATION_EXPRESSION <> ''",
                DB_NAME,
                $table
            )
        );

        return is_array($cols) ? array_map('strval', $cols) : [];
    }

    /**
     * Escape a value for a single-quoted SQL string literal.
     *
     * Mirrors mysqli_real_escape_string EXCEPT it does NOT escape `"`.
     * Leaving `"` unescaped preserves `s:N:"..."` serialized-string markers
     * in the dump so the import-time walker can recompute byte-lengths after
     * URL replacement. Since values are wrapped in single quotes, `"` does
     * not need escaping for SQL validity.
     */
    private static function escape_sql_value(string $val): string {
        return strtr($val, [
            '\\'   => '\\\\',
            "\0"   => '\\0',
            "\n"   => '\\n',
            "\r"   => '\\r',
            "\x1a" => '\\Z',
            "'"    => "\\'",
        ]);
    }

    /**
     * Read buffer size for streaming SQL import (bytes).
     * Small enough to stay within memory; large enough for throughput.
     */
    private const IMPORT_READ_CHUNK = 65536;

    /**
     * Import a SQL file into the database using a streaming tokenizer.
     *
     * Memory is O(largest single statement), not O(file size), so multi-GB
     * dumps import without OOM. URL replacement is applied per-statement.
     *
     * @throws \RuntimeException If the dump contains serialized PHP objects
     *                           (security guardrail against object injection).
     * @throws \RuntimeException If, on multisite, the dump's tables reach
     *                           outside this site's own scope. See
     *                           assert_import_scope_is_safe().
     */
    public static function import(string $sql_file, string $old_url = '', string $new_url = '', string $old_prefix = '', bool $stage = false): bool {
        $opt = ['old_url' => $old_url, 'new_url' => $new_url, 'old_prefix' => $old_prefix, 'stage' => $stage];
        self::$last_import = [];

        try {
            $state = self::import_resumable($sql_file, [], $opt);
        } catch (\RuntimeException $e) {
            if ($e->getCode() !== self::STAGING_UNSUPPORTED) {
                throw $e;
            }
            // This dump cannot be staged (a table outside the site's prefix,
            // or a name too long once staged). Import it directly into the
            // live tables.
            self::discard_staging(self::$failed_state);
            Log::warning('restore_staging_skipped', $e->getMessage() . ' Restoring directly into the live tables instead.');
            $opt['stage'] = false;
            $state = self::import_resumable($sql_file, [], $opt);
        }

        self::$last_import = $state;
        return !empty($state['done']);
    }

    /** State of the last finished import(), so the caller can keep or undo it. */
    public static array $last_import = [];

    /** State of an import that threw, for cleanup. */
    private static array $failed_state = [];

    /** @return array<string, mixed> */
    public static function failed_state(): array {
        return self::$failed_state;
    }

    /** Exception code: the dump cannot be imported into staging tables. */
    public const STAGING_UNSUPPORTED = 7401;

    /** Exception code: the dump has a statement a restore never runs. */
    public const STATEMENT_REFUSED = 7402;

    /** A table name, backtick-quoted or bare. */
    private const IDENT = '(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))';

    /**
     * Check one statement of a backup's database file before it runs.
     *
     * Only what a database dump needs is allowed: session SET, LOCK and
     * UNLOCK TABLES, transactions, and CREATE, DROP, ALTER, INSERT,
     * REPLACE, UPDATE, DELETE or TRUNCATE on tables that start with
     * $prefix (the staging prefix, or the site's prefix for a direct
     * import). Everything else (users, grants, files, other databases,
     * routines, triggers, events) is refused.
     *
     * Besides the table at the head, the whole statement is checked with
     * quoted values and comments taken out: no SELECT, no file output, no
     * table name outside the restore and no name with a database in front.
     *
     * @return string|null The table the statement creates, or null.
     * @throws \RuntimeException STATEMENT_REFUSED when the statement is not allowed.
     */
    public static function check_statement(string $sql, string $prefix): ?string {
        $s = trim($sql);
        // `/*!40101 SET ... */`: check what is inside the version comment.
        if (preg_match('#^/\*!\d{0,6}\s*(.*?)\s*\*/\s*$#s', $s, $m)) {
            return $m[1] === '' ? null : self::check_statement($m[1], $prefix);
        }
        $id   = self::IDENT;
        $deny = static function (string $why) use ($s): void {
            throw new \RuntimeException(
                sprintf('The backup\'s database file has a statement SitesSaver does not run during a restore (%s): %s', $why, substr((string) preg_replace('/\s+/', ' ', $s), 0, 120)),
                self::STATEMENT_REFUSED
            );
        };
        $table = static function (array $m) use ($prefix, $deny): string {
            $name = ($m[1] ?? '') !== '' ? str_replace('``', '`', $m[1]) : (string) ($m[2] ?? '');
            if ($prefix === '' || !str_starts_with($name, $prefix)) {
                $deny('table ' . $name . ' is outside the restore');
            }
            return $name;
        };

        $code = self::sql_code($s);
        if ($code === null) {
            $deny('unfinished quote or comment');
        }
        self::check_code((string) $code, $prefix, $deny);

        if (preg_match('/^SET\s+(.*)$/is', $s, $m)) {
            if (preg_match('/^(?:GLOBAL|PERSIST|PERSIST_ONLY|PASSWORD|ROLE|DEFAULT\s+ROLE|RESOURCE\s+GROUP)\b|@@(?:GLOBAL|PERSIST)/i', $m[1]) || preg_match('/,\s*(?:GLOBAL|PERSIST)\b/i', $m[1])) {
                $deny('server setting');
            }
            return null;
        }
        if (preg_match('/^(?:UNLOCK\s+TABLES|START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK)\s*$/i', $s)) {
            return null;
        }
        if (preg_match('/^LOCK\s+TABLES?\s+(.+)$/is', $s, $m)) {
            foreach (explode(',', $m[1]) as $part) {
                if (!preg_match('/^\s*' . $id . '(?!\s*\.)(?:\s+(?:AS\s+)?\w+)?\s+(?:READ(?:\s+LOCAL)?|(?:LOW_PRIORITY\s+)?WRITE)\s*$/i', $part, $t)) {
                    $deny('LOCK TABLES');
                }
                $table($t);
            }
            return null;
        }
        if (preg_match('/^DROP\s+(?:TEMPORARY\s+)?TABLES?\s+(?:IF\s+EXISTS\s+)?(.+?)\s*(?:RESTRICT|CASCADE)?\s*$/is', $s, $m)) {
            foreach (explode(',', $m[1]) as $part) {
                if (!preg_match('/^\s*' . $id . '\s*$/', $part, $t)) {
                    $deny('DROP TABLE');
                }
                $table($t);
            }
            return null;
        }
        if (preg_match('/^CREATE\s+(?:TEMPORARY\s+)?TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $id . '(?!\s*\.)/i', $s, $m)) {
            return $table($m);
        }
        if (preg_match('/^ALTER\s+(?:ONLINE\s+|IGNORE\s+)*TABLE\s+' . $id . '(?!\s*\.)/i', $s, $m)) {
            $table($m);
            self::check_alter_specs((string) $code, $deny);
            return null;
        }
        if (preg_match('/^(?:INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?' . $id . '(?!\s*\.)/i', $s, $m)) {
            $table($m);
            return null;
        }
        if (preg_match('/^UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*' . $id . '\s+SET\b/i', $s, $m)) {
            $table($m);
            return null;
        }
        if (preg_match('/^DELETE\s+(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s+)*FROM\s+' . $id . '(?:\s+(?:WHERE|ORDER|LIMIT)\b|\s*$)/i', $s, $m)) {
            $table($m);
            return null;
        }
        if (preg_match('/^TRUNCATE\s+(?:TABLE\s+)?' . $id . '\s*$/i', $s, $m)) {
            $table($m);
            return null;
        }
        $deny(strtoupper((string) strtok($s, " \t\r\n(")));
        return null;
    }

    /**
     * The statement without quoted values and comments.
     *
     * Each 'value' or "value" becomes '' and each `name` becomes `q<hex>`,
     * so no keyword can hide inside them. The body of a /*!NNNNN ... *\/
     * version comment is kept, because MySQL runs it.
     *
     * @return string|null Null when a quote or comment is not closed.
     */
    public static function sql_code(string $s): ?string {
        $out = '';
        $n   = strlen($s);
        $i   = 0;
        $ver = false;
        while ($i < $n) {
            $j    = $i + strcspn($s, "'\"`/-#*", $i);
            $out .= substr($s, $i, $j - $i);
            if ($j >= $n) {
                break;
            }
            $c    = $s[$j];
            $next = $j + 1 < $n ? $s[$j + 1] : '';
            if ($c === "'" || $c === '"') {
                $k = $j + 1;
                while (true) {
                    $k += strcspn($s, $c . '\\', $k);
                    if ($k >= $n) {
                        return null;
                    }
                    if ($s[$k] === '\\') {
                        $k += 2;
                        continue;
                    }
                    if ($k + 1 < $n && $s[$k + 1] === $c) {
                        $k += 2;
                        continue;
                    }
                    break;
                }
                $out .= $c . $c;
                $i    = $k + 1;
            } elseif ($c === '`') {
                $k    = $j + 1;
                $name = '';
                while (true) {
                    $e = strpos($s, '`', $k);
                    if ($e === false) {
                        return null;
                    }
                    $name .= substr($s, $k, $e - $k);
                    if ($e + 1 < $n && $s[$e + 1] === '`') {
                        $name .= '`';
                        $k     = $e + 2;
                        continue;
                    }
                    break;
                }
                $out .= '`q' . bin2hex($name) . '`';
                $i    = $e + 1;
            } elseif ($c === '/' && $next === '*') {
                if (preg_match('/\G\/\*M?!\d*/', $s, $m, 0, $j)) {
                    if ($ver) {
                        return null;
                    }
                    $ver  = true;
                    $out .= ' ';
                    $i    = $j + strlen($m[0]);
                } else {
                    $e = strpos($s, '*/', $j + 2);
                    if ($e === false) {
                        return null;
                    }
                    $out .= ' ';
                    $i    = $e + 2;
                }
            } elseif ($c === '*' && $next === '/' && $ver) {
                $ver  = false;
                $out .= ' ';
                $i    = $j + 2;
            } elseif ($c === '#' || ($c === '-' && $next === '-' && ($j + 2 >= $n || ctype_space($s[$j + 2]) || ord($s[$j + 2]) < 32))) {
                $e    = strpos($s, "\n", $j);
                $out .= ' ';
                $i    = $e === false ? $n : $e + 1;
            } else {
                $out .= $c;
                $i    = $j + 1;
            }
        }
        return $ver ? null : $out;
    }

    /** Words a dump never has outside quoted values. */
    private const REFUSED_WORDS = 'SELECT|UNION|OUTFILE|DUMPFILE|INFILE|EXCHANGE|RENAME|TABLESPACE|DISCARD|IMPORT|DIRECTORY|CONNECTION|LOAD_FILE|SLEEP|BENCHMARK|SYS_EXEC|SYS_EVAL|HANDLER|PREPARE|EXECUTE';

    /** Storage engines that read other tables, files or servers. */
    private const REFUSED_ENGINES = 'FEDERATED|FEDERATEDX|CONNECT|SPIDER|MERGE|MRG_MYISAM|OQGRAPH|SEQUENCE|S3|BLACKHOLE';

    /**
     * Rules for the whole statement (see sql_code()): refused words and
     * engines, names with a database in front, and every name used as a
     * table (after INTO, TABLE, REFERENCES, JOIN, UPDATE, LIKE) must
     * start with $prefix.
     */
    private static function check_code(string $code, string $prefix, callable $deny): void {
        if (preg_match('/(?<![\w$])(' . self::REFUSED_WORDS . ')(?![\w$])/i', $code, $m)) {
            $deny(strtoupper($m[1]));
        }
        if (preg_match('/(?<![\w$])ENGINE\s*=?\s*(' . self::REFUSED_ENGINES . ')(?![\w$])/i', $code, $m)) {
            $deny('ENGINE ' . strtoupper($m[1]));
        }
        if (preg_match('/(?<![\w$@.])(?:`q[0-9a-f]*`|[A-Za-z_$][\w$]*)\s*\.\s*(?:`|[A-Za-z_$])/', $code)) {
            $deny('name with a database in front');
        }
        if (!preg_match_all('/(?<![\w$`])(INTO|TABLES?|REFERENCES|JOIN|STRAIGHT_JOIN|UPDATE|LIKE)(?![\w$])((?:\s+(?:LOW_PRIORITY|HIGH_PRIORITY|DELAYED|IGNORE|QUICK|IF|NOT|EXISTS)(?![\w$]))*)\s*(?:`q([0-9a-f]*)`|([A-Za-z_$][\w$]*)|(.?))/is', $code, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return;
        }
        foreach ($all as $m) {
            $word = strtoupper($m[1][0]);
            if ($word === 'UPDATE' && preg_match('/(?<![\w$])(?:ON|KEY|FOR)\s*$/i', substr($code, 0, (int) $m[1][1]))) {
                continue;
            }
            $quoted = isset($m[3]) && $m[3][1] >= 0;
            $bare   = isset($m[4]) && $m[4][1] >= 0 && $m[4][0] !== '';
            if (!$quoted && !$bare) {
                if ($word === 'LIKE' || (isset($m[5]) && $m[5][0] === '')) {
                    continue;
                }
                $deny($word . ' without a table name');
            }
            $name = $quoted ? (string) hex2bin($m[3][0]) : $m[4][0];
            if ($prefix === '' || !str_starts_with($name, $prefix)) {
                $deny('table ' . $name . ' is outside the restore');
            }
        }
    }

    /**
     * ALTER TABLE may only change columns, keys, the engine, the
     * character set or AUTO_INCREMENT, or turn keys off and on.
     */
    private static function check_alter_specs(string $code, callable $deny): void {
        if (preg_match('/(?<![\w$])(PARTITION|PARTITIONS|WITH|REMOVE|COALESCE|REORGANIZE|TRUNCATE|ANALYZE|OPTIMIZE|REBUILD|REPAIR|CHECK)(?![\w$])/i', $code, $m)) {
            $deny('ALTER TABLE ' . strtoupper($m[1]));
        }
        $rest = (string) preg_replace('/^\s*ALTER\s+(?:(?:ONLINE|IGNORE)\s+)*TABLE\s+(?:`q[0-9a-f]*`|[\w$]+)/i', '', $code, 1);
        $rest = trim($rest);
        if ($rest === '') {
            return;
        }
        $specs = [];
        $depth = 0;
        $cur   = '';
        $len   = strlen($rest);
        for ($i = 0; $i < $len; $i++) {
            $c = $rest[$i];
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $specs[] = trim($cur);
                $cur     = '';
                continue;
            }
            $cur .= $c;
        }
        $specs[] = trim($cur);
        $allowed = '/^(?:(?:ADD|MODIFY|CHANGE|DROP)(?![\w$])|ENGINE(?![\w$])|AUTO_INCREMENT(?![\w$])|COLLATE(?![\w$])|CHARSET(?![\w$])|CHARACTER\s+SET(?![\w$])|DEFAULT\s+(?:CHARSET|CHARACTER\s+SET|COLLATE)(?![\w$])|CONVERT\s+TO\s+CHARACTER\s+SET(?![\w$])|(?:DISABLE|ENABLE)\s+KEYS\s*$|ROW_FORMAT(?![\w$])|COMMENT(?![\w$]))/i';
        foreach ($specs as $spec) {
            if (!preg_match($allowed, $spec)) {
                $deny('ALTER TABLE ' . strtoupper((string) strtok($spec, " \t\r\n(=")));
            }
        }
    }

    /**
     * A dump's SET may not switch the session to a mode or character set
     * in which MySQL would read quotes differently from sql_code().
     *
     * @throws \RuntimeException STATEMENT_REFUSED
     */
    private static function assert_session_safe(\wpdb $wpdb): void {
        $mode = strtoupper((string) $wpdb->get_var('SELECT @@SESSION.sql_mode'));
        $cs   = strtolower((string) $wpdb->get_var('SELECT @@SESSION.character_set_client'));
        if (preg_match('/NO_BACKSLASH_ESCAPES|ANSI_QUOTES/', $mode) || ($cs !== '' && !in_array($cs, ['utf8', 'utf8mb3', 'utf8mb4', 'latin1', 'ascii', 'binary'], true))) {
            // Put the session back so the clean-up after this error runs safely.
            $wpdb->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
            $wpdb->set_charset($wpdb->dbh, $wpdb->charset, $wpdb->collate);
            throw new \RuntimeException('The backup\'s database file has a statement SitesSaver does not run during a restore (it changes how quoted values are read: SQL mode or character set).', self::STATEMENT_REFUSED);
        }
    }

    /** Seconds between persisted import cursors inside a slice. */
    private const IMPORT_COMMIT_INTERVAL = 2.0;

    /**
     * Import a SQL dump, optionally in slices and optionally into staging
     * tables first.
     *
     * Staging (`stage` => true) is the safety net of a restore. Every table
     * in the dump is created under a fresh, unused prefix (`srXX_posts`)
     * while the live site keeps running on its own tables. Only when the
     * whole dump has gone in are the tables switched over with ONE atomic
     * `RENAME TABLE`, and the old tables are kept under another fresh prefix
     * (`sbXX_posts`) until the restore has finished. A restore that stops
     * before the switch has not changed the site at all; one that fails
     * after it can switch back (rollback_swap()).
     *
     * Slicing: the position (byte offset at a statement boundary, current
     * DELIMITER, session SETs) is handed to $commit; passing the state back
     * continues from there. Statements that may have run already before a
     * request was killed are replayed as INSERT IGNORE, so a resumed import
     * never duplicates or drops rows.
     *
     * @param array<string, mixed> $state [] to start, or a committed state.
     * @param array<string, mixed> $opt   old_url, new_url, old_prefix, stage.
     * @return array<string, mixed> State; `done` when imported (and switched in, when staged).
     * @throws \RuntimeException On a failure that must stop the restore.
     */
    public static function import_resumable(string $sql_file, array $state, array $opt, ?callable $should_stop = null, ?callable $commit = null): array {
        global $wpdb;

        if (!file_exists($sql_file)) {
            return ['error' => 'missing'];
        }

        if (empty($state['init'])) {
            $state = self::init_import_state($sql_file, $opt);
        }
        self::$failed_state = $state;

        // Table-prefix migration. The dump carries the SOURCE site's table
        // names (`bzm_posts`), but this site's wp-config.php is not restored,
        // so WordPress keeps reading `$wpdb->prefix` (`wp_posts`). Without a
        // rewrite the restore lands in a parallel set of tables nobody reads.
        // When staging, every table goes to the staging prefix instead and
        // gets its final name in the switch.
        if (!empty($state['stage'])) {
            self::$prefix_from = (string) $state['src'];
            self::$prefix_to   = (string) $state['S'];
        } elseif ($state['src'] !== '' && $state['src'] !== $state['final']) {
            self::$prefix_from = (string) $state['src'];
            self::$prefix_to   = (string) $state['final'];
        } else {
            self::$prefix_from = '';
            self::$prefix_to   = '';
        }

        // import_statements() works on its own copy of the state and hands
        // it in, so what is committed is always the position just reached.
        $save = static function (bool $force, ?array $current = null) use (&$state, $commit): void {
            if ($current !== null) {
                $state = $current;
            }
            self::$failed_state = $state;
            if ($commit !== null) {
                $commit($state, $force);
            }
        };

        // Record the staging prefix before any table is created under it, so
        // a request killed straight away still leaves a way to clean up.
        if ((int) $state['offset'] === 0 && empty($state['imported'])) {
            $save(true);
        }

        try {
            if (empty($state['imported'])) {
                $state = self::import_statements($sql_file, $state, $opt, $should_stop, $save);
                if (empty($state['imported'])) {
                    return $state; // slice over; already committed
                }
            }

            // Keys WordPress builds from the prefix (`wp_user_roles`, ...).
            if ($state['src'] !== '' && $state['src'] !== $state['final'] && empty($state['keys'])) {
                self::rename_prefixed_keys($wpdb, (string) $state['src'], (string) $state['final'], !empty($state['stage']) ? (string) $state['S'] : (string) $state['final']);
                $state['keys'] = true;
                $save(true);
            }

            if (!empty($state['stage']) && empty($state['swapped'])) {
                self::swap_staged($state, $save);
            }
        } finally {
            self::$prefix_from = '';
            self::$prefix_to   = '';
        }

        $hw = $sql_file . '.hw';
        if (is_file($hw)) {
            unlink($hw);
        }

        $state['done'] = true;
        self::$failed_state = $state;
        return $state;
    }

    /**
     * @param array<string, mixed> $opt
     * @return array<string, mixed>
     */
    private static function init_import_state(string $sql_file, array $opt): array {
        global $wpdb;

        if (is_multisite()) {
            self::assert_import_scope_is_safe($sql_file, $wpdb);
        }

        // A high-water mark left by an earlier, abandoned import of the same
        // file would make this fresh one treat its first statements as replays.
        if (is_file($sql_file . '.hw')) {
            unlink($sql_file . '.hw');
        }

        $src   = (string) ($opt['old_prefix'] ?? '');
        $valid = $src !== '' && preg_match('/^[A-Za-z0-9_]+$/', $src) && preg_match('/^[A-Za-z0-9_]+$/', (string) $wpdb->prefix);
        if (!$valid) {
            $src = '';
        }

        // Single site: the dump's tables become this site's prefix. On
        // multisite the names are kept (assert_import_scope_is_safe() has
        // already proved they belong to this site).
        $final = ($src !== '' && !is_multisite()) ? (string) $wpdb->prefix : $src;
        $stage = !empty($opt['stage']) && $src !== '';

        $old_url = (string) ($opt['old_url'] ?? '');
        $new_url = (string) ($opt['new_url'] ?? '');

        return [
            'init'      => true,
            'offset'    => 0,
            'delimiter' => ';',
            'session'   => [],
            'stage'     => $stage,
            'S'         => $stage ? self::unused_prefix('sr') : '',
            'src'       => $src,
            'final'     => $final,
            'tables'    => [],
            'errors'    => 0,
            'replayed'  => 0,
            'old_url'   => $old_url,
            'new_url'   => $new_url,
        ];
    }

    /**
     * The tokenizer loop. Memory is O(largest statement), not O(file).
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $opt
     * @return array<string, mixed>
     */
    private static function import_statements(string $sql_file, array $state, array $opt, ?callable $should_stop, callable $save): array {
        global $wpdb;

        $handle = fopen($sql_file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Could not open the database file of the backup.');
        }

        $old_url       = (string) $state['old_url'];
        $new_url       = (string) $state['new_url'];
        $do_replace    = ($old_url !== '' && $new_url !== '' && $old_url !== $new_url);
        $old_no_scheme = $do_replace ? (string) preg_replace('#^https?://#', '', $old_url) : '';
        $new_no_scheme = $do_replace ? (string) preg_replace('#^https?://#', '', $new_url) : '';

        // High-water mark: the end offset of the last statement STARTED,
        // written before each statement runs. A request killed after
        // running statements but before committing its cursor leaves this
        // ahead of the cursor; everything up to it is replayed with IGNORE.
        $hw_path = $sql_file . '.hw';
        $hw_prev = is_file($hw_path) ? (int) trim((string) file_get_contents($hw_path)) : 0;
        $hwh     = @fopen($hw_path, 'c');

        // Pin the session's SQL mode before anything runs. The dump sets it
        // too, but a host default such as NO_BACKSLASH_ESCAPES changes how
        // every quoted value is read: backslash escapes would be stored
        // literally (corrupt data) instead of being refused.
        $wpdb->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
        self::max_packet($wpdb); // read now, not between a failure and its error message

        // A new request is a new MySQL session: re-apply the dump's SETs
        // (FOREIGN_KEY_CHECKS = 0 above all, or child rows fail).
        if ((int) $state['offset'] > 0) {
            foreach ((array) $state['session'] as $set) {
                $wpdb->query((string) $set); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SET statements re-applied from the backup dump being restored by an administrator; whole statements, nothing to bind.
            }
            self::assert_session_safe($wpdb);
            fseek($handle, (int) $state['offset']);
        }

        // Tokenizer state. All of it must persist across fread() boundaries:
        // a 64 KB chunk can end anywhere, including halfway through a quoted
        // string, a comment, or a multi-character delimiter. Between
        // statements it is always empty, which is what makes the byte
        // offset of a statement boundary a complete resume point.
        $current   = '';
        $in_string = false;   // inside a quoted literal / identifier
        $quote     = '';      // which quote char opened it: ' " or `
        $escape    = false;   // previous byte was a backslash inside a literal
        $in_line_c = false;   // inside a `--` or `#` comment (ends at newline)
        $in_blk_c  = false;   // inside a /* ... */ comment
        $blk_star  = false;   // previous byte inside the block comment was `*`
        $delimiter = (string) ($state['delimiter'] ?? ';');
        $last_save = microtime(true);

        $run = static function (string $statement, int $end) use (&$state, $wpdb, $do_replace, $old_url, $new_url, $old_no_scheme, $new_no_scheme, $hwh, $hw_prev): void {
            if ($hwh) {
                ftruncate($hwh, 0);
                fseek($hwh, 0);
                fwrite($hwh, (string) $end);
                fflush($hwh);
            }
            self::execute_statement($wpdb, $statement, $do_replace, $old_url, $new_url, $old_no_scheme, $new_no_scheme, $state, $end <= $hw_prev);
        };

        try {
            while (!feof($handle)) {
                $base   = (int) ftell($handle);
                $buffer = fread($handle, self::IMPORT_READ_CHUNK);
                if ($buffer === false || $buffer === '') {
                    break;
                }

                // Liveness for a background restore: a multi-GB dump can run
                // for many minutes, and the job watcher must not mistake that
                // for a dead worker. Throttled by the listener.
                do_action('sitessaver_heartbeat');

                $buf_len = strlen($buffer);
                for ($i = 0; $i < $buf_len; $i++) {
                    $char = $buffer[$i];

                    // --- inside a line comment: swallow until newline --------
                    if ($in_line_c) {
                        if ($char === "\n") {
                            $in_line_c = false;
                            $current  .= $char;
                        }
                        continue;
                    }

                    // --- inside a block comment: discard until `*/` ----------
                    // The comment body is dropped, not appended: keeping it in
                    // $current both bloats the statement and (because the body
                    // can contain `*/`-like bytes) confused the terminator scan.
                    // MySQL conditional-execution comments (`/*!40101 ... */`)
                    // never enter this state. They are executable SQL and are
                    // handled as ordinary statement text below.
                    if ($in_blk_c) {
                        if ($blk_star && $char === '/') {
                            $in_blk_c = false;
                            $blk_star = false;
                        } else {
                            $blk_star = ($char === '*');
                        }
                        continue;
                    }

                    // --- inside a quoted string / identifier -----------------
                    if ($in_string) {
                        $current .= $char;

                        if ($escape) {
                            $escape = false;
                            continue;
                        }
                        // Backslash escaping applies to ' and " but NOT to
                        // backtick identifiers, where MySQL has no backslash
                        // escape at all (`` is the only escape).
                        if ($char === '\\' && $quote !== '`') {
                            $escape = true;
                            continue;
                        }
                        if ($char === $quote) {
                            // A doubled quote ('' or "" or ``) is an escaped
                            // quote, not a terminator. We can't see the next
                            // byte if the chunk ends here, so we close the
                            // string and let the re-open on the next byte
                            // restore the state, which yields the identical
                            // result for the purposes of delimiter detection.
                            $in_string = false;
                            $quote     = '';
                        }
                        continue;
                    }

                    // --- outside any string/comment --------------------------

                    // Comment openers. `--` requires a following whitespace or
                    // end-of-line per MySQL, so `SELECT 5--3` is arithmetic.
                    if ($char === '-' && $current !== '' && substr($current, -1) === '-') {
                        $next = self::peek_byte($buffer, $i + 1, $handle);
                        if ($next === '' || $next === ' ' || $next === "\t" || $next === "\n" || $next === "\r") {
                            $in_line_c = true;
                            $current   = substr($current, 0, -1); // drop the first '-'
                            continue;
                        }
                    }
                    if ($char === '#') {
                        $in_line_c = true;
                        continue;
                    }
                    if ($char === '*' && $current !== '' && substr($current, -1) === '/') {
                        // `/*!` and `/*+` are executable comments, keep them.
                        $next = self::peek_byte($buffer, $i + 1, $handle);
                        if ($next !== '!' && $next !== '+') {
                            $in_blk_c = true;
                            $current  = substr($current, 0, -1); // drop the '/'
                            continue;
                        }
                    }

                    // String / identifier openers.
                    if ($char === "'" || $char === '"' || $char === '`') {
                        $in_string = true;
                        $quote     = $char;
                        $current  .= $char;
                        continue;
                    }

                    // DELIMITER directive: mysqldump emits these around
                    // triggers, procedures, and events. Without honouring it
                    // the `;` inside a trigger body splits the statement and
                    // the restore fails with a syntax error.
                    if (($char === 'd' || $char === 'D') && trim($current) === '') {
                        $word = self::read_delimiter_directive($buffer, $i, $handle);
                        if ($word !== null) {
                            $delimiter = $word['delimiter'];
                            $i         = $word['resume_index'];
                            $current   = '';
                            continue;
                        }
                    }

                    // Statement terminator (may be multi-byte after DELIMITER).
                    if ($char === $delimiter[0]
                        && (strlen($delimiter) === 1
                            || self::matches_delimiter($buffer, $i, $delimiter, $handle))
                    ) {
                        $end = $base + $i + strlen($delimiter);
                        $run($current, $end);
                        $current = '';
                        $i      += strlen($delimiter) - 1;

                        $state['offset']    = $end;
                        $state['delimiter'] = $delimiter;

                        $now = microtime(true);
                        if ($now - $last_save >= self::IMPORT_COMMIT_INTERVAL) {
                            $last_save = $now;
                            $save(false, $state);
                        }
                        if ($should_stop !== null && $should_stop()) {
                            $save(true, $state);
                            return $state;
                        }
                        continue;
                    }

                    $current .= $char;
                }
            }

            // Trailing statement without a closing delimiter.
            if (trim($current) !== '') {
                $run($current, (int) ftell($handle));
            }
        } finally {
            fclose($handle);
            if ($hwh) {
                fclose($hwh);
            }
        }

        if ((int) $state['errors'] > 0) {
            Log::warning('restore_sql_errors', sprintf('%d statement(s) of the database dump failed; see the PHP error log for each one.', (int) $state['errors']));
        }

        $state['imported'] = true;
        $save(true, $state);
        return $state;
    }

    /**
     * A table prefix no table in this database starts with yet.
     */
    private static function unused_prefix(string $lead): string {
        global $wpdb;
        $names = (array) $wpdb->get_col('SHOW TABLES');
        $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
        for ($try = 0; $try < 200; $try++) {
            $p = $lead . $chars[random_int(0, 35)] . $chars[random_int(0, 35)] . '_';
            $taken = false;
            foreach ($names as $n) {
                if (stripos((string) $n, $p) === 0) {
                    $taken = true;
                    break;
                }
            }
            if (!$taken) {
                return $p;
            }
        }
        throw new \RuntimeException('Could not find a free temporary table prefix for the restore.');
    }

    /**
     * Switch the staged tables in, keeping the live ones aside.
     *
     * The plan (which table goes where) is committed BEFORE the rename, and
     * the rename is one atomic statement, so a request killed around it is
     * resolved on the next call by looking at which names exist.
     *
     * @param array<string, mixed> $state
     */
    private static function swap_staged(array &$state, callable $save): void {
        global $wpdb;

        $existing = array_flip(array_map('strval', (array) $wpdb->get_col('SHOW TABLES')));

        if (!isset($state['plan'])) {
            $b    = self::unused_prefix('sb');
            $plan = [];
            foreach ((array) $state['tables'] as $staged => $final) {
                $aside = null;
                if (isset($existing[$final])) {
                    $aside = $b . substr((string) $final, strlen((string) $state['final']));
                    if (strlen($aside) > 64) {
                        $aside = ''; // cannot keep it: dropped at the switch
                    }
                }
                $plan[] = [(string) $staged, (string) $final, $aside];
            }
            $state['plan'] = $plan;
            $state['B']    = $b;
            $save(true);
        }

        $plan = (array) $state['plan'];
        if ($plan !== [] && isset($existing[$plan[0][0]])) {
            $renames = [];
            foreach ($plan as [$staged, $final, $aside]) {
                if ($aside === '') {
                    $wpdb->query('DROP TABLE IF EXISTS `' . self::ident($final) . '`'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table names are escaped for backtick quoting by self::ident(); identifiers cannot be bound with prepare() before WP 6.2 (%i).
                } elseif ($aside !== null) {
                    $renames[] = '`' . self::ident($final) . '` TO `' . self::ident($aside) . '`';
                }
            }
            foreach ($plan as [$staged, $final]) {
                $renames[] = '`' . self::ident($staged) . '` TO `' . self::ident($final) . '`';
            }
            if ($wpdb->query('RENAME TABLE ' . implode(', ', $renames)) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are escaped for backtick quoting by self::ident(); identifiers cannot be bound with prepare() before WP 6.2 (%i).
                throw new \RuntimeException('Could not switch the restored database in: ' . $wpdb->last_error);
            }
        }

        $state['swapped'] = true;
        wp_cache_flush();
        $save(true);

        Log::info('restore_db_switched', sprintf('Restored database switched in (%d tables). The previous tables are kept until the restore finishes.', count($plan)));
    }

    /**
     * Undo a switch: the previous tables come back, the restored ones go.
     * Safe to call on a state that never switched (it just cleans up).
     *
     * @param array<string, mixed> $state
     */
    public static function rollback_swap(array $state): bool {
        global $wpdb;

        if (empty($state['stage'])) {
            return false;
        }
        if (empty($state['swapped'])) {
            self::discard_staging($state);
            return true;
        }

        $renames = [];
        foreach ((array) ($state['plan'] ?? []) as [$staged, $final, $aside]) {
            $renames[] = '`' . self::ident($final) . '` TO `' . self::ident($staged) . '`';
            if ($aside !== null && $aside !== '') {
                $renames[] = '`' . self::ident($aside) . '` TO `' . self::ident($final) . '`';
            }
        }
        $ok = $renames === [] || $wpdb->query('RENAME TABLE ' . implode(', ', $renames)) !== false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Table names are escaped for backtick quoting by self::ident(); identifiers cannot be bound with prepare() before WP 6.2 (%i).
        if ($ok) {
            self::discard_staging($state);
            wp_cache_flush();
        }
        Log::warning('restore_db_rolled_back', $ok
            ? 'The restore did not finish; the previous database was switched back in.'
            : 'The restore did not finish and switching the previous database back failed: ' . $wpdb->last_error);
        return $ok;
    }

    /** Drop every table still under this import's staging prefix. */
    public static function discard_staging(array $state): void {
        self::drop_prefixed((string) ($state['S'] ?? ''));
    }

    /** The restore finished: drop the previous tables kept aside. */
    public static function drop_previous_tables(array $state): void {
        if (!empty($state['swapped'])) {
            self::drop_prefixed((string) ($state['B'] ?? ''));
        }
    }

    private static function drop_prefixed(string $prefix): void {
        global $wpdb;
        if (!preg_match('/^s[rb][a-z0-9]{2}_$/', $prefix)) {
            return; // only ever drop names this class generated
        }
        $names = (array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($prefix) . '%'));
        foreach ($names as $n) {
            $wpdb->query('DROP TABLE IF EXISTS `' . self::ident((string) $n) . '`'); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table names are escaped for backtick quoting by self::ident(); identifiers cannot be bound with prepare() before WP 6.2 (%i).
        }
    }

    /** Backtick-safe identifier. */
    private static function ident(string $name): string {
        return str_replace('`', '``', $name);
    }

    /**
     * Keys WordPress core builds from the table prefix. After the tables are
     * renamed these still carry the SOURCE prefix, and WordPress then finds no
     * roles (every user loses every capability, admin included) and no
     * per-user settings.
     *
     * Deliberately a fixed list, not "every key that starts with the old
     * prefix": a theme or plugin is free to name its own options with the
     * same letters (a theme called `bzm` storing `bzm_gsheets_auth`), and a
     * blanket rename would silently corrupt those.
     */
    private const PREFIX_BOUND_USERMETA = [
        'capabilities',
        'user_level',
        'user-settings',
        'user-settings-time',
        'dashboard_quick_press_last_post_id',
        'persisted_preferences',
    ];

    private static function rename_prefixed_keys(\wpdb $wpdb, string $from, string $to, ?string $tables = null): void {
        // $tables: prefix of the tables to edit (the staging prefix while a
        // restore is still staged), $to: prefix the KEYS must carry.
        $tables   = $tables ?? $to;
        $options  = $tables . 'options';
        $usermeta = $tables . 'usermeta';

        // Each rename only runs while a source key is still there, so running
        // this twice (a request killed in between) cannot delete keys that
        // were already renamed.
        // wp_options: `{prefix}user_roles` holds the whole role table.
        $has = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM `{$options}` WHERE option_name = %s",
            $from . 'user_roles'
        ));
        if ($has === null || (int) $has > 0) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM `{$options}` WHERE option_name = %s",
                $to . 'user_roles'
            ));
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$options}` SET option_name = %s WHERE option_name = %s",
                $to . 'user_roles',
                $from . 'user_roles'
            ));
        }

        foreach (self::PREFIX_BOUND_USERMETA as $suffix) {
            $has = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM `{$usermeta}` WHERE meta_key = %s",
                $from . $suffix
            ));
            if ($has !== null && (int) $has === 0) {
                continue;
            }
            $wpdb->query($wpdb->prepare(
                "DELETE FROM `{$usermeta}` WHERE meta_key = %s",
                $to . $suffix
            ));
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$usermeta}` SET meta_key = %s WHERE meta_key = %s",
                $to . $suffix,
                $from . $suffix
            ));
        }

        wp_cache_flush();
    }

    /**
     * Rewrite the TABLE NAMES in one DDL/DML statement from the source prefix
     * to this site's prefix. Only identifiers in table position are touched:
     * the backticked name right after DROP/CREATE/ALTER/LOCK TABLE(S), INSERT
     * INTO / REPLACE INTO, and REFERENCES inside a CREATE. Never row data,
     * so a post that happens to contain the text `bzm_posts` survives as-is.
     */
    public static function rewrite_table_prefix(string $sql, string $from, string $to): string {
        if ($from === '' || $from === $to) {
            return $sql;
        }
        $q = preg_quote($from, '/');

        // Head of statement.
        $sql = (string) preg_replace(
            '/^(\s*(?:\/\*!\d*\s*)?(?:DROP\s+TABLE(?:\s+IF\s+EXISTS)?|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?|ALTER\s+TABLE|LOCK\s+TABLES|INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO)\s+`)' . $q . '/i',
            '${1}' . $to,
            $sql,
            1
        );

        // Foreign keys point at other prefixed tables.
        if (preg_match('/^\s*ALTER\s+TABLE/i', $sql)) {
            $sql = (string) preg_replace('/(REFERENCES\s+`)' . $q . '/i', '${1}' . $to, $sql);
        }
        if (preg_match('/^\s*CREATE\s+TABLE/i', $sql)) {
            $create_end = strpos($sql, ') ENGINE');
            $head = $create_end === false ? $sql : substr($sql, 0, $create_end);
            $tail = $create_end === false ? '' : substr($sql, $create_end);
            $head = (string) preg_replace('/(REFERENCES\s+`)' . $q . '/i', '${1}' . $to, $head);
            $sql  = $head . $tail;
        }

        return $sql;
    }

    /**
     * Work out the source prefix of an older backup whose manifest has no
     * db_prefix: every WordPress dump contains exactly one `<prefix>options`
     * table, and it is written near the top of the file.
     */
    public static function detect_dump_prefix(string $sql_file): string {
        $h = @fopen($sql_file, 'rb');
        if ($h === false) {
            return '';
        }
        $found = '';
        $scanned = 0;
        while (!feof($h) && $scanned < 64 * 1024 * 1024) {
            $line = fgets($h, 1024 * 1024);
            if ($line === false) {
                break;
            }
            $scanned += strlen($line);
            if (preg_match('/^DROP TABLE IF EXISTS `([A-Za-z0-9_]*?)options`;/', $line, $m)) {
                $found = $m[1];
                break;
            }
        }
        fclose($h);
        return $found;
    }

    /**
     * Look ahead one byte, transparently crossing a chunk boundary.
     *
     * The tokenizer needs one byte of lookahead to disambiguate `--` (comment
     * only when followed by whitespace) and `/*!` (executable comment). When
     * the byte we need is the first byte of the *next* fread() chunk we peek
     * it from the stream and rewind, so the main loop still sees it.
     */
    private static function peek_byte(string $buffer, int $index, $handle): string {
        if ($index < strlen($buffer)) {
            return $buffer[$index];
        }
        $pos  = ftell($handle);
        $byte = (string) fread($handle, 1);
        if ($pos !== false) {
            fseek($handle, $pos);
        }
        return $byte;
    }

    /**
     * Test whether the bytes at $index match a multi-character delimiter,
     * peeking across a chunk boundary when necessary.
     */
    private static function matches_delimiter(string $buffer, int $index, string $delimiter, $handle): bool {
        $len       = strlen($delimiter);
        $available = substr($buffer, $index, $len);
        if (strlen($available) < $len) {
            $pos = ftell($handle);
            $available .= (string) fread($handle, $len - strlen($available));
            if ($pos !== false) {
                fseek($handle, $pos);
            }
        }
        return $available === $delimiter;
    }

    /**
     * Parse a `DELIMITER <token>` directive starting at $index.
     *
     * Returns the new delimiter plus the buffer index to resume from, or null
     * when the text at $index isn't actually a DELIMITER directive.
     *
     * @return array{delimiter:string,resume_index:int}|null
     */
    private static function read_delimiter_directive(string $buffer, int $index, $handle): ?array {
        // Pull enough bytes to cover "DELIMITER " plus a short token, crossing
        // the chunk boundary if needed.
        $window = substr($buffer, $index, 32);
        if (strlen($window) < 32) {
            $pos     = ftell($handle);
            $window .= (string) fread($handle, 32 - strlen($window));
            if ($pos !== false) {
                fseek($handle, $pos);
            }
        }

        if (!preg_match('/^DELIMITER[ \t]+(\S+)[ \t]*(\r?\n|$)/i', $window, $m)) {
            return null;
        }

        $consumed = strlen($m[0]);
        // Only the portion that lives in this buffer advances the loop index;
        // any remainder is naturally consumed by the following reads.
        return [
            'delimiter'    => $m[1],
            'resume_index' => $index + min($consumed, strlen($buffer) - $index) - 1,
        ];
    }

    /**
     * Normalise, URL-replace, and execute a single SQL statement.
     *
     * Why strip-leading-comments matters:
     *   The tokenizer splits on top-level `;`, so a statement can legitimately
     *   look like `-- Table: wp_users\nDROP TABLE IF EXISTS wp_users;`, the
     *   leading comment block is attached to the real DDL. A naive
     *   `str_starts_with('--')` skip would silently drop the DROP TABLE and
     *   cause "Table already exists" + duplicate-PK failures on restore.
     */
    /**
     * @param array<string, mixed> $state  Import state (tables, session, errors).
     * @param bool                 $replay The statement may already have run
     *                                     before the previous request died.
     */
    private static function execute_statement(
        \wpdb $wpdb,
        string $statement,
        bool $do_replace,
        string $old_url,
        string $new_url,
        string $old_no_scheme,
        string $new_no_scheme,
        array &$state = [],
        bool $replay = false
    ): void {
        $trimmed = self::strip_leading_comments($statement);
        if ($trimmed === '') {
            return;
        }

        if (self::$prefix_from !== '') {
            $trimmed = self::rewrite_table_prefix($trimmed, self::$prefix_from, self::$prefix_to);
        }

        $staging   = !empty($state['stage']);
        $table     = self::check_statement($trimmed, $staging ? (string) $state['S'] : ((string) ($state['final'] ?? '') !== '' ? (string) $state['final'] : (string) $wpdb->prefix));
        $is_create = $table !== null;

        if ($staging && $table !== null) {
            if (strlen($table) > 64) {
                throw new \RuntimeException(sprintf('Table name %s is too long to stage.', $table), self::STAGING_UNSUPPORTED);
            }
            if ($is_create || preg_match('/^ALTER\s/i', $trimmed)) {
                // Foreign key names are unique per database: the staged copy
                // must not reuse the live table's. MySQL names them itself.
                $trimmed = (string) preg_replace('/CONSTRAINT\s+`(?:[^`]|``)+`\s+FOREIGN\s+KEY/i', 'FOREIGN KEY', $trimmed);
            }
        }

        if ($replay) {
            $trimmed = (string) preg_replace('/^(\s*)INSERT\s+INTO\b/i', '${1}INSERT IGNORE INTO', $trimmed, 1);
            $state['replayed'] = (int) ($state['replayed'] ?? 0) + 1;
        }

        if ($do_replace) {
            $trimmed = self::replace_urls_with_aliases($trimmed, $old_url, $new_url, $old_no_scheme, $new_no_scheme);
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Restoring trusted admin-provided SQL dump.
        $result = $wpdb->query($trimmed);
        $error  = $result === false ? (string) $wpdb->last_error : '';
        if ($error !== '') {
            $result = self::recover_statement($wpdb, $trimmed, $state);
            // A helper query inside the retry resets last_error: keep the
            // original reason unless the retry produced a new one.
            $error = $result === false ? ((string) $wpdb->last_error !== '' ? (string) $wpdb->last_error : $error) : '';
        }

        // Log failures so silent row-loss is visible in debug.log rather than
        // surfacing only as "data missing after restore". wpdb returns false on
        // DDL/DML errors; last_error carries the MySQL message.
        if ($result === false && $error !== '') {
            $state['errors'] = (int) ($state['errors'] ?? 0) + 1;
            $preview = substr($trimmed, 0, 160);
            Log::warning('import_sql_failed', 'A statement in the backup failed: ' . $error, ['statement' => $preview]);

            // A staged table that could not be created would silently keep
            // the live table at the switch. Stop instead: nothing on the live
            // site has changed yet.
            if ($staging && $is_create) {
                throw new \RuntimeException(sprintf('Could not create table %s while restoring: %s', (string) $table, $error));
            }
            // A server limit or a missing privilege would drop rows one by
            // one without anyone noticing. While staging, the live site has
            // not changed yet, so stop and say which limit it was.
            if ($staging) {
                $fatal = self::fatal_import_error($wpdb, $error, $trimmed, (string) $table);
                if ($fatal !== '') {
                    throw new \RuntimeException($fatal);
                }
            }
            return;
        }

        // Session settings are replayed at the start of every later slice.
        if (preg_match('/^(?:\/\*!\d*\s*)?SET\s/i', $trimmed)) {
            self::assert_session_safe($wpdb);
            if (strlen($trimmed) < 512) {
                $session   = (array) ($state['session'] ?? []);
                $session[] = $trimmed;
                $state['session'] = array_values(array_slice(array_unique($session), -20));
            }
        }

        if ($staging && $is_create && $table !== null) {
            $state['tables'][$table] = (string) $state['final'] . substr($table, strlen((string) $state['S']));
        }
    }

    /** Collations older MySQL / MariaDB servers know, best first. */
    private const COLLATION_FALLBACKS = ['utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci'];

    /**
     * Try once more after a statement failed for a reason we can fix here.
     *
     * - Unknown collation/charset: a dump from MySQL 8 (utf8mb4_0900_ai_ci,
     *   utf8mb3) or MariaDB 11 (uca1400) restored on an older server. The
     *   CREATE TABLE is rewritten to a collation this server has.
     * - Lost connection on a normal-sized statement: reconnect, re-apply
     *   the session settings, run it again.
     *
     * @param array<string, mixed> $state
     * @return int|bool The query result of the retry, or false.
     */
    private static function recover_statement(\wpdb $wpdb, string $sql, array &$state) {
        $err = strtolower((string) $wpdb->last_error);

        if (str_contains($err, 'unknown collation') || str_contains($err, 'unknown character set')) {
            foreach (self::COLLATION_FALLBACKS as $fallback) {
                $fixed = self::downgrade_collations($sql, $fallback);
                if ($fixed === $sql) {
                    continue;
                }
                $result = $wpdb->query($fixed); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- trusted dump.
                if ($result !== false) {
                    if (empty($state['collation_fixed'])) {
                        Log::info('restore_collation_fallback', sprintf('This database server does not know a collation used in the backup; tables were created with %s instead.', $fallback));
                    }
                    $state['collation_fixed'] = (int) ($state['collation_fixed'] ?? 0) + 1;
                    return $result;
                }
                if (!str_contains(strtolower($wpdb->last_error), 'unknown collation')) {
                    return false;
                }
            }
            return false;
        }

        if (str_contains($err, 'gone away') || str_contains($err, 'lost connection')) {
            // wpdb has reconnected (or will now): a new session has lost the
            // dump's SETs, so put them back before anything else runs.
            if (!$wpdb->check_connection(false)) {
                return false;
            }
            $wpdb->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
            foreach ((array) ($state['session'] ?? []) as $set) {
                $wpdb->query((string) $set); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- dump SETs.
            }
            self::assert_session_safe($wpdb);
            if (strlen($sql) >= self::max_packet($wpdb)) {
                return false; // retrying cannot help: the statement itself is too big
            }
            return $wpdb->query($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- trusted dump.
        }

        return false;
    }

    /**
     * Rewrite collations/charsets newer than this server to $fallback.
     */
    public static function downgrade_collations(string $sql, string $fallback): string {
        $sql = (string) preg_replace('/\butf8mb4_(?:0900|uca1400)_[a-z0-9_]+\b/i', $fallback, $sql);
        $sql = (string) preg_replace('/\butf8mb4_unicode_520_ci\b/i', $fallback, $sql);
        $sql = (string) preg_replace('/\butf8mb3_([a-z0-9_]+)\b/i', 'utf8_$1', $sql);
        $sql = (string) preg_replace('/\butf8mb3\b/i', 'utf8', $sql);
        return $sql;
    }

    /** This server's max_allowed_packet in bytes (16 MB when unknown). */
    private static function max_packet(\wpdb $wpdb): int {
        static $packet = null;
        if ($packet === null) {
            $packet = (int) $wpdb->get_var('SELECT @@max_allowed_packet');
            if ($packet <= 0) {
                $packet = 16 * 1024 * 1024;
            }
        }
        return $packet;
    }

    /**
     * Technical message for an import failure that must stop the restore,
     * or '' for one that may be skipped. The bracketed tag is what
     * Errors::classify_restore() keys on.
     */
    private static function fatal_import_error(\wpdb $wpdb, string $error, string $sql, string $table): string {
        $e = strtolower($error);
        if (str_contains($e, 'max_allowed_packet') || str_contains($e, 'packet bigger')
            || ((str_contains($e, 'gone away') || str_contains($e, 'lost connection')) && strlen($sql) >= self::max_packet($wpdb))) {
            return sprintf(
                'A row of table %s is %s, larger than this database server accepts in one go (max_allowed_packet = %s). [database packet limit]',
                $table !== '' ? $table : '?',
                size_format(strlen($sql)),
                size_format(self::max_packet($wpdb))
            );
        }
        // Only table-level denials (INSERT/CREATE/ALTER/DROP command denied).
        // "Access denied; you need the SUPER privilege" comes from a view or
        // trigger DEFINER and was always skipped: keep skipping it.
        if (str_contains($e, 'command denied')) {
            return 'The database user is not allowed to do this: ' . $error . ' [database privileges]';
        }
        if (str_contains($e, 'gone away') || str_contains($e, 'lost connection')) {
            return 'Lost the connection to the database while restoring table ' . ($table !== '' ? $table : '?') . ': ' . $error . ' [database connection]';
        }
        return '';
    }

    /**
     * Can the database user do what a restore does (CREATE, INSERT, ALTER,
     * RENAME, DROP)? Run before the restore touches the database.
     *
     * @return string '' when it can, otherwise the technical reason.
     */
    public static function probe_privileges(): string {
        global $wpdb;
        $a = 'ssprobe' . strtolower(wp_generate_password(6, false)) . '_a';
        $b = substr($a, 0, -1) . 'b';
        // DROP is tried straight after the first CREATE: a user who cannot
        // drop cannot clean up either, so find that out with one empty table.
        $steps = [
            'CREATE TABLE' => "CREATE TABLE `{$a}` (`id` INT NOT NULL PRIMARY KEY)",
            'DROP TABLE '  => "DROP TABLE `{$a}`",
            'CREATE TABLE ' => "CREATE TABLE `{$a}` (`id` INT NOT NULL PRIMARY KEY)",
            'INSERT'       => "INSERT INTO `{$a}` (`id`) VALUES (1)",
            'ALTER TABLE'  => "ALTER TABLE `{$a}` ADD COLUMN `v` INT NULL",
            'RENAME TABLE' => "RENAME TABLE `{$a}` TO `{$b}`",
            'DROP TABLE'   => "DROP TABLE `{$b}`",
        ];
        $failed = '';
        $suppress = $wpdb->suppress_errors(true);
        foreach ($steps as $what => $sql) {
            if ($wpdb->query($sql) === false) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed SQL.
                $failed = sprintf('The database user cannot %s: %s [database privileges]', trim($what), $wpdb->last_error !== '' ? $wpdb->last_error : 'no reason given');
                break;
            }
        }
        $wpdb->query("DROP TABLE IF EXISTS `{$a}`");
        $wpdb->query("DROP TABLE IF EXISTS `{$b}`");
        if ($failed !== '' && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $a)) === $a) {
            $failed .= sprintf(' (the empty test table %s could not be removed; it is safe to delete)', $a);
        }
        $wpdb->suppress_errors($suppress);
        return $failed;
    }

    /**
     * Strip leading `--` and `/* *\/` comment lines from a statement, then trim.
     *
     * Leaves trailing/inline comments intact (MySQL accepts them). Returns
     * empty string if the statement was nothing but comments/whitespace.
     *
     * MySQL conditional-execution comments (`/*!40101 SET ... *\/` and optimiser
     * hints `/*+ ... *\/`) are NOT stripped. They carry executable SQL that
     * mysqldump-produced files depend on. Treating them as comments silently
     * dropped charset/sql_mode setup and produced mojibake on restore.
     */
    private static function strip_leading_comments(string $statement): string {
        $s = ltrim($statement);
        while ($s !== '') {
            if (str_starts_with($s, '--')) {
                $nl = strpos($s, "\n");
                if ($nl === false) {
                    return '';
                }
                $s = ltrim(substr($s, $nl + 1));
                continue;
            }
            if (str_starts_with($s, '#')) {
                $nl = strpos($s, "\n");
                if ($nl === false) {
                    return '';
                }
                $s = ltrim(substr($s, $nl + 1));
                continue;
            }
            // `/*!` and `/*+` are executable, not comments. Stop stripping.
            if (str_starts_with($s, '/*') && !str_starts_with($s, '/*!') && !str_starts_with($s, '/*+')) {
                $end = strpos($s, '*/');
                if ($end === false) {
                    return '';
                }
                $s = ltrim(substr($s, $end + 2));
                continue;
            }
            break;
        }
        return $s;
    }

    /**
     * Replace old site URL with new site URL in a SQL fragment.
     *
     * Correctness:
     *   - Recomputes serialized string byte-lengths with strlen() (byte count).
     *   - Only rewrites `s:N:"...";` tokens whose content actually changed.
     *
     * Note on serialized objects: legitimate WordPress data routinely contains
     * serialized objects (stdClass widgets, cron hooks, transient payloads),
     * so a blanket reject produces false positives on real backups. Import is
     * already gated by `manage_options` + nonce + manifest signature, which
     * puts it inside the trusted-admin boundary. We log detected objects for
     * auditability but do not abort the restore.
     *
     * Works on full dumps or individual statements (streaming-safe).
     */
    private static function replace_urls_with_aliases(
        string $sql,
        string $old_url,
        string $new_url,
        string $old_no_scheme,
        string $new_no_scheme
    ): string {
        // Build a replacement map covering every scheme + escape variant
        // we've seen in real sites. Why:
        //
        // Page builders (Breakdance, Elementor, Oxygen, Bricks) store their
        // tree as JSON-inside-postmeta, and inside that JSON URLs are stored
        // with backslash-escaped slashes: `https:\/\/old.com\/...`. Further,
        // sites often mix schemes. A site running on HTTPS exports
        // with `home_url = https://old.com` but the backup's DB can
        // legitimately contain HTTP variants (hardcoded assets, CDN
        // fallbacks, plugins that force-regenerate URLs). When migrating
        // to a site that only serves HTTP,
        // the replacer must swap BOTH `https://old.com` AND `http://old.com`
        // to the destination's canonical URL, otherwise a page builder renders
        // `<img src="https://new-site/...">` on a server that only
        // answers HTTP, and the browser shows a broken image.
        //
        // We derive bare hosts from both old_url and new_url, then build
        // the cross-product of schemes and escape forms so strtr() can do a
        // single-pass replacement with array_combine(). This mirrors how
        // All-in-One WP Migration handles the problem.
        $pairs = self::build_replacement_pairs($old_url, $new_url, $old_no_scheme, $new_no_scheme);
        if (empty($pairs)) {
            return $sql;
        }

        // Fast-path: only rewrite statements that actually contain one of
        // our source patterns. Checking str_contains against each `from`
        // is cheap compared to the serialize-preserving walker.
        $hit = false;
        foreach ($pairs as $from => $_) {
            if ($from !== '' && str_contains($sql, $from)) {
                $hit = true;
                break;
            }
        }
        if (!$hit) {
            return $sql;
        }

        // Audit-only: note presence of serialized objects without blocking.
        self::log_serialized_object_markers($sql);

        return self::rewrite_serialized_preserving($sql, $pairs);
    }

    /**
     * Build the full replacement map. Returns [from => to, ...] with:
     *   - scheme variants: https://, http://, and protocol-relative //
     *   - bare host variant (old host to new host)
     *   - JSON-escaped variants (forward slashes as \/ )
     *   - trailing-slash variants dropped (str_replace is substring-based)
     *
     * All entries map TO the new canonical URL (with its new scheme), so
     * cross-scheme migrations (https to http or the other way) flatten to the
     * destination's canonical form.
     *
     * Order matters: longest patterns come first so strtr() (which is
     * greedy on longest match) rewrites the most specific variants before
     * the shorter bare-host one touches a substring of a URL.
     *
     * @return array<string,string>
     */
    public static function build_replacement_pairs(
        string $old_url,
        string $new_url,
        string $old_no_scheme,
        string $new_no_scheme
    ): array {
        if ($old_url === '' || $new_url === '') {
            return [];
        }

        // Strip trailing slashes so substitutions don't double-slash the
        // following path component.
        $old_url       = rtrim($old_url, '/');
        $new_url       = rtrim($new_url, '/');
        $old_no_scheme = rtrim($old_no_scheme, '/');
        $new_no_scheme = rtrim($new_no_scheme, '/');

        // Idempotency guard: if old === new in every respect, skip the
        // whole replacement pass. Running this twice with the same map on
        // already-replaced content is a no-op, but short-circuiting saves
        // the whole byte-walker run on multi-GB dumps.
        if ($old_url === $new_url && $old_no_scheme === $new_no_scheme) {
            return [];
        }

        // Short-pattern safety: a bare hostname without a dot is never
        // rewritten on its own. Matched as a substring it would also hit
        // longer words and plain text that happens to contain it. Such a
        // host is still rewritten as part of the full URL with its scheme
        // and port.
        $has_dot = str_contains($old_no_scheme, '.') && str_contains($new_no_scheme, '.');

        $new_scheme = str_starts_with($new_url, 'https://') ? 'https' : 'http';

        // www and non-www variants. WordPress sites commonly migrate between
        // www.example.com and example.com. The canonical pair above handles
        // the configured URLs; these extras catch the other variant that
        // might linger in post_content or widget data from earlier moves.
        $old_hosts = [$old_no_scheme];
        $new_hosts = [$new_no_scheme];
        if (str_starts_with($old_no_scheme, 'www.') && !str_starts_with($new_no_scheme, 'www.')) {
            $old_hosts[] = substr($old_no_scheme, 4);
            $new_hosts[] = $new_no_scheme;
        } elseif (!str_starts_with($old_no_scheme, 'www.') && str_starts_with($new_no_scheme, 'www.')) {
            $old_hosts[] = 'www.' . $old_no_scheme;
            $new_hosts[] = $new_no_scheme;
        }

        $variants = [];
        foreach ($old_hosts as $idx => $old_host) {
            $new_host = $new_hosts[$idx] ?? $new_no_scheme;

            // Scheme-explicit plain.
            $variants['https://' . $old_host] = $new_scheme . '://' . $new_host;
            $variants['http://'  . $old_host] = $new_scheme . '://' . $new_host;

            // JSON-escaped (`https:\/\/old.com`): page builders store their
            // trees as JSON inside postmeta; json_encode() escapes forward
            // slashes by default.
            $variants['https:\\/\\/' . $old_host] = $new_scheme . ':\\/\\/' . $new_host;
            $variants['http:\\/\\/'  . $old_host] = $new_scheme . ':\\/\\/' . $new_host;

            // Protocol-relative (used in CSS/HTML for retina + CDN patterns).
            $variants['//' . $old_host]     = '//' . $new_host;
            $variants['\\/\\/' . $old_host] = '\\/\\/' . $new_host;

            // Bare host fallback (relative URLs, dangling hosts, references
            // in plain prose). Only emit when safe (has dot) and hosts differ.
            if ($has_dot && $old_host !== $new_host) {
                $variants[$old_host] = $new_host;
            }
        }

        // Drop any self-mappings (no-op) and empty keys.
        foreach ($variants as $from => $to) {
            if ($from === '' || $from === $to) {
                unset($variants[$from]);
            }
        }

        return $variants;
    }

    /**
     * Remove leading http:// or https:// from a string, returning the
     * protocol-relative form. Preserves the rest of the URL byte-for-byte.
     */
    private static function strip_scheme_prefix(string $url): string {
        return (string) preg_replace('#^https?:#i', '', $url);
    }

    /**
     * Log (once per import) whether the SQL contains `O:` or `C:` serialized
     * class markers. Non-blocking; legitimate WordPress data contains these.
     *
     * Detects both unescaped (`O:8:"X":...`) and SQL-escaped (`O:8:\"X\":...`)
     * forms, so dumps written with mysqli_real_escape_string are covered too.
     */
    private static function log_serialized_object_markers(string $sql): void {
        static $already_logged = false;
        if ($already_logged) {
            return;
        }
        $patterns = [
            '/\bO:\d+:"[^"]+":\d+:\{/',
            '/\bC:\d+:"[^"]+":\d+:\{/',
            '/\bO:\d+:\\\\"[^"\\\\]+\\\\":\d+:\{/',
            '/\bC:\d+:\\\\"[^"\\\\]+\\\\":\d+:\{/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $sql) === 1) {
                Log::info('import_serialized_objects', 'The database contains serialized objects (normal for widgets, cron and transients).');
                $already_logged = true;
                return;
            }
        }
    }

    /**
     * Single-pass byte-stream walker that:
     *   1. Replaces URL occurrences in plain text regions.
     *   2. For each `s:<N>:"..."` serialized-string token (unescaped form) or
     *      `s:<N>:\"...\"` (SQL-escaped form), validates
     *      the declared byte-length, replaces URLs inside the logical payload,
     *      and recomputes the length prefix ONLY if the payload changed.
     *
     * Both forms are handled because a dump written with
     * mysqli_real_escape_string escapes `"` too, and it must still import
     * correctly when the site URL changes.
     */
    /**
     * @param array<string,string> $pairs Replacement map built by build_replacement_pairs().
     */
    private static function rewrite_serialized_preserving(string $sql, array $pairs): string {
        $len        = strlen($sql);
        $out        = '';
        $i          = 0;
        $plain_from = 0;

        // Longest-first so more-specific variants (scheme+host) rewrite
        // before the bare-host pattern could touch the same substring.
        uksort($pairs, static fn($a, $b): int => strlen($b) <=> strlen($a));
        $from = array_keys($pairs);
        $to   = array_values($pairs);

        $replace_in = static function (string $s) use ($from, $to): string {
            // strtr with an associative array is the canonical multi-pattern
            // single-pass replacer, the same approach All-in-One WP Migration
            // uses. It's O(n*m) in worst case but much faster in practice
            // than looping str_replace().
            return strtr($s, array_combine($from, $to));
        };

        while ($i < $len) {
            // Look for the next `s:` that could start a serialized string token.
            if ($sql[$i] !== 's' || $i + 3 >= $len || $sql[$i + 1] !== ':') {
                $i++;
                continue;
            }

            // Read digit run after `s:`.
            $d = $i + 2;
            while ($d < $len && ctype_digit($sql[$d])) {
                $d++;
            }
            if ($d === $i + 2 || $d + 1 >= $len || $sql[$d] !== ':') {
                $i++;
                continue;
            }

            $declared_len = (int) substr($sql, $i + 2, $d - ($i + 2));

            // Detect token form:
            //   unescaped:   s:N:"..."
            //   SQL-escaped: s:N:\"...\"
            $token = null;
            if ($sql[$d + 1] === '"') {
                $token = self::parse_unescaped_sstring($sql, $len, $d + 2, $declared_len);
            } elseif ($d + 2 < $len && $sql[$d + 1] === '\\' && $sql[$d + 2] === '"') {
                $token = self::parse_escaped_sstring($sql, $len, $d + 3, $declared_len);
            }

            if ($token === null) {
                $i++;
                continue;
            }

            // Flush plain region with URL replacement applied.
            if ($plain_from < $i) {
                $out .= $replace_in(substr($sql, $plain_from, $i - $plain_from));
            }

            $content     = $token['content'];
            $new_content = self::rewrite_string_payload($content, $replace_in);

            if ($new_content === $content) {
                // Unchanged: emit verbatim bytes (preserves original escape form).
                $out .= substr($sql, $i, $token['end_pos'] - $i);
            } else {
                // Length prefix counts LOGICAL bytes; the emitted payload must
                // be re-escaped for the surrounding SQL string literal. Getting
                // this pairing wrong is what corrupted every serialized value
                // that contained a quote, backslash, or newline.
                $new_byte_len = strlen($new_content);
                if ($token['escaped']) {
                    // The escaped form also escapes the double quotes.
                    $out .= 's:' . $new_byte_len . ':\\"' . self::escape_sql_value($new_content) . '\\";';
                } else {
                    $out .= 's:' . $new_byte_len . ':"' . self::escape_sql_value($new_content) . '";';
                }
            }

            $i          = $token['end_pos'];
            $plain_from = $i;
        }

        // Trailing plain region.
        if ($plain_from < $len) {
            $out .= $replace_in(substr($sql, $plain_from));
        }

        return $out;
    }

    /**
     * Rewrite the payload of one serialized string, recursing when that payload
     * is itself serialized data.
     *
     * Why recursion is required:
     *   WordPress stores an already-serialized string through
     *   `maybe_serialize()`, which serializes it a SECOND time. A meta value
     *   like `serialize(['inner' => 'https://old/x'])` is therefore stored as
     *       s:53:"a:1:{s:5:"inner";s:27:"https://old/x";}";
     *   A single-level walker rewrites the OUTER length (53 to 60) but leaves
     *   the INNER `s:27:` untouched, so the outer string unserializes fine and
     *   the inner one fails, giving the familiar "widget/page-builder settings are
     *   empty after migration" symptom. Recursing means every nesting level
     *   gets its length prefix recomputed.
     *
     * Depth is bounded because each level strictly shrinks the payload.
     *
     * @param callable(string):string $replace_in Plain-text replacement callback.
     */
    private static function rewrite_string_payload(string $content, callable $replace_in, int $depth = 0): string {
        // Nested serialized data: recurse so inner length prefixes are fixed
        // too. The cheap `s:` probe keeps the common (non-nested) case fast.
        if ($depth < 8 && str_contains($content, 's:') && self::looks_serialized($content)) {
            $inner = self::rewrite_serialized_preserving_inner($content, $replace_in, $depth + 1);
            if ($inner !== $content) {
                return $inner;
            }
        }

        return $replace_in($content);
    }

    /**
     * Cheap structural test for "this string is itself serialized PHP data".
     *
     * Deliberately conservative: we only recurse for container types whose
     * payload can hold further `s:N:"..."` tokens. A false negative just means
     * we fall back to plain replacement (the previous behaviour); a false
     * positive is harmless because the inner walker is a no-op when it finds
     * no valid tokens.
     */
    private static function looks_serialized(string $value): bool {
        if (strlen($value) < 4) {
            return false;
        }
        return (bool) preg_match('/^(a:\d+:\{|O:\d+:"|s:\d+:")/', $value);
    }

    /**
     * Inner recursion entry point: same walker, applied to an already-decoded
     * serialized payload (no SQL escaping involved at this level).
     *
     * @param callable(string):string $replace_in
     */
    private static function rewrite_serialized_preserving_inner(string $payload, callable $replace_in, int $depth): string {
        $len        = strlen($payload);
        $out        = '';
        $i          = 0;
        $plain_from = 0;

        while ($i < $len) {
            if ($payload[$i] !== 's' || $i + 3 >= $len || $payload[$i + 1] !== ':') {
                $i++;
                continue;
            }

            $d = $i + 2;
            while ($d < $len && ctype_digit($payload[$d])) {
                $d++;
            }
            if ($d === $i + 2 || $d + 1 >= $len || $payload[$d] !== ':' || $payload[$d + 1] !== '"') {
                $i++;
                continue;
            }

            $declared_len = (int) substr($payload, $i + 2, $d - ($i + 2));

            // The payload here has ALREADY been un-escaped by the outer parser,
            // so lengths are plain byte offsets. No escape decoding needed.
            $content_start = $d + 2;
            $content_end   = $content_start + $declared_len;
            if ($content_end + 1 >= $len || $payload[$content_end] !== '"' || $payload[$content_end + 1] !== ';') {
                $i++;
                continue;
            }
            $token = [
                'content' => substr($payload, $content_start, $declared_len),
                'end_pos' => $content_end + 2,
            ];

            if ($plain_from < $i) {
                $out .= $replace_in(substr($payload, $plain_from, $i - $plain_from));
            }

            $content     = $token['content'];
            $new_content = self::rewrite_string_payload($content, $replace_in, $depth);

            if ($new_content === $content) {
                $out .= substr($payload, $i, $token['end_pos'] - $i);
            } else {
                $out .= 's:' . strlen($new_content) . ':"' . $new_content . '";';
            }

            $i          = $token['end_pos'];
            $plain_from = $i;
        }

        if ($plain_from < $len) {
            $out .= $replace_in(substr($payload, $plain_from));
        }

        return $out;
    }

    /**
     * Parse an unescaped `s:N:"..."` serialized-string token at the given offset.
     *
     * `N` counts *logical* bytes (what PHP's unserialize() sees),
     * but the token lives inside a SQL string literal where the exporter has
     * escaped backslash, NUL, newline, CR, ^Z and apostrophe. So a value like
     *     https://old.com/a\b        (19 logical bytes)
     * is written to the dump as
     *     s:19:"https://old.com/a\\b"   (20 literal bytes)
     * Slicing 19 raw bytes lands mid-token, the parse fails, and the walker
     * falls back to plain-text replacement, which changes the payload length
     * WITHOUT updating the `s:19:` prefix. unserialize() then rejects the whole
     * row, which is why page-builder / widget settings came back empty after a
     * migration whenever a value happened to contain a quote, a backslash, or a
     * newline. We therefore decode escapes while counting logical bytes.
     *
     * `raw` carries the original (still-escaped) bytes so an unchanged token
     * can be re-emitted verbatim.
     *
     * @return array{content:string,end_pos:int,escaped:bool,raw:string}|null
     */
    private static function parse_unescaped_sstring(string $sql, int $len, int $content_start, int $declared_len): ?array {
        $pos     = $content_start;
        $content = '';
        $count   = 0;

        while ($pos < $len && $count < $declared_len) {
            if ($sql[$pos] === '\\' && $pos + 1 < $len) {
                $content .= self::decode_sql_escape($sql[$pos + 1]);
                $pos     += 2;
            } else {
                $content .= $sql[$pos];
                $pos++;
            }
            $count++;
        }

        if ($count !== $declared_len) {
            return null;
        }
        if ($pos + 1 >= $len || $sql[$pos] !== '"' || $sql[$pos + 1] !== ';') {
            return null;
        }

        return [
            'content' => $content,
            'end_pos' => $pos + 2,
            'escaped' => false,
            'raw'     => substr($sql, $content_start, $pos - $content_start),
        ];
    }

    /**
     * Translate one byte following a backslash in a SQL string literal back to
     * the byte it represents. Mirrors escape_sql_value().
     */
    private static function decode_sql_escape(string $next): string {
        return match ($next) {
            '0'     => "\0",
            'n'     => "\n",
            'r'     => "\r",
            'Z'     => "\x1a",
            default => $next,
        };
    }

    /**
     * Parse a SQL-escaped `s:N:\"...\"` serialized-string token.
     *
     * Decodes backslash escapes while counting logical (unescaped) bytes to
     * find the closing `\";`. Returns the decoded content so URL replacement
     * operates on the same byte sequence the length prefix refers to.
     *
     * @return array{content:string,end_pos:int,escaped:bool}|null
     */
    private static function parse_escaped_sstring(string $sql, int $len, int $content_start, int $declared_len): ?array {
        $pos     = $content_start;
        $content = '';
        $count   = 0;

        while ($pos < $len && $count < $declared_len) {
            if ($sql[$pos] === '\\' && $pos + 1 < $len) {
                $next = $sql[$pos + 1];
                switch ($next) {
                    case '0':  $content .= "\0";    break;
                    case 'n':  $content .= "\n";    break;
                    case 'r':  $content .= "\r";    break;
                    case 'Z':  $content .= "\x1a";  break;
                    case '\\': $content .= '\\';    break;
                    case "'":  $content .= "'";     break;
                    case '"':  $content .= '"';     break;
                    default:   $content .= $next;
                }
                $pos += 2;
            } else {
                $content .= $sql[$pos];
                $pos++;
            }
            $count++;
        }

        if ($count !== $declared_len) {
            return null;
        }
        // Expect closing `\";`
        if ($pos + 2 >= $len || $sql[$pos] !== '\\' || $sql[$pos + 1] !== '"' || $sql[$pos + 2] !== ';') {
            return null;
        }

        return [
            'content' => $content,
            'end_pos' => $pos + 3,
            'escaped' => true,
        ];
    }

    /**
     * Test seam: apply the URL rewrite to a SQL fragment.
     *
     * The replacement walker is the riskiest routine in the plugin. It rewrites
     * serialized payloads byte-by-byte and recomputes their length prefixes, so
     * it needs direct regression coverage. Exposing a thin, side-effect-free
     * wrapper is preferable to reaching in with Reflection, whose
     * setAccessible() is deprecated as of PHP 8.5.
     *
     * Not called by the plugin at runtime. See tests/test-sql-tokenizer.php.
     */
    public static function rewrite_for_tests(string $sql, string $old_url, string $new_url): string {
        $old_no_scheme = (string) preg_replace('#^https?://#', '', $old_url);
        $new_no_scheme = (string) preg_replace('#^https?://#', '', $new_url);

        return self::replace_urls_with_aliases($sql, $old_url, $new_url, $old_no_scheme, $new_no_scheme);
    }

    /**
     * Get total database size in bytes.
     */
    public static function get_size(): int {
        global $wpdb;

        $size = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT SUM(data_length + index_length)
                 FROM information_schema.TABLES
                 WHERE table_schema = %s
                 AND table_name LIKE %s",
                DB_NAME,
                $wpdb->prefix . '%'
            )
        );

        return (int) ($size ?? 0);
    }
}

<?php

declare(strict_types=1);

namespace SitesSaver;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams multi-GB backup archives, SQL dumps and chunked uploads with byte offsets, file locks and atomic renames inside the plugin's own backup folder; WP_Filesystem has no streaming, seek or lock API and may need FTP credentials that a background worker cannot supply.

/**
 * A restore that runs in a background request instead of the browser's.
 *
 * Why: shared hosts cap a request at 60-120 seconds at the web server
 * (LiteSpeed, nginx, Cloudflare), regardless of PHP's own time limit.
 * Extracting and importing a large site takes minutes, so a restore inside
 * the browser's own AJAX request gets a 500/504 back mid-restore and shows
 * "An error occurred." while PHP is still busy rewriting the site.
 *
 * The browser only starts a job and then polls for its state. Every
 * request it makes is short. The work runs in a detached loopback request
 * (the same mechanism the export worker uses); on hosts that block
 * loopbacks, the browser runs it in-request instead, and still reads
 * progress through polling, so a gateway timeout does not hide the
 * outcome.
 *
 * Job state lives in a FILE, not the options table, on purpose: the restore
 * replaces the database halfway through, which would wipe any option or
 * transient tracking it. The job file also carries its own access token for
 * the status poll, because after the database swap the browser's login
 * cookie and nonce no longer validate.
 */
final class Restore_Job {

    /** Running job with no sign of life for this long is presumed dead. */
    public const STALL_SECONDS = 900;

    /** A queued job the worker never picked up after this long runs inline. */
    public const START_GRACE_SECONDS = 25;

    /** Persist a heartbeat at most this often. */
    private const BEAT_INTERVAL = 5;

    /**
     * A running job silent this long with nobody holding its lock: the
     * host stopped the worker. Start a new one (it continues from the
     * cursor), and after AUTO_RESUMES the open browser tab runs the slices.
     */
    public const RESPAWN_SECONDS = 60;
    public const AUTO_RESUMES    = 2;

    /** Persist the cursor at most this often (forced commits always write). */
    private const CURSOR_INTERVAL = 2;

    /** Open lock handle while this request owns a job (flock, see claim()). */
    private static $lock_handle = null;

    /** True once this request's slice ended normally. */
    private static bool $slice_clean = true;

    private static int $last_cursor_save = 0;

    /** Job id running in THIS process, if any. */
    private static ?string $current = null;

    private static int $last_beat = 0;

    private static bool $hooks_added = false;

    /**
     * The restored site's own plugin list while a restore still writes files:
     * ['job' => id, 'plugins' => list]. See hold_plugins().
     */
    private const HELD = 'sitessaver_held_plugins';

    /** A finished restore the browser never asked about is let go after this long. */
    private const UNSEEN_SECONDS = 60;

    // ------------------------------------------------------------------
    // Storage
    // ------------------------------------------------------------------

    public static function dir(): string {
        return sitessaver_storage_root() . '/jobs';
    }

    /**
     * Job state is plain JSON data, never a .php file. The name carries the
     * job id, 16 random characters, so it cannot be guessed; the folder
     * also has the deny-all .htaccess, web.config and an empty index.html.
     * Deliberately NOT derived from an option or salt: the restore replaces
     * the database halfway through, and the file must still be found after.
     */
    private static function path(string $id): string {
        return self::dir() . '/restore-' . $id . '.json';
    }

    private static function lock_path(string $id): string {
        return self::dir() . '/restore-' . $id . '.lock';
    }

    public static function valid_id(string $id): bool {
        return (bool) preg_match('/^[a-z0-9]{16}\z/', $id);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $id): ?array {
        if (!self::valid_id($id)) {
            return null;
        }
        $path = self::path($id);
        clearstatcache(true, $path);
        if (!is_readable($path)) {
            return null;
        }
        $job = json_decode((string) file_get_contents($path), true);
        return is_array($job) ? $job : null;
    }

    /**
     * Atomic write (temp file + rename) so a poll never reads half a file.
     *
     * @param array<string, mixed> $job
     */
    private static function save(array $job): void {
        $dir = self::dir();
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        sitessaver_protect_directory($dir);

        $path = self::path((string) $job['id']);
        $tmp  = $path . '.' . wp_generate_password(8, false, false) . '.tmp';
        $json = wp_json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json) || !self::valid_id((string) $job['id']) || wp_is_stream($path) || !sitessaver_path_within((string) realpath(dirname($path)), (string) realpath(sitessaver_storage_root()))) {
            return;
        }
        if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
            // Atomic on POSIX. On Windows the rename fails while another
            // request (the status poll) has the file open; retry briefly,
            // then write in place. Never delete first: a delete that lands
            // while the file is open leaves NO job file behind.
            for ($try = 0; $try < 20; $try++) {
                if (@rename($tmp, $path)) {
                    return;
                }
                usleep(25000);
            }
            @file_put_contents($path, $json, LOCK_EX);
            @unlink($tmp);
        }
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $fn
     */
    private static function update(string $id, callable $fn): ?array {
        $job = self::get($id);
        if ($job === null) {
            return null;
        }
        $job = $fn($job);
        $job['updated'] = time();
        self::save($job);
        return $job;
    }

    // ------------------------------------------------------------------
    // Lifecycle
    // ------------------------------------------------------------------

    /**
     * Create a queued job.
     *
     * @param string $source_type 'file' (backup already in storage) or a
     *                            remote destination id ('gdrive', 'onedrive', ...).
     * @param string $source      Backup filename or the remote file id.
     * @return array{id: string, token: string, worker_key: string}
     */
    private static function download_label(Destination $remote): string {
        return $remote->id() === 'gdrive'
            ? __('Downloading from Google Drive...', 'sitessaver')
            : sprintf(
                /* translators: %s: provider name */
                __('Downloading from %s...', 'sitessaver'),
                $remote->label()
            );
    }

    public static function create(string $source_type, string $source): array {
        self::sweep();

        $remote     = $source_type !== 'file' ? Destinations::get($source_type) : null;
        $id         = strtolower(wp_generate_password(16, false, false));
        $token      = wp_generate_password(40, false, false);
        $worker_key = wp_generate_password(40, false, false);

        self::save([
            'id'          => $id,
            'token_hash'  => hash('sha256', $token),
            'worker_hash' => hash('sha256', $worker_key),
            'status'      => 'queued',
            'phase'       => $remote !== null ? 'download' : 'queued',
            'label'       => $remote !== null
                ? self::download_label($remote)
                : __('Preparing restore...', 'sitessaver'),
            'mode'        => null,
            'source_type' => $source_type,
            'source'      => $source,
            'blog_id'     => get_current_blog_id(),
            'user_id'     => get_current_user_id(),
            'created'     => time(),
            'updated'     => time(),
            'result'      => null,
            'error'       => null,
        ]);

        Log::info('restore_queued', 'Restore queued.', ['job' => $id, 'source_type' => $source_type, 'source' => $source]);

        return ['id' => $id, 'token' => $token, 'worker_key' => $worker_key];
    }

    /**
     * Fire the detached loopback worker. Non-blocking: returns in
     * milliseconds whatever the restore's length. False only when the
     * request could not even be sent; a silently-dropped loopback is caught
     * later by the client noticing the job never left `queued`.
     */
    public static function spawn(string $id, string $worker_key): bool {
        $response = wp_remote_post(Background::worker_url(), [
            'timeout'   => 0.01,
            'blocking'  => false,
            'sslverify' => sitessaver_loopback_sslverify(),
            'body'      => [
                'action' => 'sitessaver_restore_worker',
                'job'    => $id,
                'key'    => $worker_key,
            ],
        ]);

        if (is_wp_error($response)) {
            Log::warning('restore_spawn_failed', 'Could not start the background restore; the browser will run it instead.', [
                'job'    => $id,
                'error'  => $response->get_error_message(),
                'likely' => Environment::loopback_hint() ?: 'unknown',
            ]);
            return false;
        }
        return true;
    }

    public static function verify_token(array $job, string $token): bool {
        return $token !== '' && hash_equals((string) ($job['token_hash'] ?? ''), hash('sha256', $token));
    }

    public static function verify_worker_key(array $job, string $key): bool {
        return $key !== '' && !empty($job['worker_hash']) && hash_equals((string) $job['worker_hash'], hash('sha256', $key));
    }

    /**
     * Claim the job for this process. Exactly one caller wins: the
     * background worker and the in-browser fallback can both try, and the
     * restore must never run twice at once.
     */
    public static function claim(string $id): bool {
        // An OS file lock, held for the life of this request. The OS drops
        // it when the request ends in any way (finished, fatal error, or
        // the host killing PHP), so a dead worker can never wedge the job,
        // and a slow-but-alive one can never be raced by a second runner.
        $dir = self::dir();
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        // Built from the jobs folder and a checked job id: a local file.
        $local_lock_file = self::lock_path($id);
        if (!self::valid_id($id) || wp_is_stream($local_lock_file) || !sitessaver_path_within((string) realpath(dirname($local_lock_file)), (string) realpath(sitessaver_storage_root()))) {
            return false;
        }
        $h = @fopen($local_lock_file, 'c');
        if ($h === false) {
            return false;
        }
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            fclose($h);
            return false;
        }
        self::$lock_handle = $h;
        return true;
    }

    public static function release(): void {
        if (self::$lock_handle !== null) {
            flock(self::$lock_handle, LOCK_UN);
            fclose(self::$lock_handle);
            self::$lock_handle = null;
        }
    }

    /** Is some request working on this job right now? */
    public static function is_busy(string $id): bool {
        if (self::$lock_handle !== null && self::$current === $id) {
            return true;
        }
        $local_lock_file = self::lock_path($id);
        if (!self::valid_id($id) || wp_is_stream($local_lock_file) || !sitessaver_path_within((string) realpath(dirname($local_lock_file)), (string) realpath(sitessaver_storage_root()))) {
            return false;
        }
        $h = @fopen($local_lock_file, 'c');
        if ($h === false) {
            return false;
        }
        $free = flock($h, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($h, LOCK_UN);
        }
        fclose($h);
        return !$free;
    }

    /** The open browser tab runs this job's slices from now on. */
    public static function mark_browser_driven(string $id): void {
        self::update($id, static function (array $j): array {
            $j['driver'] = 'browser';
            return $j;
        });
    }

    /** Hand the next slice to a fresh background request (new single-use key). */
    public static function spawn_next(string $id): bool {
        $key = wp_generate_password(40, false, false);
        self::update($id, static function (array $j) use ($key): array {
            $j['worker_hash'] = hash('sha256', $key);
            return $j;
        });
        return self::spawn($id, $key);
    }

    /**
     * Save the restore position into the job file.
     *
     * @param array<string, mixed> $cursor
     */
    private static function save_cursor(string $id, array $cursor, bool $force): void {
        $now = time();
        if (!$force && $now - self::$last_cursor_save < self::CURSOR_INTERVAL) {
            return;
        }
        self::$last_cursor_save = $now;
        self::$last_beat        = $now;
        self::update($id, static function (array $j) use ($cursor): array {
            $j['cursor'] = $cursor;
            return $j;
        });
    }

    /**
     * Run ONE slice of the claimed job in this request.
     *
     * The restore is a chain of slices (see Import::restore_slice()): each
     * request works until its time budget is used, saves its place in the
     * job file, and (in a background worker) starts the next request. In
     * the browser fallback ('inline') the open tab asks for the next slice.
     *
     * @param string $mode 'background' or 'inline', recorded for diagnosis.
     */
    public static function run(string $id, string $mode): void {
        sitessaver_run_long_job(static function () use ($id, $mode): void {
            self::run_job($id, $mode);
        }, 900, true);
    }

    private static function run_job(string $id, string $mode): void {
        $job = self::get($id);
        if ($job === null || !in_array($job['status'] ?? '', ['queued', 'running', 'rolling_back'], true)) {
            return;
        }

        if (($job['status'] ?? '') === 'rolling_back') {
            Export::begin_slice($mode === 'background' ? Export::slice_budget(['slice' => (int) ($job['slice'] ?? 0)]) : Export::browser_budget());
            try {
                $done = self::finish_rollback($id);
            } finally {
                Export::end_slice();
                self::release();
            }
            if (!$done && $mode === 'background') {
                self::spawn_next($id);
            } else {
                self::update($id, static fn(array $j): array => $j); // heartbeat
            }
            return;
        }

        // Load every class the rest of this request may need NOW, while the
        // plugin's own files are known-good.
        foreach ([Log::class, Errors::class, Environment::class, Import::class, Database::class, Archive::class, Zip_Writer::class, Index::class, GDrive::class, Export::class] as $class) {
            class_exists($class);
        }

        self::$current          = $id;
        self::$last_beat        = time();
        self::$last_cursor_save = time();
        self::$slice_clean      = false;
        self::add_hooks();

        $budget = $mode === 'background'
            ? Export::slice_budget(['slice' => (int) ($job['slice'] ?? 0)])
            : Export::browser_budget();
        Export::begin_slice($budget);

        $first = ($job['status'] ?? '') === 'queued';
        self::update($id, static function (array $j) use ($mode): array {
            $j['status']      = 'running';
            $j['mode']        = $mode;
            $j['started']     = $j['started'] ?? time();
            $j['worker_hash'] = null; // single use
            $j['slices']      = (int) ($j['slices'] ?? 0) + 1;
            return $j;
        });

        if ($first) {
            Log::info('restore_started', 'Restore started.', ['job' => $id, 'mode' => $mode, 'source' => $job['source'] ?? '', 'slice_seconds' => $budget]);
        }

        // A fatal error skips the catch below. PHP's own time limit is not a
        // failure: everything up to the last saved position is kept, so the
        // next slice simply gets less time. Anything else is reported.
        register_shutdown_function(static function () use ($id, $mode, $budget): void {
            if (self::$slice_clean) {
                return;
            }
            $job = self::get($id);
            if ($job === null || ($job['status'] ?? '') !== 'running') {
                return;
            }
            $err = error_get_last();
            $fatal = $err && in_array($err['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
            if (!$fatal) {
                return; // ended without an error (killed/exit): the poll restarts it
            }
            $tech = sprintf('%s in %s:%d', $err['message'], $err['file'], $err['line']);
            if (stripos((string) $err['message'], 'Maximum execution time') !== false && (int) ($job['timeouts'] ?? 0) < 6) {
                self::update($id, static function (array $j) use ($budget): array {
                    $j['timeouts'] = (int) ($j['timeouts'] ?? 0) + 1;
                    $j['slice']    = max(5, intdiv($budget, 2));
                    return $j;
                });
                self::release();
                Log::warning('restore_slice_timeout', $tech . '; continuing with a shorter slice.', ['job' => $id]);
                if ($mode === 'background') {
                    self::spawn_next($id);
                }
                return;
            }
            self::fail($id, $tech, (string) ($job['phase'] ?? ''));
        });

        try {
            $cursor = is_array($job['cursor'] ?? null) ? $job['cursor'] : [];
            $file   = (string) ($cursor['file'] ?? $job['source'] ?? '');

            $source_type = (string) ($job['source_type'] ?? 'file');
            if ($source_type !== 'file' && empty($cursor['file'])) {
                $remote = Destinations::get($source_type);
                if ($remote === null) {
                    self::$slice_clean = true;
                    self::fail($id, 'Restore source "' . $source_type . '" is not available (addon deactivated?).', 'download', 'remote_download_failed');
                    return;
                }
                self::phase('download', self::download_label($remote));
                $dl = $remote->download((string) ($job['source'] ?? ''));
                if (empty($dl['success']) || empty($dl['file'])) {
                    $tech = (string) ($dl['message'] ?? $remote->label() . ' download failed.');
                    self::$slice_clean = true;
                    self::fail($id, $tech, 'download', $source_type === 'gdrive' ? 'gdrive_download_failed' : 'remote_download_failed');
                    return;
                }
                $file = (string) $dl['file'];
                $cursor['file'] = $file;
                self::save_cursor($id, $cursor, true);
            }

            $done = Import::restore_slice($cursor, $file, [Export::class, 'out_of_time'], static function (array $c, bool $force) use ($id, $file): void {
                $c['file'] = $file;
                self::save_cursor($id, $c, $force);
            });
            $cursor['file'] = $file;

            if ($done) {
                Database::drop_previous_tables((array) ($cursor['db'] ?? []));
                self::$slice_clean = true;
                // The finalize link carries a one-time token. It is built when
                // the status is read, never stored in the job file.
                self::complete($id, [
                    'message' => __('Site restored successfully. Please log in again.', 'sitessaver'),
                ]);
                return;
            }

            self::save_cursor($id, $cursor, true);
            self::$slice_clean = true;
            self::release();
            if ($mode === 'background') {
                self::spawn_next($id);
            }
        } catch (\Throwable $e) {
            self::$slice_clean = true;
            $now = self::get($id);
            self::fail($id, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), (string) ($now['phase'] ?? ''));
            $after = self::get($id);
            if (($after['status'] ?? '') === 'rolling_back' && $mode === 'background') {
                self::release();
                self::spawn_next($id);
            }
        } finally {
            self::$slice_clean = true;
            Export::end_slice();
            self::$current = null;
            self::release();
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function complete(string $id, array $result): void {
        $job = self::update($id, static function (array $j) use ($result): array {
            $j['status'] = 'completed';
            $j['phase']  = 'done';
            $j['label']  = __('Restore complete.', 'sitessaver');
            $j['result'] = $result;
            return $j;
        });

        Log::info('restore_completed', 'Restore completed.', [
            'job'      => $id,
            'mode'     => $job['mode'] ?? '',
            'duration' => isset($job['started']) ? time() - (int) $job['started'] . 's' : '',
        ]);
    }

    /**
     * Mark failed, log once, and store the plain-language payload.
     */
    public static function fail(string $id, string $technical, string $phase = '', ?string $code = null): void {
        $job = self::get($id);
        if ($job === null || in_array($job['status'] ?? '', ['failed', 'completed'], true)) {
            return;
        }
        if (($job['status'] ?? '') === 'rolling_back') {
            self::finish_rollback($id);
            return;
        }
        $files_touched = !empty($job['cursor']['fl']['rb']);

        // The restored database may already be switched in while the rest
        // of the restore stopped. Put the previous one back.
        $db = $job['cursor']['db'] ?? null;
        if (is_array($db) && !empty($db['stage'])) {
            if (Database::rollback_swap($db) && !empty($db['swapped'])) {
                $technical .= ' ' . __('The previous database was put back.', 'sitessaver');
                if ($files_touched) {
                    $technical .= ' ' . __('The files it had replaced were put back too.', 'sitessaver');
                }
                $code       = $code ?? 'restore_rolled_back';
            } elseif (empty($db['swapped']) && $phase === 'database') {
                // Staged and never switched in: the live site was not touched.
                $code = $code ?? (Errors::classify_restore($technical, 'manifest'));
            }
        }

        $code    = $code ?? Errors::classify_restore($technical, $phase);
        $payload = Errors::report($code, $technical, [
            'job'      => $id,
            'phase'    => $phase,
            'mode'     => $job['mode'] ?? '',
            'source'   => $job['source'] ?? '',
            'elapsed'  => isset($job['started']) ? time() - (int) $job['started'] . 's' : '',
            'memory'   => size_format(memory_get_peak_usage(true)),
            'php'      => PHP_VERSION,
            'server'   => isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '',
        ] + (class_exists(Environment::class) ? Environment::diagnostics() : []));

        // Put the replaced files back before reporting the failure, from
        // the rollback archives. On a slow host it continues in the next
        // request (status `rolling_back`).
        self::update($id, static function (array $j) use ($payload): array {
            $j['status'] = 'rolling_back';
            $j['phase']  = 'rollback';
            $j['label']  = __('Putting your previous site back...', 'sitessaver');
            $j['error']  = $payload;
            return $j;
        });
        self::finish_rollback($id);
    }

    /**
     * Continue putting files back; mark the job failed when done.
     */
    public static function finish_rollback(string $id): bool {
        $job = self::get($id);
        if ($job === null || ($job['status'] ?? '') !== 'rolling_back') {
            return true;
        }
        $cursor = is_array($job['cursor'] ?? null) ? $job['cursor'] : [];

        if (!empty($cursor['fl']['rb']) && !Import::rollback_files($cursor, [Export::class, 'out_of_time'])) {
            return false;
        }
        if (!empty($cursor['fl']['rb'])) {
            Log::warning('restore_files_rolled_back', 'The restore did not finish; the files it had replaced were put back.', ['job' => $id]);
        }

        self::update($id, static function (array $j): array {
            $j['status'] = 'failed';
            return $j;
        });

        $temp = $cursor['temp'] ?? '';
        if (is_string($temp) && $temp !== '') {
            sitessaver_cleanup_temp($temp);
            foreach ([$temp . '.plan', $temp . '.files', $temp . '.new'] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Progress reporting from inside the restore
    // ------------------------------------------------------------------

    /**
     * Record the phase the restore just entered. No-op outside a job.
     */
    public static function phase(string $phase, string $label): void {
        if (self::$current === null) {
            return;
        }
        self::$last_beat = time();
        self::update(self::$current, static function (array $j) use ($phase, $label): array {
            $j['phase'] = $phase;
            $j['label'] = $label;
            return $j;
        });
    }

    /**
     * Liveness ping from the long loops (extract, SQL replay, file copy).
     * Throttled; costs one small file write every few seconds.
     */
    public static function heartbeat(): void {
        if (self::$current === null) {
            return;
        }
        $now = time();
        if ($now - self::$last_beat < self::BEAT_INTERVAL) {
            return;
        }
        self::$last_beat = $now;
        self::update(self::$current, static fn(array $j): array => $j);
    }

    private static function add_hooks(): void {
        if (self::$hooks_added) {
            return;
        }
        self::$hooks_added = true;
        add_action('sitessaver_heartbeat', [self::class, 'heartbeat']);
        add_action('sitessaver_before_database_switch', [self::class, 'hold_plugins']);
        add_action('sitessaver_database_restored', [self::class, 'keep_plugin_active']);
    }

    /**
     * Keep the restored site's plugins switched off until its files are in.
     *
     * The restored database names the BACKUP's plugins as active, while
     * their files are still missing, half written, or made for another PHP
     * version. Every request loads active plugins first, so one of them
     * failing would answer the status poll AND the next slice with a 500:
     * the restore could neither continue nor be rolled back. So the list is
     * put aside and only SitesSaver stays active. release_plugins() puts it
     * back when the restore has ended.
     *
     * Runs on the staged options table just before the switch, so there is
     * no moment in which the full list is live. Twice is harmless.
     */
    public static function hold_plugins(string $table): void {
        global $wpdb;

        if (self::$current === null || !defined('SITESSAVER_FILE')) {
            return;
        }
        $table = str_replace('`', '', $table);
        $read  = static function (string $name) use ($wpdb, $table) {
            $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM `{$table}` WHERE option_name = %s", $name)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Own options table, backticks removed; identifiers cannot be bound with prepare() before WP 6.2.
            return $raw === null ? null : @unserialize((string) $raw, ['allowed_classes' => false]);
        };
        $held = $read(self::HELD);
        if (is_array($held) && ($held['job'] ?? '') === self::$current) {
            return;
        }
        $plugins = $read('active_plugins');
        $rows    = [
            self::HELD       => ['job' => self::$current, 'plugins' => is_array($plugins) ? array_values($plugins) : []],
            'active_plugins' => self::network_active() ? [] : [plugin_basename(SITESSAVER_FILE)],
        ];
        foreach ($rows as $name => $value) {
            // Not update_option(): this is the staged table, not the live one.
            $wpdb->delete($table, ['option_name' => $name]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
            $saved = $wpdb->insert($table, ['option_name' => $name, 'option_value' => serialize($value), 'autoload' => 'yes']); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- As above.
            if ($saved === false) {
                throw new \RuntimeException('Could not put the plugin list aside: ' . esc_html($wpdb->last_error));
            }
        }
    }

    /**
     * Runs on every request, before the theme loads. Costs nothing unless
     * SitesSaver is the only active plugin.
     */
    public static function guard(): void {
        if (count((array) get_option('active_plugins', [])) > 1) {
            return;
        }
        $held = get_option(self::HELD);
        if (!is_array($held)) {
            return;
        }

        $action = isset($_REQUEST['action']) && is_string($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only compared; the handlers check the job's own token.
        if (wp_doing_ajax() && in_array($action, ['sitessaver_restore_status', 'sitessaver_restore_run', 'sitessaver_restore_worker'], true)) {
            self::skip_theme();
            return;
        }

        $released = self::ended((string) ($held['job'] ?? '')) && self::release_plugins($held);

        // This request started without the site's plugins. Cron would drop
        // their events, and a visitor would see pages without what a
        // membership or security plugin normally hides.
        if (defined('WP_CLI') && WP_CLI) {
            return;
        }
        if (wp_doing_cron()) {
            exit;
        }
        if (!is_admin()) {
            self::skip_theme();
            // On init, because translations cannot be loaded earlier.
            add_action('init', static function () use ($released): void {
                nocache_headers();
                header('Retry-After: 30');
                header('Refresh: ' . ($released ? 1 : 15));
                wp_die(esc_html__('This site is being restored from a backup. Please try again in a moment.', 'sitessaver'), esc_html__('Restore in progress', 'sitessaver'), ['response' => 503]);
            }, PHP_INT_MIN);
        }
    }

    /**
     * The restored theme can be half written too. Requests that do not need
     * one are pointed at a folder without a functions.php.
     */
    private static function skip_theme(): void {
        add_filter('template_directory', [self::class, 'dir'], PHP_INT_MAX);
        add_filter('stylesheet_directory', [self::class, 'dir'], PHP_INT_MAX);
    }

    /** Network-active plugins load on every site without being on its own list. */
    private static function network_active(): bool {
        return is_multisite() && isset(((array) get_site_option('active_sitewide_plugins', []))[plugin_basename(SITESSAVER_FILE)]);
    }

    /** Is the restore that put the plugins aside over, and has the browser heard? */
    private static function ended(string $id): bool {
        $job = self::get($id);
        if ($job === null) {
            return true;
        }
        $silent = time() - (int) ($job['updated'] ?? 0);
        if (in_array($job['status'] ?? '', ['completed', 'failed'], true)) {
            return !empty($job['seen']) || $silent > self::UNSEEN_SECONDS;
        }
        return $silent > self::STALL_SECONDS && !self::is_busy($id);
    }

    /** @param array<string, mixed> $held */
    private static function release_plugins(array $held): bool {
        $plugins = array_values(array_filter((array) ($held['plugins'] ?? []), 'is_string'));
        // SitesSaver stays on the list so the restore can be finalised.
        $basename = plugin_basename(SITESSAVER_FILE);
        if (!in_array($basename, $plugins, true) && !self::network_active()) {
            $plugins[] = $basename;
        }
        update_option('active_plugins', $plugins);
        return delete_option(self::HELD);
    }

    /** The backup's own list is being set now; a leftover must not return later. */
    public static function forget_held(): void {
        delete_option(self::HELD);
    }

    /** The browser has the outcome: the plugins may come back. */
    public static function mark_seen(string $id): void {
        self::update($id, static function (array $j): array {
            $j['seen'] = true;
            return $j;
        });
    }

    /**
     * After the database swap, `active_plugins` must name the running copy,
     * or the status poll gets no answer. hold_plugins() has done that
     * already, except when the restore wrote straight into the live tables.
     */
    public static function keep_plugin_active(): void {
        if (self::$current === null || !defined('SITESSAVER_FILE')) {
            return;
        }
        global $wpdb;
        self::hold_plugins($wpdb->options);
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete('active_plugins', 'options');
        if (self::network_active()) {
            return;
        }
        $basename = plugin_basename(SITESSAVER_FILE);
        $active = (array) get_option('active_plugins', []);
        if (!in_array($basename, $active, true)) {
            // The list is the backup's own; SitesSaver stays on it so the
            // restore it is running can finish.
            $active[] = $basename;
            update_option('active_plugins', array_values($active));
        }
    }

    // ------------------------------------------------------------------
    // What the browser sees
    // ------------------------------------------------------------------

    /**
     * Public view of a job for the status poll. Detects stalls and workers
     * that never started, so the client never waits forever.
     *
     * @return array<string, mixed>
     */
    public static function public_view(array $job): array {
        $status = (string) ($job['status'] ?? '');
        $now    = time();

        $since  = $now - (int) ($job['updated'] ?? $now);
        $moving = $status === 'running' || $status === 'rolling_back';
        $busy   = $moving && self::is_busy((string) $job['id']);

        // Silent and nobody working on it: the host stopped the worker.
        if ($moving && !$busy && $since > self::RESPAWN_SECONDS && ($job['driver'] ?? '') !== 'browser') {
            if (($job['mode'] ?? '') === 'background' && (int) ($job['resumes'] ?? 0) < self::AUTO_RESUMES) {
                $job = self::update((string) $job['id'], static function (array $j): array {
                    $j['resumes'] = (int) ($j['resumes'] ?? 0) + 1;
                    $j['slice']   = max(5, intdiv(Export::slice_budget(['slice' => (int) ($j['slice'] ?? 0)]), 2));
                    return $j;
                }) ?? $job;
                Log::warning('restore_auto_resumed', sprintf('No progress for %ds during phase "%s"; started a new worker.', $since, (string) ($job['phase'] ?? '')), ['job' => $job['id']]);
                self::spawn_next((string) $job['id']);
            } else {
                $job = self::update((string) $job['id'], static function (array $j): array {
                    $j['driver'] = 'browser';
                    return $j;
                }) ?? $job;
                Log::warning('restore_browser_takeover', 'Background restore requests keep stopping on this host; the browser continues the restore. Keep this tab open until it finishes.', ['job' => $job['id'], 'likely' => Environment::loopback_hint() ?: 'unknown']);
            }
            $since = 0;
        }

        if ($status === 'running' && !$busy && $now - (int) ($job['updated'] ?? $now) > self::STALL_SECONDS) {
            self::fail(
                (string) $job['id'],
                sprintf('No progress for %ds during phase "%s". The server stopped the restore request.', $now - (int) $job['updated'], (string) ($job['phase'] ?? '')),
                (string) ($job['phase'] ?? ''),
                'restore_stalled'
            );
            $job    = self::get((string) $job['id']) ?? $job;
            $status = (string) ($job['status'] ?? '');
        }

        return [
            'status'          => $status,
            'phase'           => (string) ($job['phase'] ?? ''),
            'label'           => (string) ($job['label'] ?? ''),
            'mode'            => $job['mode'] ?? null,
            'seconds_since'   => $now - (int) ($job['updated'] ?? $now),
            'not_started'     => $status === 'queued' && $now - (int) ($job['created'] ?? $now) > self::START_GRACE_SECONDS,
            'drive'           => in_array($status, ['running', 'rolling_back'], true) && ($job['driver'] ?? '') === 'browser',
            'result'          => $status === 'completed' ? ((array) $job['result'] + ['finalize_url' => Import::build_finalize_redirect_url()]) : null,
            'error'           => $status === 'failed' ? $job['error'] : null,
        ];
    }

    /**
     * Drop job files older than a day. Cheap; runs when a job is created.
     */
    private static function sweep(): void {
        $dir = self::dir();
        if (!is_dir($dir)) {
            return;
        }
        $cutoff = time() - DAY_IN_SECONDS;
        $files = (array) glob($dir . '/restore-*.json');
        foreach ($files as $f) {
            if (!is_string($f) || @filemtime($f) >= $cutoff) {
                continue;
            }
            // An abandoned job may have left staged tables (never switched
            // in) or the previous tables (switched in, never finished).
            // A day later the switched-in state is the site; keep it.
            $id  = (string) preg_replace('/^restore-(.*)\.json$/', '$1', basename($f));
            $job = self::valid_id($id) ? self::get($id) : null;
            $db  = is_array($job['cursor']['db'] ?? null) ? $job['cursor']['db'] : [];
            if (!empty($db['stage'])) {
                Database::discard_staging($db);
                Database::drop_previous_tables($db);
            }
            @unlink($f);
            if (self::valid_id($id)) {
                @unlink(self::lock_path($id));
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace SitesSaver;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Joins local upload pieces inside the plugin's own temp folder with byte offsets and atomic renames; WP_Filesystem has no streaming or seek API.

/**
 * Storage for a backup that the browser uploads in pieces.
 *
 * Every piece is moved into its own file with wp_handle_upload(). Nothing
 * is appended while the upload runs, so a failed piece leaves no file and
 * the browser simply sends it again. Once all pieces are there, they are
 * joined into one archive here, checked, and moved into the backup folder.
 *
 * Paths are built only from sitessaver_temp_dir() and an upload id that
 * matches a strict pattern, and the folder is checked with realpath() to sit
 * directly inside the chunks folder.
 */
final class Chunk_Store {

    /** Upload ids the browser may use (admin.js makes 16 to 24 of these). */
    private const ID_PATTERN = '/^[a-z0-9]{8,32}\z/';

    /** Uploads that may be in progress at the same time. */
    public const MAX_ACTIVE = 20;

    /** Free space kept on top of the upload's size. */
    private const SPACE_MARGIN = 32 * 1024 * 1024;

    /** Pieces an upload may have (2 MB each in admin.js). */
    public const MAX_CHUNKS = 100000;

    /** A lock older than this belongs to a request that died. */
    private const LOCK_STALE = 90;

    private string $id;
    private string $dir;
    private bool $locked = false;

    private function __construct(string $id, string $dir) {
        $this->id  = $id;
        $this->dir = $dir;
    }

    /**
     * Is this a well-formed upload id? Only a string of 8 to 32 lowercase
     * letters and digits, nothing else (no spaces, line breaks or NUL).
     *
     * @param mixed $id
     */
    public static function valid_id($id): bool {
        return is_string($id) && preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * How many uploads are still unfinished. A finished upload keeps its
     * folder for a while (so a retried last piece gets the same answer)
     * and does not count.
     */
    public static function active_count(): int {
        $dirs = glob(self::root() . '/*', GLOB_ONLYDIR);
        $n    = 0;
        foreach (is_array($dirs) ? $dirs : [] as $dir) {
            $state_file = $dir . '/state.json';
            $state      = is_file($state_file) ? json_decode((string) file_get_contents($state_file), true) : null;
            if (!is_array($state) || empty($state['assembled_file'])) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Is there room for an upload of $size bytes? True when the free space
     * cannot be read.
     */
    public function has_room(int $size): bool {
        if (!function_exists('disk_free_space')) {
            return true;
        }
        $free = @disk_free_space($this->dir);
        return $free === false || $free >= $size + self::SPACE_MARGIN;
    }

    /** Folder that holds one folder per upload in progress. */
    public static function root(): string {
        return sitessaver_temp_dir() . '/chunks';
    }

    /**
     * The store for one upload, or null when the id is not valid or the
     * folder cannot be used safely.
     *
     * @param bool $create Create the folder when it is not there yet.
     */
    public static function open(string $id, bool $create = true): ?self {
        if (!self::valid_id($id)) {
            return null;
        }
        $root = self::root();
        // A filtered storage folder must be a plain local path.
        if (str_contains($root, '://')) {
            return null;
        }
        $dir = $root . '/' . $id;
        if (!is_dir($dir)) {
            if (!$create || self::active_count() >= self::MAX_ACTIVE || !wp_mkdir_p($dir)) {
                return null;
            }
        }
        // The half-uploaded archive lives here: no folder listing.
        sitessaver_protect_directory(sitessaver_temp_dir());
        sitessaver_protect_directory($root);

        $real_root = realpath($root);
        $real_dir  = realpath($dir);
        // The folder must sit directly in the chunks folder (no link out).
        if ($real_root === false || $real_dir === false || is_link($dir)
            || !sitessaver_path_within($real_dir, $real_root, false)
            || strtolower(basename($real_dir)) !== $id) {
            return null;
        }
        return new self($id, $real_dir);
    }

    /** The upload id. */
    public function id(): string {
        return $this->id;
    }

    /** The upload's folder (resolved). */
    public function dir(): string {
        return $this->dir;
    }

    // ------------------------------------------------------------------
    // Lock (one request at a time per upload)
    // ------------------------------------------------------------------

    /**
     * Take the upload's lock, waiting up to $wait seconds. A folder is the
     * lock because mkdir() is atomic; one left behind by a request that
     * died is taken over once it is LOCK_STALE seconds old (its time is
     * the moment it was made, and joining stops well before that).
     */
    public function lock(int $wait = 20): bool {
        $lock = $this->dir . '/lock';
        $end  = microtime(true) + $wait;
        do {
            if (@mkdir($lock)) {
                $this->locked = true;
                return true;
            }
            clearstatcache(true, $lock);
            $age = time() - (int) @filemtime($lock);
            if (is_dir($lock) && $age > self::LOCK_STALE) {
                @rmdir($lock);
                continue;
            }
            usleep(100000);
        } while (microtime(true) < $end);
        return false;
    }

    /** Release the lock. */
    public function unlock(): void {
        if ($this->locked) {
            @rmdir($this->dir . '/lock');
            $this->locked = false;
        }
    }

    // ------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------

    /**
     * Saved facts about the upload: filename, total, size, next (pieces
     * already joined), offset (bytes joined), assembled_file.
     *
     * @return array<string, mixed>
     */
    public function state(): array {
        $file = $this->dir . '/state.json';
        if (!is_file($file)) {
            return [];
        }
        $state = json_decode((string) file_get_contents($file), true);
        return is_array($state) ? $state : [];
    }

    /**
     * @param array<string, mixed> $state
     */
    private function save_state(array $state): void {
        $state['updated']  = time();
        $local_state_tmp   = $this->dir . '/state.json.tmp';
        $local_state_file  = $this->dir . '/state.json';
        if (wp_is_stream($local_state_tmp) || !sitessaver_path_within((string) realpath(dirname($local_state_tmp)), $this->dir)) {
            return;
        }
        if (file_put_contents($local_state_tmp, (string) wp_json_encode($state), LOCK_EX) !== false) {
            if (!@rename($local_state_tmp, $local_state_file)) {
                @unlink($local_state_tmp);
            }
        }
    }

    /** Path of piece $index. */
    private function chunk_path(int $index): string {
        return $this->dir . '/' . sprintf('chunk-%06d.bin', $index);
    }

    /**
     * How many pieces the server has in a row from the first one: the
     * pieces already joined plus the piece files that follow them.
     */
    public function received(): int {
        $state = $this->state();
        $n     = max(0, (int) ($state['next'] ?? 0));
        $total = (int) ($state['total'] ?? 0);
        while (($total < 1 || $n < $total) && $n < self::MAX_CHUNKS && is_file($this->chunk_path($n))) {
            $n++;
        }
        return $n;
    }

    /** Total pieces of this upload, 0 when not known yet. */
    public function total(): int {
        return (int) ($this->state()['total'] ?? 0);
    }

    /** Name of the finished backup in the backup folder, or ''. */
    public function assembled_file(): string {
        return (string) ($this->state()['assembled_file'] ?? '');
    }

    /** Every piece is there (the archive may still need joining). */
    public function complete(): bool {
        $total = $this->total();
        return $total > 0 && $this->received() >= $total;
    }

    // ------------------------------------------------------------------
    // Pieces
    // ------------------------------------------------------------------

    /**
     * Record the upload's facts on its first piece.
     *
     * @param int $size Size of the whole file as the browser reports it, 0 when unknown.
     */
    public function begin(string $filename, int $total, int $size): void {
        $state = $this->state();
        if (!empty($state['total'])) {
            return;
        }
        $this->save_state([
            'filename' => $filename,
            'total'    => $total,
            'size'     => max(0, $size),
            'next'     => 0,
            'offset'   => 0,
        ]);
    }

    /**
     * Move one uploaded piece into place.
     *
     * The piece is moved to a temporary name first and renamed once its
     * size is right, so a piece file is either whole or not there.
     *
     * @param string $tmp_name PHP's temp file of the upload (is_uploaded_file() checked by the caller and here).
     * @param int    $size     Size PHP reported for it.
     */
    public function put(int $index, string $tmp_name, int $size): bool {
        if ($index < 0 || $index >= self::MAX_CHUNKS || !is_uploaded_file($tmp_name)) {
            return false;
        }
        $final = $this->chunk_path($index);
        $name  = basename($final) . '.' . wp_generate_password(8, false, false) . '.tmp';
        $temp  = $this->dir . '/' . $name;

        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        // wp_handle_upload() moves the file into wp_upload_dir()['path'];
        // point that at this upload's folder for this one call.
        $dir    = $this->dir;
        $to_dir = static function (array $uploads) use ($dir): array {
            $uploads['path']   = $dir;
            $uploads['subdir'] = '';
            $uploads['error']  = false;
            return $uploads;
        };
        add_filter('upload_dir', $to_dir, PHP_INT_MAX);
        try {
            $file  = [
                'name'     => $name,
                'type'     => 'application/octet-stream',
                'tmp_name' => $tmp_name,
                'error'    => UPLOAD_ERR_OK,
                'size'     => $size,
            ];
            $moved = wp_handle_upload(
                $file,
                [
                    'test_form'                => false,
                    'test_type'                => false,
                    'unique_filename_callback' => static fn(): string => $name,
                ]
            );
        } finally {
            remove_filter('upload_dir', $to_dir, PHP_INT_MAX);
        }
        $where = is_array($moved) && empty($moved['error']) ? realpath((string) ($moved['file'] ?? '')) : false;
        if ($where === false || !sitessaver_path_within($where, $this->dir, false) || basename($where) !== $name) {
            if ($where !== false && sitessaver_path_within($where, $this->dir, false)) {
                @unlink($where);
            }
            @unlink($temp);
            return false;
        }
        clearstatcache(true, $temp);
        if (wp_is_stream($final) || !sitessaver_path_within((string) realpath(dirname($final)), $this->dir)) {
            @unlink($temp);
            return false;
        }
        if ((int) @filesize($temp) !== $size || !@rename($temp, $final)) {
            @unlink($temp);
            return false;
        }
        // Rewriting the state keeps a slow upload from being swept as stale.
        $this->save_state($this->state());
        return true;
    }

    // ------------------------------------------------------------------
    // Joining
    // ------------------------------------------------------------------

    /**
     * Join the pieces into one archive, check it, and move it into the
     * backup folder under a fresh unique name.
     *
     * Work stops at $deadline (unix time) and carries on in the next call:
     * the pieces already joined are recorded (next, offset), so a call that
     * is cut off only redoes the piece it was on.
     *
     * @param string|null $error Set when it fails: 'not_zip', 'size' or a short reason.
     * @return string 'done' | 'pending' | 'failed'
     */
    public function assemble(int $deadline, ?string &$error = null): string {
        $state = $this->state();
        if (!empty($state['assembled_file'])) {
            return 'done';
        }
        $total = (int) ($state['total'] ?? 0);
        if ($total < 1 || $this->received() < $total) {
            $error = 'pieces missing';
            return 'failed';
        }

        $next   = (int) ($state['next'] ?? 0);
        $offset = (int) ($state['offset'] ?? 0);
        // Built only from this upload's resolved folder: a local file.
        $local_part_file = $this->dir . '/upload.part';

        // The first piece must start like a ZIP: PK\x03\x04 = local file
        // header, PK\x05\x06 = empty archive.
        if ($next === 0) {
            $local_first_piece = $this->chunk_path(0);
            if (wp_is_stream($local_first_piece) || !sitessaver_path_within((string) realpath(dirname($local_first_piece)), $this->dir)) {
                $error = 'not a local file';
                return 'failed';
            }
            $head = (string) @file_get_contents($local_first_piece, false, null, 0, 4);
            if ($head !== "PK\x03\x04" && $head !== "PK\x05\x06") {
                $error = 'not_zip';
                return 'failed';
            }
        }

        if ($next < $total) {
            // 'c' creates the file without emptying it: pieces already
            // joined stay, and writing starts at the recorded offset, over
            // whatever a cut-off call left after it.
            if (wp_is_stream($local_part_file) || !sitessaver_path_within((string) realpath(dirname($local_part_file)), $this->dir)) {
                $error = 'not a local file';
                return 'failed';
            }
            $out = @fopen($local_part_file, 'cb');
            if ($out === false || fseek($out, $offset) !== 0) {
                if ($out) {
                    fclose($out);
                }
                $error = 'cannot open the archive being joined';
                return 'failed';
            }
            try {
                while ($next < $total) {
                    $local_piece_file = $this->chunk_path($next);
                    if (wp_is_stream($local_piece_file) || !sitessaver_path_within((string) realpath(dirname($local_piece_file)), $this->dir)) {
                        $error = 'not a local file';
                        return 'failed';
                    }
                    $want = (int) @filesize($local_piece_file);
                    $in   = @fopen($local_piece_file, 'rb');
                    try {
                        $wrote = $in ? stream_copy_to_stream($in, $out) : false;
                    } finally {
                        if ($in) {
                            fclose($in);
                        }
                    }
                    if ($wrote === false || (int) $wrote !== $want) {
                        $error = sprintf('joining piece %d wrote %s of %d bytes', $next, $wrote === false ? 'false' : (string) (int) $wrote, $want);
                        return 'failed';
                    }
                    fflush($out);
                    $offset += $want;
                    $next++;
                    $state['next']   = $next;
                    $state['offset'] = $offset;
                    $this->save_state($state);
                    @unlink($local_piece_file);
                    if ($next < $total && time() >= $deadline) {
                        return 'pending';
                    }
                }
            } finally {
                fclose($out);
            }
        }

        clearstatcache(true, $local_part_file);
        $actual   = is_file($local_part_file) ? (int) filesize($local_part_file) : -1;
        $expected = (int) ($state['size'] ?? 0);
        if ($actual !== $offset || ($expected > 0 && $actual !== $expected)) {
            $error = sprintf('size: joined %d bytes, expected %d', $actual, $expected > 0 ? $expected : $offset);
            return 'failed';
        }

        $local_backup_file = sitessaver_storage_dir() . '/' . sitessaver_unique_stored_name((string) ($state['filename'] ?? 'backup.zip'));
        if (wp_is_stream($local_backup_file) || !sitessaver_path_within((string) realpath(dirname($local_backup_file)), (string) realpath(sitessaver_storage_root()))) {
            $error = 'the backup folder is not a local folder';
            return 'failed';
        }
        if (!@rename($local_part_file, $local_backup_file)) {
            $error = 'could not move the upload into the backup folder';
            return 'failed';
        }

        $state['assembled_file'] = basename($local_backup_file);
        $state['bytes']          = $actual;
        $this->save_state($state);
        return 'done';
    }

    /** Remove the upload's folder and everything in it. */
    public function discard(): void {
        $this->locked = false;
        sitessaver_remove_scoped_temp(sitessaver_temp_dir(), $this->dir);
    }
}

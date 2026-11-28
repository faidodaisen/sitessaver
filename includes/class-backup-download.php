<?php

declare(strict_types=1);

namespace SitesSaver;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams a local multi-GB backup from the plugin's own backup folder with byte offsets (HTTP Range); WP_Filesystem has no streaming or seek API.

/**
 * Sends a stored backup to the browser.
 *
 * Only files that sitessaver_resolve_backup_path() accepts are sent: a .zip
 * that resolves (realpath) inside this site's backup folder. The file is
 * read in small pieces so a large backup never fills PHP's memory, and HTTP
 * Range requests are honoured so a browser can resume a broken download.
 */
final class Backup_Download {

    /**
     * Send the backup named $file and end the request. Stops with a
     * wp_die() message when there is no such backup.
     *
     * @param string $file Backup file name (already passed through sanitize_file_name()).
     */
    public static function send(string $file): void {
        // A .zip whose realpath is inside this site's backup folder, or null.
        $local_backup_file = sitessaver_resolve_backup_path($file);
        if ($local_backup_file === null) {
            wp_die(esc_html__('Backup not found.', 'sitessaver'), '', ['response' => 404]);
        }
        $path = $local_backup_file;

        $size  = (int) filesize($path);
        $start = 0;
        $end   = $size - 1;
        $range = isset($_SERVER['HTTP_RANGE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_RANGE'])) : '';

        if ($range !== '') {
            // "bytes=start-end", "bytes=start-" or the last N bytes "bytes=-N".
            if (!preg_match('/^bytes=(\d*)-(\d*)\z/', $range, $m) || ($m[1] === '' && $m[2] === '')) {
                self::not_satisfiable($size);
            }
            if ($m[1] === '') {
                $suffix = (int) $m[2];
                if ($suffix <= 0 || $size === 0) {
                    self::not_satisfiable($size);
                }
                $start = max(0, $size - $suffix);
                $end   = $size - 1;
            } else {
                $start = (int) $m[1];
                $end   = $m[2] !== '' ? min((int) $m[2], $size - 1) : $size - 1;
            }
            if ($start > $end || $start >= $size) {
                self::not_satisfiable($size);
            }
        }

        $dir = realpath(sitessaver_storage_dir());
        if (wp_is_stream($path) || $dir === false || !sitessaver_path_within((string) realpath(dirname($path)), $dir)) {
            wp_die(esc_html__('Backup not found.', 'sitessaver'), '', ['response' => 404]);
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            wp_die(esc_html__('Cannot read backup file.', 'sitessaver'));
        }
        if ($start > 0) {
            fseek($handle, $start);
        }

        $length = $end - $start + 1;

        // Clear all output buffers to prevent memory bloat.
        while (ob_get_level()) {
            ob_end_clean();
        }

        if ($range !== '') {
            header('HTTP/1.1 206 Partial Content');
            header("Content-Range: bytes {$start}-{$end}/{$size}");
        }
        header('Content-Type: application/octet-stream');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . $length);
        header('Content-Transfer-Encoding: binary');
        header('Accept-Ranges: bytes');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');

        // A large file can take a while; the higher limit lasts only for
        // the streaming loop.
        sitessaver_run_long_job(static function () use ($handle, $length): void {
            $remaining = $length;
            while ($remaining > 0 && !feof($handle)) {
                if (connection_aborted()) {
                    break;
                }
                $buffer = fread($handle, min(8192, $remaining));
                if ($buffer === false || $buffer === '') {
                    break;
                }
                echo $buffer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw bytes of a backup ZIP sent as an application/octet-stream download, not HTML.
                flush();
                $remaining -= strlen($buffer);
            }
        }, 3600);

        fclose($handle);
        exit;
    }

    /**
     * Send text as a plain-text file download and end the request.
     */
    public static function send_text(string $filename, string $text): void {
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($filename) . '"');
        echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A text/plain file download (Content-Type set above), not HTML.
        exit;
    }

    /** Answer 416 for a Range the file cannot satisfy. */
    private static function not_satisfiable(int $size): void {
        header('HTTP/1.1 416 Range Not Satisfiable');
        header("Content-Range: bytes */{$size}");
        exit;
    }
}

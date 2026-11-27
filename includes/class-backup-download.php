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
        $path = sitessaver_resolve_backup_path($file);
        if ($path === null) {
            wp_die(esc_html__('Backup not found.', 'sitessaver'));
        }

        $size  = (int) filesize($path);
        $start = 0;
        $end   = $size - 1;
        $range = isset($_SERVER['HTTP_RANGE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_RANGE'])) : '';

        if ($range !== '') {
            // "bytes=start-end" or "bytes=start-".
            if (!preg_match('/^bytes=(\d+)-(\d*)$/', $range, $m)) {
                self::not_satisfiable($size);
            }
            $start = (int) $m[1];
            $end   = $m[2] !== '' ? (int) $m[2] : $size - 1;
            if ($start > $end || $start >= $size || $end >= $size) {
                self::not_satisfiable($size);
            }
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

    /** Answer 416 for a Range the file cannot satisfy. */
    private static function not_satisfiable(int $size): void {
        header('HTTP/1.1 416 Range Not Satisfiable');
        header("Content-Range: bytes */{$size}");
        exit;
    }
}

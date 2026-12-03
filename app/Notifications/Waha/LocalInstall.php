<?php

namespace App\Notifications\Waha;

/**
 * A WAHA that `sudo ispgrid waha install` put on this server: it listens on 127.0.0.1 and keeps its data on a
 * fixed 3 GB volume, whose use the panel shows and alerts on.
 */
final class LocalInstall
{
    public const DATA_DIR = '/var/lib/ispgrid-waha';

    /** Above this share of the volume the panel shows the disk line in amber and alerts once. */
    public const DISK_WARN = 0.8;

    public static function isLocal(string $baseUrl): bool
    {
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        return in_array(trim($host, '[]'), ['127.0.0.1', 'localhost', '::1'], true);
    }

    /**
     * Bytes used and the volume's size, or null when there is no WAHA volume here.
     *
     * @return ?array{used: int, total: int}
     */
    public static function disk(string $path = self::DATA_DIR): ?array
    {
        if (! is_dir($path)) {
            return null;
        }

        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            return null;
        }

        return ['used' => (int) ($total - $free), 'total' => (int) $total];
    }

    /**
     * @param  array{used: int, total: int}  $disk
     */
    public static function isNearlyFull(array $disk): bool
    {
        return $disk['used'] / $disk['total'] > self::DISK_WARN;
    }
}

<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Wartungsmodus während eines Updates (Entwurf 15, 10.10 A4): Merker-Datei mit Zeitstempel, nach 10 Minuten erloschen.
 * Gesperrt werden nur schreibende Admin-Aufrufe (außer der Update-Seite selbst); Besucherseite und /health bleiben offen.
 */
final class Maintenance
{
    public const TTL = 600;
    public const FILE = 'maintenance.json';

    public static function file(string $dataDir): string
    {
        return rtrim($dataDir, '/') . '/update/' . self::FILE;
    }

    public static function on(string $dataDir, int $now): void
    {
        $f = self::file($dataDir);
        if (!is_dir(dirname($f))) {
            return;
        }
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode(['at' => $now]), LOCK_EX) !== false) {
            @chmod($tmp, 0600);
            @rename($tmp, $f);
        }
    }

    public static function off(string $dataDir): void
    {
        @unlink(self::file($dataDir));
    }

    public static function active(string $dataDir, int $now): bool
    {
        $j = json_decode((string) @file_get_contents(self::file($dataDir)), true);
        $at = is_array($j) && is_int($j['at'] ?? null) ? $j['at'] : null;
        return $at !== null && $now - $at >= 0 && $now - $at < self::TTL;
    }

    /** Soll diese Anfrage mit 503 abgewiesen werden? */
    public static function blocks(string $method, string $path): bool
    {
        if (in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }
        if ($path !== '/admin' && !str_starts_with($path, '/admin/')) {
            return false;
        }
        return !($path === '/admin/update' || str_starts_with($path, '/admin/update/'));
    }
}

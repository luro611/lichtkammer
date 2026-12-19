<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Vertrauenskern (Entscheidung von Lutz, 19.12.2026, Bericht 54 F3, Option A): Die Dateien, die über Vertrauen und Selbstheilung
 * der Updates entscheiden. Ändert ein Paket eine davon (oder fügt eine hinzu oder nimmt eine weg), muss zusätzlich der
 * Wurzelschlüssel das Manifest signiert haben. Sonst genügte der Diebstahl des Release-Schlüssels, um den Prüfer selbst auszutauschen.
 */
final class TrustCore
{
    public const UPDATE_DIR = 'app/src/Update/';
    public const EXTRA = ['app/bootstrap.php', 'public/index.php'];

    public static function isCore(string $path): bool
    {
        return str_starts_with($path, self::UPDATE_DIR) || in_array($path, self::EXTRA, true);
    }

    /**
     * SHA-256 der installierten Kerndateien (Pfad im Paket => Hash).
     * @param string $indexPhp Pfad der installierten public/index.php
     * @return array<string,string>
     */
    public static function installed(string $appDir, string $indexPhp): array
    {
        $out = [];
        $dir = rtrim($appDir, '/') . '/src/Update';
        if (is_dir($dir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                /** @var \SplFileInfo $f */
                if ($f->isFile() && !$f->isLink()) {
                    $h = @hash_file('sha256', $f->getPathname());
                    if ($h !== false) {
                        $out[self::UPDATE_DIR . substr($f->getPathname(), strlen($dir) + 1)] = $h;
                    }
                }
            }
        }
        foreach ([['app/bootstrap.php', rtrim($appDir, '/') . '/bootstrap.php'], ['public/index.php', $indexPhp]] as [$rel, $file]) {
            $h = is_file($file) && !is_link($file) ? @hash_file('sha256', $file) : false;
            if ($h !== false) {
                $out[$rel] = $h;
            }
        }
        return $out;
    }

    /**
     * Braucht das Paket die Wurzelsignatur? Ja, wenn die Schlüsselliste anders ist (unbekannter Stand zählt als anders) oder
     * sich irgendeine Kerndatei unterscheidet. $installed === null: nur die Schlüsselliste prüfen (nur Tests).
     *
     * @param array<string,string>|null $installed
     */
    public static function needsRoot(Manifest $m, ?string $installedKeyFile, ?array $installed): bool
    {
        $key = $m->files['app/src/Update/PublicKey.php'] ?? null;
        if ($key === null || $installedKeyFile === null || !hash_equals($installedKeyFile, $key['sha256'])) {
            return true;
        }
        if ($installed === null) {
            return false;
        }
        $new = [];
        foreach ($m->files as $p => $f) {
            if (self::isCore($p)) {
                $new[$p] = $f['sha256'];
            }
        }
        if (array_diff_key($new, $installed) !== [] || array_diff_key($installed, $new) !== []) {
            return true;
        }
        foreach ($new as $p => $h) {
            if (!isset($installed[$p]) || !hash_equals($installed[$p], $h)) {
                return true;
            }
        }
        return false;
    }
}

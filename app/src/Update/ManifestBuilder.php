<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/** Erzeugt MANIFEST.json für einen fertig zusammengestellten Paketordner (Aufruf aus tools/release-zip.sh, nur beim Release). */
final class ManifestBuilder
{
    /**
     * @param array{key_id:string,min_from:string,revoke_below:string,min_php:string,extensions:list<string>,requires_env:list<string>,backward_compatible_db:bool} $conf
     * @return string Bytes für MANIFEST.json
     */
    public static function build(string $dir, array $conf, int $schemaVersion, string $createdAt): string
    {
        $dir = rtrim($dir, '/');
        $version = trim((string) file_get_contents($dir . '/VERSION'));
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isLink() || !$f->isFile()) {
                throw new \RuntimeException('Sondertyp im Paketordner: ' . $f->getPathname());
            }
            $rel = substr($f->getPathname(), strlen($dir) + 1);
            if (in_array($rel, PackagePolicy::SIGNATURE_FILES, true)) {
                continue;
            }
            PackagePolicy::classify($rel); // dieselben Regeln wie beim Prüfen: nichts Unzulässiges ins Paket
            $files[$rel] = ['size' => (int) $f->getSize(), 'sha256' => hash_file('sha256', $f->getPathname())];
        }
        return Manifest::encode($conf + [
            'format' => Manifest::FORMAT,
            'app_version' => $version,
            'schema_version' => $schemaVersion,
            'created_at' => $createdAt,
        ], $files);
    }
}

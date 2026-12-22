<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

use ZipArchive;

/**
 * Prüft ein Update-Paket (Zip), ohne etwas zu installieren und ohne irgendwo zu schreiben (Entwurf 15, 10.10).
 *
 * Reihenfolge, die nicht geändert werden darf (Prüfung 33, Fable-Punkt 1):
 *   1. Nur die Namensliste des Zips ansehen, genau MANIFEST.json (≤ 256 KB) und MANIFEST.sig (64 Byte) lesen.
 *   2. Signatur über die genauen Bytes prüfen (feste Schlüsselliste), erst danach das JSON lesen.
 *   3. Versionsregeln, PHP, Erweiterungen, Einstellungen, Schemastand.
 *   4. Ändert das Paket die Schlüsselliste oder den Vertrauenskern (TrustCore), muss zusätzlich die Wurzelsignatur stimmen.
 *   5. Jede Zip-Eintragsprüfung (Namen, Typen, Größen), dann jede Datei als Strom lesen: Bytes selbst zählen,
 *      SHA-256 gegen das Manifest, bei PHP-Dateien Syntaxprüfung mit token_get_all.
 * Gelesen wird nie mit extractTo, Dateirechte stammen nie aus dem Zip.
 */
final class PackageChecker
{
    public const MAX_ZIP_BYTES = 67108864;     // 64 MB
    public const MAX_ENTRIES = 3100;
    public const MAX_TOTAL_BYTES = 41943040;   // 40 MB entpackt
    public const MAX_PHP_BYTES = 2097152;      // PHP-Dateien werden für die Syntaxprüfung im Speicher gehalten
    public const MAX_RATIO = 250;              // gemeldete Größe / gepackte Größe, ab 1 MB

    /**
     * @param array<string,string> $releaseKeys key_id => öffentlicher Schlüssel (Standard: PublicKey::release())
     * @param array<string,string> $rootKeys    key_id => öffentlicher Schlüssel (Standard: PublicKey::root())
     */
    public function __construct(private readonly array $releaseKeys, private readonly array $rootKeys)
    {
    }

    public static function standard(): self
    {
        return new self(PublicKey::release(), PublicKey::root());
    }

    /** @throws PackageRejected */
    public function check(string $zipPath, Context $ctx): CheckResult
    {
        if (!extension_loaded('zip') || !extension_loaded('sodium')) {
            throw new PackageRejected('erweiterung_fehlt', 'zip/sodium');
        }
        if (!is_file($zipPath) || is_link($zipPath) || ($size = filesize($zipPath)) === false || $size < 22 || $size > self::MAX_ZIP_BYTES) {
            throw new PackageRejected('zip_unlesbar', 'Datei');
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new PackageRejected('zip_unlesbar', 'öffnen');
        }
        try {
            return $this->run($zip, $ctx);
        } finally {
            $zip->close();
        }
    }

    private function run(ZipArchive $zip, Context $ctx): CheckResult
    {
        $n = $zip->numFiles;
        if ($n < 3 || $n > self::MAX_ENTRIES) {
            throw new PackageRejected('zu_viele_eintraege', (string) $n);
        }
        // 1. Namensliste (nur Metadaten) und die zwei Signaturdateien
        $names = [];
        for ($i = 0; $i < $n; $i++) {
            $nm = $zip->getNameIndex($i, ZipArchive::FL_UNCHANGED);
            if ($nm === false) {
                throw new PackageRejected('zip_unlesbar', 'Name');
            }
            $names[$i] = $nm;
        }
        $root = $this->rootOf($names);
        $count = array_count_values($names);
        foreach (['MANIFEST.json', 'MANIFEST.sig'] as $m) {
            if (!isset($count[$root . '/' . $m])) {
                throw new PackageRejected($m === 'MANIFEST.json' ? 'manifest_fehlt' : 'signatur_fehlt', $m);
            }
            if ($count[$root . '/' . $m] !== 1) {
                throw new PackageRejected('name_doppelt', $m);
            }
        }
        $manifestBytes = $this->readSmall($zip, $root . '/MANIFEST.json', Manifest::MAX_BYTES, 'manifest_zu_gross');
        $sig = $this->readSmall($zip, $root . '/MANIFEST.sig', Signature::SIG_BYTES, 'signatur_ungueltig');
        // 2. Signatur vor dem JSON
        $signedBy = Signature::verifyAny(Signature::PREFIX_RELEASE, $manifestBytes, $sig, $this->releaseKeys);
        if ($signedBy === null) {
            throw new PackageRejected('signatur_ungueltig', 'Release-Schlüssel');
        }
        $m = Manifest::parse($manifestBytes);
        if ($m->keyId !== $signedBy) {
            throw new PackageRejected('signatur_ungueltig', 'key_id');
        }
        // 3. Regeln (Versionen, PHP, Einstellungen: verständliche Gründe vor der Wurzelsignatur)
        $this->checkRules($m, $ctx);
        // 4. Schlüsselliste oder Vertrauenskern (TrustCore) geändert? Dann Wurzelsignatur. Unbekannter Stand zählt als geändert (fail closed).
        $rootSigned = false;
        if (TrustCore::needsRoot($m, $ctx->keyFileSha256, $ctx->coreHashes)) {
            if (!isset($count[$root . '/MANIFEST.root.sig'])) {
                throw new PackageRejected('root_signatur_fehlt', 'Schlüsselliste ändert sich');
            }
            $rsig = $this->readSmall($zip, $root . '/MANIFEST.root.sig', Signature::SIG_BYTES, 'root_signatur_ungueltig');
            if (Signature::verifyAny(Signature::PREFIX_ROOT, $manifestBytes, $rsig, $this->rootKeys) === null) {
                throw new PackageRejected('root_signatur_ungueltig', 'Wurzelschlüssel');
            }
            $rootSigned = true;
        }
        // 5. Einträge und Dateien
        [$install, $info, $changelog, $total] = $this->checkEntries($zip, $names, $root, $m);
        return new CheckResult($m, $signedBy, $rootSigned, $install, $info, $changelog, $total);
    }

    /** @param array<int,string> $names @return string Name des einzigen Wurzelordners */
    private function rootOf(array $names): string
    {
        $root = null;
        foreach ($names as $nm) {
            $p = strpos($nm, '/');
            if ($p === false || $p === 0) {
                throw new PackageRejected('wurzel_fehlt', 'Eintrag ohne Ordner');
            }
            $r = substr($nm, 0, $p);
            if ($root === null) {
                $root = $r;
            } elseif ($r !== $root) {
                throw new PackageRejected('wurzel_fehlt', 'mehr als ein Wurzelordner');
            }
        }
        if ($root === null || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,60}$/D', $root) !== 1) {
            throw new PackageRejected('wurzel_fehlt', 'Name');
        }
        return $root;
    }

    /** Nur für tools/release-sign.php beim ersten Release (Version = min_from): lässt die Versionsregeln aus, prüft alles andere. */
    public bool $skipVersionRules = false;

    private function checkVersions(Manifest $m, Context $ctx): void
    {
        $new = $m->appVersion;
        if (!Version::valid($ctx->installedVersion) || !Version::valid($ctx->maxVersionSeen) || !Version::valid($ctx->revokeBelow)) {
            throw new PackageRejected('version_unbekannt', 'installierter Stand');
        }
        if (Version::compare($new, $ctx->installedVersion) <= 0) {
            throw new PackageRejected('version_nicht_neuer', 'nur aufwärts');
        }
        if (Version::compare($new, $ctx->maxVersionSeen) < 0) {
            throw new PackageRejected('version_herabstufung', 'unter höchster gesehener Version');
        }
        if (Version::compare($new, $ctx->revokeBelow) < 0) {
            throw new PackageRejected('version_gesperrt', 'unter revoke_below');
        }
        if (Version::compare($ctx->installedVersion, $m->minFrom) < 0) {
            throw new PackageRejected('version_zwischenschritt', 'min_from ' . $m->minFrom);
        }
    }

    private function checkRules(Manifest $m, Context $ctx): void
    {
        $new = $m->appVersion;
        if (!$this->skipVersionRules) {
            $this->checkVersions($m, $ctx);
        }
        if (Version::compare($m->revokeBelow, $new) > 0) {
            throw new PackageRejected('manifest_ungueltig', 'revoke_below über der eigenen Version');
        }
        if (version_compare($ctx->phpVersion, $m->minPhp, '<')) {
            throw new PackageRejected('php_version', 'mindestens ' . $m->minPhp);
        }
        foreach ($m->extensions as $e) {
            if (!in_array($e, $ctx->extensions, true)) {
                throw new PackageRejected('erweiterung_fehlt', $e);
            }
        }
        foreach ($m->requiresEnv as $k) {
            if (!in_array($k, $ctx->envKeys, true)) {
                throw new PackageRejected('env_fehlt', $k);
            }
        }
        if ($m->schemaVersion < $ctx->dbSchemaVersion) {
            throw new PackageRejected('schema_zu_alt', 'Datenbank ist neuer als das Paket');
        }
    }

    /**
     * @param array<int,string> $names
     * @return array{0:list<string>,1:list<string>,2:string,3:int}
     */
    private function checkEntries(ZipArchive $zip, array $names, string $root, Manifest $m): array
    {
        $seen = [];      // klein geschriebener Name => true (Doppelte, auch nach Groß/Klein)
        $fileIdx = [];   // Pfad => Index
        $declared = 0;
        foreach ($names as $i => $full) {
            $rel = substr($full, strlen($root) + 1);
            $isDir = str_ends_with($rel, '/');
            $key = strtolower(rtrim($rel, '/'));
            if (isset($seen[$key])) {
                throw new PackageRejected('name_doppelt', PackagePolicy::safe($rel));
            }
            $seen[$key] = true;
            if ($rel === '') { // der Wurzelordner selbst
                continue;
            }
            PackagePolicy::checkName(rtrim($rel, '/'));
            $st = $zip->statIndex($i, ZipArchive::FL_UNCHANGED);
            if ($st === false) {
                throw new PackageRejected('zip_unlesbar', 'Eintrag');
            }
            if (($st['encryption_method'] ?? 0) !== 0) {
                throw new PackageRejected('verschluesselt', PackagePolicy::safe($rel));
            }
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr, ZipArchive::FL_UNCHANGED) && $opsys === ZipArchive::OPSYS_UNIX) {
                $type = ($attr >> 16) & 0170000;
                $okType = $isDir ? ($type === 0040000 || $type === 0) : ($type === 0100000 || $type === 0);
                if (!$okType) {
                    throw new PackageRejected('sondertyp', PackagePolicy::safe($rel));
                }
            }
            if ($isDir) {
                if ($st['size'] !== 0) {
                    throw new PackageRejected('sondertyp', PackagePolicy::safe($rel));
                }
                continue;
            }
            if (in_array($rel, PackagePolicy::SIGNATURE_FILES, true)) {
                continue;
            }
            $fileIdx[$rel] = $i;
            $declared += (int) $st['size'];
            if ($st['size'] > Manifest::MAX_FILE_BYTES || $declared > self::MAX_TOTAL_BYTES) {
                throw new PackageRejected('zu_gross_entpackt', PackagePolicy::safe($rel));
            }
            if ($st['size'] > 1048576 && $st['comp_size'] > 0 && $st['size'] / $st['comp_size'] > self::MAX_RATIO) {
                throw new PackageRejected('zu_gross_entpackt', 'Packrate ' . PackagePolicy::safe($rel));
            }
        }
        // Manifest gegen Einträge: nichts fehlt, nichts kommt dazu
        foreach ($m->files as $p => $f) {
            if (!isset($fileIdx[$p])) {
                throw new PackageRejected('datei_fehlt', PackagePolicy::safe($p));
            }
        }
        foreach ($fileIdx as $p => $i) {
            if (!isset($m->files[$p])) {
                throw new PackageRejected('datei_zusaetzlich', PackagePolicy::safe($p));
            }
        }
        $install = [];
        $info = [];
        $changelog = '';
        $total = 0;
        $contents = [];
        foreach ($m->files as $p => $f) { // Reihenfolge des Manifests (nach Bytes sortiert)
            $kind = PackagePolicy::classify($p);
            $st = $zip->statIndex($fileIdx[$p], ZipArchive::FL_UNCHANGED);
            if ($st === false || $st['size'] !== $f['size']) {
                throw new PackageRejected('groesse_abweichend', PackagePolicy::safe($p));
            }
            $isPhp = str_ends_with($p, '.php');
            if ($isPhp && $f['size'] > self::MAX_PHP_BYTES) {
                throw new PackageRejected('zu_gross_entpackt', PackagePolicy::safe($p));
            }
            $stream = $zip->getStream($root . '/' . $p);
            if ($stream === false) {
                throw new PackageRejected('zip_lesefehler', PackagePolicy::safe($p));
            }
            $hashCtx = hash_init('sha256');
            $got = 0;
            $buf = '';
            $keep = $isPhp || $p === 'VERSION' || $p === 'CHANGELOG.md';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    fclose($stream);
                    throw new PackageRejected('zip_lesefehler', PackagePolicy::safe($p));
                }
                $got += strlen($chunk);
                if ($got > $f['size']) { // gelogene Größe: sofort abbrechen, nie weiterlesen
                    fclose($stream);
                    throw new PackageRejected('groesse_abweichend', PackagePolicy::safe($p));
                }
                hash_update($hashCtx, $chunk);
                if ($keep) {
                    $buf .= $chunk;
                }
            }
            fclose($stream);
            if ($got !== $f['size'] || !hash_equals($f['sha256'], hash_final($hashCtx))) {
                throw new PackageRejected($got !== $f['size'] ? 'groesse_abweichend' : 'pruefsumme', PackagePolicy::safe($p));
            }
            $total += $got;
            if ($total > self::MAX_TOTAL_BYTES) {
                throw new PackageRejected('zu_gross_entpackt', 'gesamt');
            }
            if ($isPhp) {
                try {
                    token_get_all($buf, TOKEN_PARSE);
                } catch (\Throwable) { // ParseError, auch Fehler beim Zerlegen
                    throw new PackageRejected('syntax', PackagePolicy::safe($p));
                }
            }
            if ($p === 'VERSION' || $p === 'app/src/Config.php') {
                $contents[$p] = $buf;
            }
            if ($p === 'CHANGELOG.md') {
                $changelog = substr($buf, 0, 65536);
            }
            if ($kind === PackagePolicy::INSTALL) {
                $install[] = $p;
            } else {
                $info[] = $p;
            }
        }
        // Versionsangaben müssen übereinstimmen: Manifest, VERSION, Config::VERSION
        if (!isset($contents['VERSION']) || trim($contents['VERSION']) !== $m->appVersion) {
            throw new PackageRejected('version_widerspruch', 'VERSION');
        }
        if (!isset($contents['app/src/Config.php'])
            || preg_match("/const VERSION = '([^']+)';/", $contents['app/src/Config.php'], $mm) !== 1 || $mm[1] !== $m->appVersion) {
            throw new PackageRejected('version_widerspruch', 'Config.php');
        }
        if (!isset($m->files['public/index.php']) || !isset($m->files['app/src/App.php'])) {
            throw new PackageRejected('datei_fehlt', 'Kernstück');
        }
        return [$install, $info, $changelog, $total];
    }

    /** Liest einen kleinen Eintrag mit fester Obergrenze (Größenangabe im Zip wird nicht geglaubt). */
    private function readSmall(ZipArchive $zip, string $name, int $max, string $tooBigCode): string
    {
        $st = $zip->statName($name, ZipArchive::FL_UNCHANGED);
        if ($st === false || ($st['encryption_method'] ?? 0) !== 0 || $st['size'] > $max) {
            throw new PackageRejected($tooBigCode, 'Eintrag');
        }
        $s = $zip->getStream($name);
        if ($s === false) {
            throw new PackageRejected('zip_lesefehler', 'Eintrag');
        }
        $data = '';
        while (!feof($s) && strlen($data) <= $max) {
            $c = fread($s, 8192);
            if ($c === false) {
                break;
            }
            $data .= $c;
        }
        fclose($s);
        if (strlen($data) > $max) {
            throw new PackageRejected($tooBigCode, 'Eintrag');
        }
        if ($max === Signature::SIG_BYTES && strlen($data) !== Signature::SIG_BYTES) {
            throw new PackageRejected($tooBigCode, 'Länge');
        }
        return $data;
    }
}

<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * MANIFEST.json (Entwurf 15, 10.10 S3), streng gelesen: nur die erlaubten Felder, keine doppelten Schlüssel,
 * Tiefe begrenzt, alle Werte nach Muster geprüft. Das Manifest wird erst gelesen, nachdem seine Signatur stimmt.
 */
final class Manifest
{
    public const FORMAT = 1;
    public const MAX_BYTES = 262144;     // 256 KB
    public const MAX_FILES = 3000;
    public const MAX_FILE_BYTES = 8388608; // 8 MB je Datei
    public const FIELDS = ['format', 'app_version', 'key_id', 'min_from', 'revoke_below', 'min_php', 'extensions', 'requires_env',
        'schema_version', 'backward_compatible_db', 'created_at', 'files'];

    /**
     * @param list<string> $extensions
     * @param list<string> $requiresEnv
     * @param array<string,array{size:int,sha256:string}> $files Pfad (relativ zur Paketwurzel) => Größe, SHA-256
     */
    private function __construct(
        public readonly string $appVersion,
        public readonly string $keyId,
        public readonly string $minFrom,
        public readonly string $revokeBelow,
        public readonly string $minPhp,
        public readonly array $extensions,
        public readonly array $requiresEnv,
        public readonly int $schemaVersion,
        public readonly bool $backwardCompatibleDb,
        public readonly string $createdAt,
        public readonly array $files,
    ) {
    }

    /** @throws PackageRejected */
    public static function parse(string $json): self
    {
        $bad = static fn(string $d): PackageRejected => new PackageRejected('manifest_ungueltig', $d);
        if ($json === '' || strlen($json) > self::MAX_BYTES || $json[0] !== '{') {
            throw $bad('Form');
        }
        if (self::hasDuplicateKeys($json)) {
            throw $bad('doppelter Schlüssel');
        }
        try {
            $d = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw $bad('JSON');
        }
        if (!is_array($d) || array_is_list($d)) {
            throw $bad('kein Objekt');
        }
        $keys = array_keys($d);
        sort($keys);
        $want = self::FIELDS;
        sort($want);
        if ($keys !== $want) {
            throw $bad('Felder');
        }
        if ($d['format'] !== self::FORMAT) {
            throw $bad('format');
        }
        $str = static fn(mixed $v, string $re): bool => is_string($v) && preg_match($re, $v) === 1;
        foreach (['app_version', 'min_from', 'revoke_below'] as $k) {
            if (!is_string($d[$k]) || !Version::valid($d[$k])) {
                throw $bad($k);
            }
        }
        if (!$str($d['key_id'], '/^[a-z0-9._-]{1,40}$/D')) {
            throw $bad('key_id');
        }
        if (!$str($d['min_php'], '/^\d{1,2}\.\d{1,2}(\.\d{1,3})?$/D')) {
            throw $bad('min_php');
        }
        if (!$str($d['created_at'], '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D')) {
            throw $bad('created_at');
        }
        foreach (['extensions' => '/^[a-z0-9_]{1,30}$/D', 'requires_env' => '/^LK_[A-Z0-9_]{1,60}$/D'] as $k => $re) {
            if (!is_array($d[$k]) || !array_is_list($d[$k]) || count($d[$k]) > 40) {
                throw $bad($k);
            }
            foreach ($d[$k] as $x) {
                if (!$str($x, $re)) {
                    throw $bad($k);
                }
            }
        }
        if (!is_int($d['schema_version']) || $d['schema_version'] < 0 || $d['schema_version'] > 10000) {
            throw $bad('schema_version');
        }
        if (!is_bool($d['backward_compatible_db'])) {
            throw $bad('backward_compatible_db');
        }
        if (!is_array($d['files']) || !array_is_list($d['files']) || $d['files'] === [] || count($d['files']) > self::MAX_FILES) {
            throw $bad('files');
        }
        $files = [];
        $lower = [];
        foreach ($d['files'] as $f) {
            if (!is_array($f) || array_keys($f) !== ['path', 'size', 'sha256']) {
                throw $bad('files: Eintrag');
            }
            if (!is_string($f['path']) || !is_int($f['size']) || $f['size'] < 0 || $f['size'] > self::MAX_FILE_BYTES || !$str($f['sha256'], '/^[0-9a-f]{64}$/D')) {
                throw $bad('files: Werte');
            }
            $l = strtolower($f['path']);
            if (isset($files[$f['path']]) || isset($lower[$l])) {
                throw $bad('files: doppelt');
            }
            $files[$f['path']] = ['size' => $f['size'], 'sha256' => $f['sha256']];
            $lower[$l] = true;
        }
        return new self($d['app_version'], $d['key_id'], $d['min_from'], $d['revoke_below'], $d['min_php'], $d['extensions'],
            $d['requires_env'], $d['schema_version'], $d['backward_compatible_db'], $d['created_at'], $files);
    }

    /** Erzeugt die Bytes von MANIFEST.json (feste Reihenfolge, Pfade sortiert nach Bytes, Zeilenende am Schluss). @param array<string,array{size:int,sha256:string}> $files */
    public static function encode(array $fields, array $files): string
    {
        ksort($files, SORT_STRING);
        $list = [];
        foreach ($files as $p => $f) {
            $list[] = ['path' => (string) $p, 'size' => $f['size'], 'sha256' => $f['sha256']];
        }
        $out = [];
        foreach (self::FIELDS as $k) {
            $out[$k] = $k === 'files' ? $list : $fields[$k];
        }
        return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
    }

    /** Doppelte Schlüssel im selben Objekt erkennt json_decode nicht (der letzte gewinnt), darum eigener Durchlauf. */
    private static function hasDuplicateKeys(string $j): bool
    {
        $n = strlen($j);
        $stack = []; // je Ebene: null (Liste) oder ['keys'=>[], 'expect'=>bool]
        for ($i = 0; $i < $n; $i++) {
            $c = $j[$i];
            if ($c === '"') {
                $s = $i++;
                while ($i < $n && $j[$i] !== '"') {
                    if ($j[$i] === '\\') {
                        $i++;
                    }
                    $i++;
                }
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top] !== null && $stack[$top]['expect']) {
                    $k = json_decode(substr($j, $s, $i - $s + 1), true);
                    if (!is_string($k) || isset($stack[$top]['keys'][$k])) {
                        return true;
                    }
                    $stack[$top]['keys'][$k] = true;
                    $stack[$top]['expect'] = false;
                }
            } elseif ($c === '{') {
                $stack[] = ['keys' => [], 'expect' => true];
            } elseif ($c === '[') {
                $stack[] = null;
            } elseif ($c === '}' || $c === ']') {
                array_pop($stack);
            } elseif ($c === ',') {
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top] !== null) {
                    $stack[$top]['expect'] = true;
                }
            }
        }
        return false;
    }
}

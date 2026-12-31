<?php
declare(strict_types=1);

// Update im Admin, Block 1 (Entwurf 15, 10.10): Signatur, Manifest und Prüfer. Es wird nichts installiert.
// Die Pakete werden von Hand als Zip geschrieben, damit auch absichtlich kaputte (doppelte Namen, gelogene Größen,
// Symlinks, Zip-Slip) entstehen können, die ZipArchive nicht erzeugen würde.

use Lichtkammer\Update\Context;
use Lichtkammer\Update\Manifest;
use Lichtkammer\Update\ManifestBuilder;
use Lichtkammer\Update\PackageChecker;
use Lichtkammer\Update\PackagePolicy;
use Lichtkammer\Update\PackageRejected;
use Lichtkammer\Update\PublicKey;
use Lichtkammer\Update\Signature;
use Lichtkammer\Update\Version;

require_once __DIR__ . '/support.php';

$u = lk_new_tmp($tmp, 'update');

// --- Hilfen ---------------------------------------------------------------------------------------------

/** Schreibt ein Zip ohne ZipArchive. Eintrag: name, data, method (0|8), usize/csize/crc (zum Lügen), flags, mode (Unix, null = 0). */
function upd_zip(string $path, array $entries): void
{
    $out = '';
    $central = '';
    foreach ($entries as $e) {
        $name = $e['name'];
        $data = $e['data'] ?? '';
        $method = $e['method'] ?? 0;
        $isDir = str_ends_with($name, '/');
        $comp = $method === 8 ? gzdeflate($data) : $data;
        $crc = $e['crc'] ?? crc32($data);
        $usize = $e['usize'] ?? strlen($data);
        $csize = $e['csize'] ?? strlen($comp);
        $flags = $e['flags'] ?? 0;
        $mode = array_key_exists('mode', $e) ? ($e['mode'] ?? 0) : ($isDir ? 040755 : 0100644);
        $offset = strlen($out);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, 0, 0x21, $crc, $csize, $usize, strlen($name), 0) . $name . $comp;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, $flags, $method, 0, 0x21, $crc, $csize, $usize, strlen($name), 0, 0, 0, 0, $mode << 16, $offset) . $name;
    }
    $n = count($entries);
    file_put_contents($path, $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($central), strlen($out), 0));
}

$relKp = sodium_crypto_sign_keypair();
$rootKp = sodium_crypto_sign_keypair();
$otherKp = sodium_crypto_sign_keypair();
$relSk = sodium_crypto_sign_secretkey($relKp);
$rootSk = sodium_crypto_sign_secretkey($rootKp);
$otherSk = sodium_crypto_sign_secretkey($otherKp);
$releaseKeys = ['t-release' => base64_encode(sodium_crypto_sign_publickey($relKp))];
$rootKeys = ['t-root' => base64_encode(sodium_crypto_sign_publickey($rootKp))];
const UPD_KEYFILE = "<?php // Schluesselliste\n";

/** Standardinhalt eines gültigen Pakets. @return array<string,string> */
function upd_files(string $v): array
{
    return [
        'VERSION' => "$v\n",
        'app/src/Config.php' => "<?php\nfinal class Config\n{\n    public const VERSION = '$v';\n}\n",
        'app/src/App.php' => "<?php\ndeclare(strict_types=1);\nfinal class App { public function run(): int { return 1; } }\n",
        'app/src/Update/PublicKey.php' => UPD_KEYFILE,
        'app/templates/x.php' => "<h1><?= 'ä' ?></h1>\n",
        'public/index.php' => "<?php\nrequire __DIR__ . '/app/bootstrap.php';\n",
        'public/.htaccess' => "# Lichtkammer\n",
        'public/media/.htaccess' => "Require all denied\n",
        'public/assets/css/app.css' => "a{color:red}\n",
        'public/assets/js/app.js' => "console.log(1);\n",
        'public/assets/fonts/Inter.ttf' => str_repeat("\0\1", 300),
        'README.md' => "# Lichtkammer\n",
        'CHANGELOG.md' => "# Änderungsverlauf\n\n## [$v]\n- Neu: Test <script>alert(1)</script>\n",
        'LICENSE' => "AGPL\n",
        'Dockerfile' => "FROM php\n",
        'docker/entrypoint.sh' => "#!/bin/sh\nexit 0\n",
    ];
}

/**
 * Baut ein Paket. Optionen: version, root, files_add (Pfad => Inhalt | null zum Entfernen), manifest (Feld => Wert),
 * manifest_raw (Bytes), manifest_omit (Pfade nicht ins Manifest), manifest_extra (Pfad => [size, sha256] ohne Zipeintrag),
 * zip_content (Pfad => anderer Inhalt im Zip als im Manifest), sig (null = keine, 'bad', 'ok'), sig_key, tamper (Callable auf Manifestbytes
 * nach dem Signieren), rootsig ('none'|'ok'|'wrong'|'relkey'|'othermanifest'), extra (rohe Zipeinträge, Name relativ zur Wurzel),
 * entry (Pfad => Eintragsoptionen wie mode/usize/flags), raw_extra (Einträge mit vollem Namen), key_id.
 */
function upd_package(string $dir, array $o = []): string
{
    global $relSk, $rootSk, $otherSk;
    $v = $o['version'] ?? '1.1.0';
    $root = $o['root'] ?? "lichtkammer-$v";
    $files = upd_files($v);
    foreach ($o['files_add'] ?? [] as $p => $c) {
        if ($c === null) {
            unset($files[$p]);
        } else {
            $files[$p] = $c;
        }
    }
    $mf = [];
    foreach ($files as $p => $c) {
        if (!in_array($p, $o['manifest_omit'] ?? [], true)) {
            $mf[$p] = ['size' => strlen($c), 'sha256' => hash('sha256', $c)];
        }
    }
    foreach ($o['manifest_extra'] ?? [] as $p => [$sz, $h]) {
        $mf[$p] = ['size' => $sz, 'sha256' => $h];
    }
    $fields = ($o['manifest'] ?? []) + [
        'format' => 1, 'app_version' => $v, 'key_id' => $o['key_id'] ?? 't-release', 'min_from' => '1.0.0', 'revoke_below' => '1.0.0',
        'min_php' => '8.3', 'extensions' => ['sodium', 'zip'], 'requires_env' => ['LK_APP_KEY'], 'schema_version' => 11,
        'backward_compatible_db' => true, 'created_at' => '2026-12-18T10:00:00Z',
    ];
    $mBytes = $o['manifest_raw'] ?? Manifest::encode($fields, $mf);
    $sigMode = $o['sig'] ?? 'ok';
    $sig = match ($sigMode) {
        'ok' => Signature::sign(Signature::PREFIX_RELEASE, $mBytes, $o['sig_key'] ?? $relSk),
        'bad' => str_repeat("\1", 64),
        'short' => str_repeat("\1", 63),
        'noprefix' => sodium_crypto_sign_detached($mBytes, $relSk),
        'rootprefix' => Signature::sign(Signature::PREFIX_ROOT, $mBytes, $relSk),
        default => null,
    };
    if (isset($o['tamper'])) {
        $mBytes = ($o['tamper'])($mBytes);
    }
    $entries = [];
    $add = static function (string $name, string $data, array $opt = []) use (&$entries, $root): void {
        $entries[] = ['name' => $root . '/' . $name, 'data' => $data, 'method' => 8] + $opt;
    };
    $entries[] = ['name' => $root . '/', 'method' => 0];
    $add('MANIFEST.json', $mBytes);
    if ($sig !== null) {
        $add('MANIFEST.sig', $sig);
    }
    $rs = match ($o['rootsig'] ?? 'none') {
        'ok' => Signature::sign(Signature::PREFIX_ROOT, $mBytes, $rootSk),
        'wrong' => Signature::sign(Signature::PREFIX_ROOT, $mBytes, $otherSk),
        'relkey' => Signature::sign(Signature::PREFIX_ROOT, $mBytes, $relSk),
        'noprefix' => sodium_crypto_sign_detached($mBytes, $rootSk),
        'othermanifest' => Signature::sign(Signature::PREFIX_ROOT, $mBytes . ' ', $rootSk),
        'releaseprefix' => Signature::sign(Signature::PREFIX_RELEASE, $mBytes, $rootSk),
        default => null,
    };
    if ($rs !== null) {
        $add('MANIFEST.root.sig', $rs);
    }
    foreach ($files as $p => $c) {
        $add($p, $o['zip_content'][$p] ?? $c, $o['entry'][$p] ?? []);
    }
    foreach ($o['extra'] ?? [] as $e) {
        $entries[] = ['name' => $root . '/' . $e['name']] + $e + ['method' => 8];
    }
    foreach ($o['raw_extra'] ?? [] as $e) {
        $entries[] = $e + ['method' => 8];
    }
    $path = $dir . '/p-' . bin2hex(random_bytes(4)) . '.zip';
    upd_zip($path, $entries);
    return $path;
}

function upd_ctx(array $o = []): Context
{
    return new Context(
        $o['installed'] ?? '1.0.0', $o['max'] ?? '1.0.0', $o['revoke'] ?? '1.0.0', $o['php'] ?? PHP_VERSION,
        $o['ext'] ?? array_map('strtolower', get_loaded_extensions()),
        $o['env'] ?? ['LK_APP_KEY', 'LK_BASE_URL', 'LK_DATA_DIR', 'LK_ORIGINALS_DIR'], $o['schema'] ?? 11,
        array_key_exists('keyhash', $o) ? $o['keyhash'] : hash('sha256', UPD_KEYFILE),
        $o['coreHashes'] ?? null,
    );
}

/** 'OK' oder der Ablehnungscode. */
function upd_code(string $zip, ?Context $ctx = null): string
{
    global $releaseKeys, $rootKeys;
    try {
        (new PackageChecker($releaseKeys, $rootKeys))->check($zip, $ctx ?? upd_ctx());
        return 'OK';
    } catch (PackageRejected $e) {
        return $e->reason;
    }
}

function upd_expect(string $name, string $dir, array $o, string|array $want, ?Context $ctx = null): void
{
    $got = upd_code(upd_package($dir, $o), $ctx);
    $ok = is_array($want) ? in_array($got, $want, true) : $got === $want;
    check("$name (erwartet " . (is_array($want) ? implode('|', $want) : $want) . ", ist $got)", $ok);
}

// --- 1. Gutes Paket ------------------------------------------------------------------------------------------

$before = array_diff(scandir($u), ['.', '..']);
$zip = upd_package($u);
$beforeFiles = array_diff(scandir($u), ['.', '..']);
global $releaseKeys, $rootKeys;
$res = (new PackageChecker($releaseKeys, $rootKeys))->check($zip, upd_ctx());
check('gutes Paket: Version', $res->version() === '1.1.0');
check('gutes Paket: Schlüssel', $res->signedBy === 't-release' && $res->rootSigned === false);
check('gutes Paket: installiert wird nur app/ und public/', in_array('app/src/App.php', $res->install, true) && in_array('public/index.php', $res->install, true)
    && in_array('public/media/.htaccess', $res->install, true) && in_array('public/.htaccess', $res->install, true));
check('gutes Paket: Wurzeldateien und Docker nur als Info', in_array('README.md', $res->info, true) && in_array('Dockerfile', $res->info, true)
    && in_array('docker/entrypoint.sh', $res->info, true) && in_array('VERSION', $res->info, true));
check('gutes Paket: nichts von app/ oder public/ unter Info', array_filter($res->info, static fn($p) => str_starts_with($p, 'app/') || str_starts_with($p, 'public/')) === []);
check('gutes Paket: Signaturdateien werden nicht aufgelistet', !in_array('MANIFEST.json', array_merge($res->install, $res->info), true) && !in_array('MANIFEST.sig', array_merge($res->install, $res->info), true));
check('gutes Paket: Änderungstext kommt als Klartext zurück', str_contains($res->changelog, 'Test <script>') && $res->totalBytes > 0);
check('Prüfer schreibt nichts', array_diff(scandir($u), ['.', '..']) === $beforeFiles);
check('Standardprüfer nutzt die feste Liste', PackageChecker::standard() instanceof PackageChecker);

// --- 2. Signatur -----------------------------------------------------------------------------------------------

upd_expect('Signatur fehlt', $u, ['sig' => 'none'], 'signatur_fehlt');
upd_expect('Signatur falsch', $u, ['sig' => 'bad'], 'signatur_ungueltig');
upd_expect('Signatur 63 Byte', $u, ['sig' => 'short'], 'signatur_ungueltig');
upd_expect('Signatur ohne Vorsilbe', $u, ['sig' => 'noprefix'], 'signatur_ungueltig');
upd_expect('Signatur mit Wurzel-Vorsilbe', $u, ['sig' => 'rootprefix'], 'signatur_ungueltig');
upd_expect('Signatur von fremdem Schlüssel', $u, ['sig_key' => $otherSk], 'signatur_ungueltig');
upd_expect('Signatur vom Wurzelschlüssel zählt nicht als Release-Signatur', $u, ['sig_key' => $rootSk], 'signatur_ungueltig');
upd_expect('Manifest nach dem Signieren verändert (Leerzeichen)', $u, ['tamper' => static fn(string $b): string => $b . ' '], 'signatur_ungueltig');
upd_expect('Manifest nach dem Signieren verändert (Version)', $u, ['tamper' => static fn(string $b): string => str_replace('"1.1.0"', '"9.9.9"', $b)], 'signatur_ungueltig');
upd_expect('key_id im Manifest passt nicht zum Schlüssel', $u, ['key_id' => 'anderer'], 'signatur_ungueltig');
upd_expect('Signatur wird vor dem JSON geprüft (kaputtes JSON, falsche Signatur)', $u, ['manifest_raw' => '{kaputt', 'sig' => 'bad'], 'signatur_ungueltig');
upd_expect('Signatur wird vor den Dateien geprüft (kaputte Daten, falsche Signatur)', $u, ['sig' => 'bad', 'files_add' => ['app/src/App.php' => "<?php {{{"], 'zip_content' => ['app/src/App.php' => 'x']], 'signatur_ungueltig');
upd_expect('Manifest über 256 KB (richtig signiert)', $u, ['manifest_raw' => '{"x":"' . str_repeat('a', 300000) . '"}'], 'manifest_zu_gross');
check('Signatur::verify: Müllschlüssel gibt false, keine Ausnahme', Signature::verify(Signature::PREFIX_RELEASE, 'x', str_repeat("\0", 64), 'kein-base64!') === false
    && Signature::verify(Signature::PREFIX_RELEASE, 'x', str_repeat("\0", 64), base64_encode('kurz')) === false);
check('Platzhalter im Code können nie eine Signatur bestätigen', Signature::verifyAny(Signature::PREFIX_RELEASE, 'm', str_repeat("\1", 64), PublicKey::release()) === null
    && Signature::verifyAny(Signature::PREFIX_ROOT, 'm', str_repeat("\1", 64), PublicKey::root()) === null);
$sigA = Signature::sign(Signature::PREFIX_RELEASE, 'm', $relSk);
check('Signatur: Vorsilben trennen Release und Wurzel', Signature::verify(Signature::PREFIX_RELEASE, 'm', $sigA, $releaseKeys['t-release'])
    && !Signature::verify(Signature::PREFIX_ROOT, 'm', $sigA, $releaseKeys['t-release']));

// --- 3. Manifest -----------------------------------------------------------------------------------------------

$good = Manifest::encode([
    'format' => 1, 'app_version' => '1.1.0', 'key_id' => 't-release', 'min_from' => '1.0.0', 'revoke_below' => '1.0.0', 'min_php' => '8.3',
    'extensions' => [], 'requires_env' => [], 'schema_version' => 1, 'backward_compatible_db' => true, 'created_at' => '2026-12-18T10:00:00Z',
], ['a/b.txt' => ['size' => 1, 'sha256' => str_repeat('a', 64)]]);
$mraw = static fn(string $bytes, string|array $want, string $name) => upd_expect("Manifest: $name", $u, ['manifest_raw' => $bytes], $want);
check('Manifest: gültiges Beispiel wird gelesen', Manifest::parse($good)->appVersion === '1.1.0');
$dec = json_decode($good, true);
$enc = static fn(array $d): string => json_encode($d, JSON_UNESCAPED_SLASHES);
$mraw(preg_replace('/"format": 1,/', '"format": 1, "format": 1,', $good), 'manifest_ungueltig', 'doppelter Schlüssel');
$mraw($enc($dec + ['extra' => 1]), 'manifest_ungueltig', 'unbekanntes Feld');
$mraw($enc(array_diff_key($dec, ['min_php' => 1])), 'manifest_ungueltig', 'Pflichtfeld fehlt');
$mraw($enc(['app_version' => '1.1']) , 'manifest_ungueltig', 'zu wenige Felder');
$mraw("\xEF\xBB\xBF" . $good, 'manifest_ungueltig', 'Byte-Order-Mark');
$mraw('[]', 'manifest_ungueltig', 'Liste statt Objekt');
$mraw(' ' . $good, 'manifest_ungueltig', 'Leerzeichen vorn');
$mraw(str_replace('"1.1.0"', '"1.1"', $good), 'manifest_ungueltig', 'Version ohne Patch');
$mraw(str_replace('"1.1.0"', '"1.1.0-RC1"', $good), 'manifest_ungueltig', 'Vorabkennung groß geschrieben');
$mraw(str_replace('"format": 1', '"format": 2', $good), 'manifest_ungueltig', 'unbekanntes Format');
$mraw(str_replace('"format": 1', '"format": "1"', $good), 'manifest_ungueltig', 'Format als Text');
$mraw(str_replace('"schema_version": 1', '"schema_version": -1', $good), 'manifest_ungueltig', 'Schema negativ');
$mraw(str_replace('"backward_compatible_db": true', '"backward_compatible_db": "ja"', $good), 'manifest_ungueltig', 'Bool als Text');
$mraw(str_replace('2026-12-18T10:00:00Z', '18.12.2026', $good), 'manifest_ungueltig', 'Zeitformat');
$mraw(str_replace('"size": 1', '"size": 99999999', $good), 'manifest_ungueltig', 'Größe über Grenze');
$mraw(str_replace('"size": 1', '"size": -1', $good), 'manifest_ungueltig', 'Größe negativ');
$mraw(str_replace('"size": 1', '"size": 1.5', $good), 'manifest_ungueltig', 'Größe nicht ganzzahlig');
$mraw(str_replace(str_repeat('a', 64), str_repeat('A', 64), $good), 'manifest_ungueltig', 'Prüfsumme groß geschrieben');
$mraw(str_replace(str_repeat('a', 64), 'abc', $good), 'manifest_ungueltig', 'Prüfsumme zu kurz');
$mraw(str_replace('"extensions": []', '"extensions": ["a b"]', $good), 'manifest_ungueltig', 'Erweiterungsname');
$mraw(str_replace('"requires_env": []', '"requires_env": ["PATH"]', $good), 'manifest_ungueltig', 'Einstellung ohne LK_');
$mraw(str_replace('"files": [', '"files": [{"path":"a/b.txt","size":1,"sha256":"' . str_repeat('a', 64) . '"},', $good), 'manifest_ungueltig', 'doppelter Pfad');
$mraw(str_replace('"files": [', '"files": [{"path":"A/B.txt","size":1,"sha256":"' . str_repeat('a', 64) . '"},', $good), 'manifest_ungueltig', 'doppelter Pfad nach Groß/Klein');
$mraw(str_replace('"path": "a/b.txt"', '"path": "a/b.txt", "extra": 1', $good), 'manifest_ungueltig', 'Zusatzfeld im Dateieintrag');
$mraw(str_replace('"files": [', '"files": [[', substr($good, 0, -1)) . '', 'manifest_ungueltig', 'kaputtes JSON');
$mraw('{"a":' . str_repeat('[', 20) . str_repeat(']', 20) . '}', 'manifest_ungueltig', 'zu tief verschachtelt');
$mraw(str_replace('"files": [', '"files": [], "x": [', $good), 'manifest_ungueltig', 'Feld doppelt über Ebenen');
$mraw($enc(['files' => []] + $dec), 'manifest_ungueltig', 'leere Dateiliste');
$mraw(preg_replace('/"key_id": "t-release"/', '"key_id": "T Release"', $good), 'manifest_ungueltig', 'key_id Muster');
check('Manifest: doppelte Schlüssel in tieferen Objekten werden erkannt', (static function () use ($good): bool {
    try {
        Manifest::parse(str_replace('"size": 1', '"size": 1, "size": 1', $good));
        return false;
    } catch (PackageRejected $e) {
        return $e->reason === 'manifest_ungueltig';
    }
})());
check('Manifest: Schlüssel mit Escape-Folgen zählen als derselbe Schlüssel', (static function () use ($good): bool {
    try {
        Manifest::parse(str_replace('"format": 1', '"format": 1, "for\u006dat": 1', $good));
        return false;
    } catch (PackageRejected) {
        return true;
    }
})());
check('Manifest: gleicher Schlüssel in verschiedenen Objekten ist erlaubt', Manifest::parse(str_replace('"files": [', '"files": [{"path":"c.txt","size":1,"sha256":"' . str_repeat('b', 64) . '"},', $good))->files['c.txt']['size'] === 1);
check('Manifest: Kodieren ist stabil (gleiche Eingabe, gleiche Bytes) und sortiert die Pfade', Manifest::encode($dec, ['b' => ['size' => 1, 'sha256' => str_repeat('a', 64)], 'a' => ['size' => 1, 'sha256' => str_repeat('a', 64)]])
    === Manifest::encode($dec, ['a' => ['size' => 1, 'sha256' => str_repeat('a', 64)], 'b' => ['size' => 1, 'sha256' => str_repeat('a', 64)]]));

// --- 4. Dateien gegen Manifest ------------------------------------------------------------------------------------

upd_expect('Datei im Zip anders als im Manifest', $u, ['zip_content' => ['app/src/App.php' => "<?php echo 2; // gleiche Laenge nicht"]], ['pruefsumme', 'groesse_abweichend']);
upd_expect('Datei gleiche Länge, anderer Inhalt', $u, ['zip_content' => ['public/assets/css/app.css' => "a{color:RED}\n"]], 'pruefsumme');
upd_expect('zusätzliche Datei im Zip', $u, ['manifest_omit' => ['app/src/Extra.php'], 'files_add' => ['app/src/Extra.php' => '<?php echo 1;']], 'datei_zusaetzlich');
upd_expect('Datei fehlt im Zip', $u, ['manifest_extra' => ['app/src/Fehlt.php' => [3, str_repeat('b', 64)]]], 'datei_fehlt');
upd_expect('Größe im Manifest gelogen', $u, ['manifest_extra' => [], 'files_add' => [], 'manifest' => [], 'zip_content' => ['VERSION' => "1.1.0\n\n"]], ['groesse_abweichend', 'pruefsumme']);
upd_expect('Zipeintrag meldet kleinere Größe als echt', $u, ['entry' => ['public/assets/css/app.css' => ['method' => 8, 'usize' => 3]]], ['groesse_abweichend', 'zip_lesefehler', 'pruefsumme', 'zip_unlesbar']);
upd_expect('Zipeintrag meldet größere Größe als echt', $u, ['entry' => ['public/assets/css/app.css' => ['usize' => 9999]]], ['groesse_abweichend', 'zip_lesefehler', 'pruefsumme', 'zip_unlesbar']);
upd_expect('falsche CRC im Zip stört nicht (die SHA-256 aus dem signierten Manifest entscheidet)', $u, ['entry' => ['public/assets/css/app.css' => ['crc' => 12345]]], 'OK');

// --- 5. Namen und Zip-Aufbau ----------------------------------------------------------------------------------------

$bad = static fn(string $name, array $more = []) => ['extra' => [['name' => $name, 'data' => 'x'] + $more]];
foreach ([
    'Zip-Slip mit ..' => 'app/../../evil.php', 'führendes ..' => '../evil.php', 'Backslash' => 'app\\evil.php', 'Nullbyte' => "app/a\0.php",
    'Laufwerk im Namen' => 'app/C:evil.php', 'doppelter Schrägstrich' => 'app//evil.php', 'Punktsegment' => 'app/./evil.php',
    'Steuerzeichen' => "app/a\nb.php", 'Leerzeichen' => 'app/a b.php', 'Umlaut' => 'app/ü.php', 'zerlegtes ü (nicht NFC)' => "app/u\u{0308}.php",
    'Name über 200 Zeichen' => 'app/' . str_repeat('a', 210) . '.php', 'Segment über 64 Zeichen' => 'app/' . str_repeat('a', 70) . '.php',
    'Punkt am Anfang' => 'app/.hidden.php', 'Name mit Prozentzeichen' => 'app/%2e%2e.php',
] as $label => $name) {
    upd_expect("Name: $label", $u, $bad($name), 'name_ungueltig');
}
upd_expect('Name: absoluter Pfad', $u, ['raw_extra' => [['name' => '/etc/passwd', 'data' => 'x']]], 'wurzel_fehlt');
upd_expect('Name: Eintrag ohne Wurzelordner', $u, ['raw_extra' => [['name' => 'evil.php', 'data' => 'x']]], 'wurzel_fehlt');
upd_expect('Name: zweiter Wurzelordner', $u, ['raw_extra' => [['name' => 'anderer/app/x.php', 'data' => 'x']]], 'wurzel_fehlt');
upd_expect('Name: Laufwerksbuchstabe als Wurzel', $u, ['root' => 'C:', 'version' => '1.1.0'], 'wurzel_fehlt');
upd_expect('Name: doppelter Eintrag', $u, ['raw_extra' => [['name' => 'lichtkammer-1.1.0/app/src/App.php', 'data' => 'anders']]], 'name_doppelt');
upd_expect('Name: Doppelte nach Groß/Klein', $u, ['extra' => [['name' => 'app/src/app.PHP', 'data' => 'x']]], 'name_doppelt');
upd_expect('Name: doppelte Manifestdatei', $u, ['raw_extra' => [['name' => 'lichtkammer-1.1.0/MANIFEST.json', 'data' => '{}']]], 'name_doppelt');
upd_expect('Symlink', $u, ['extra' => [['name' => 'app/src/link.php', 'data' => '/etc/passwd', 'mode' => 0120777, 'method' => 0]]], 'sondertyp');
upd_expect('Gerätedatei', $u, ['extra' => [['name' => 'app/src/dev.php', 'data' => '', 'mode' => 0020666]]], 'sondertyp');
upd_expect('Ordner mit Inhalt', $u, ['extra' => [['name' => 'app/ordner/', 'data' => 'x', 'method' => 0]]], ['sondertyp', 'zip_unlesbar']);
upd_expect('verschlüsselter Eintrag', $u, ['entry' => ['app/src/App.php' => ['flags' => 1]]], ['verschluesselt', 'zip_unlesbar', 'zip_lesefehler']);
upd_expect('leere Ordner sind erlaubt', $u, ['extra' => [['name' => 'app/leer/', 'method' => 0]]], 'OK');
foreach (['kein Zip' => 'Das ist kein Zip', 'leere Datei' => '', 'abgeschnittenes Zip' => substr((string) file_get_contents(upd_package($u)), 0, 200)] as $label => $bytes) {
    file_put_contents($u . '/x.zip', $bytes);
    check("Zip: $label", upd_code($u . '/x.zip') === 'zip_unlesbar');
}
check('Zip: fehlende Datei', upd_code($u . '/gibt-es-nicht.zip') === 'zip_unlesbar');
symlink(upd_package($u), $u . '/link.zip');
check('Zip: Symlink als Paketpfad wird abgelehnt', upd_code($u . '/link.zip') === 'zip_unlesbar');
upd_zip($u . '/leer.zip', []);
check('Zip: ohne Einträge', upd_code($u . '/leer.zip') === 'zip_unlesbar' || upd_code($u . '/leer.zip') === 'zu_viele_eintraege');
upd_expect('Paket ohne MANIFEST.json', $u, ['manifest_raw' => '{}', 'extra' => []], 'manifest_ungueltig'); // Gegenprobe: Manifest da, aber unbrauchbar
$noMan = upd_package($u);
$za = new ZipArchive();
$za->open($noMan);
$za->deleteName('lichtkammer-1.1.0/MANIFEST.json');
$za->close();
check('Paket ohne MANIFEST.json im Zip', upd_code($noMan) === 'manifest_fehlt');

// --- 6. Pfadregeln --------------------------------------------------------------------------------------------------

$add = static fn(string $p, string $c = 'x') => ['files_add' => [$p => $c]];
foreach ([
    'data/x.txt' => 'pfad_nicht_erlaubt', 'originals/a.txt' => 'pfad_nicht_erlaubt', 'site/a.txt' => 'pfad_nicht_erlaubt', 'restore/a.txt' => 'pfad_nicht_erlaubt',
    '.env' => 'name_ungueltig', 'app/.env' => 'name_ungueltig', 'public/.env' => 'name_ungueltig', 'evil.php' => 'pfad_nicht_erlaubt',
    'tests/a.php' => 'pfad_nicht_erlaubt', 'docs/a.md' => 'pfad_nicht_erlaubt', 'media/a.jpg' => 'pfad_nicht_erlaubt', '.git/config' => 'name_ungueltig',
    'public/evil.php' => 'endung_nicht_erlaubt', 'public/assets/x.php' => 'endung_nicht_erlaubt', 'public/media/a.jpg' => 'pfad_nicht_erlaubt',
    'public/media/x.php' => 'pfad_nicht_erlaubt', 'app/x.exe' => 'endung_nicht_erlaubt', 'app/x' => 'endung_nicht_erlaubt', 'app/x.phtml' => 'endung_nicht_erlaubt',
    'app/x.php.txt.sh' => 'endung_nicht_erlaubt', 'docker/x.php' => 'endung_nicht_erlaubt', 'app/src/.user.php' => 'name_ungueltig', 'config.json' => 'pfad_nicht_erlaubt',
    'MANIFEST.json.bak' => 'pfad_nicht_erlaubt',
] as $p => $want) {
    upd_expect("Pfadregel $p", $u, $add($p), $want);
}
foreach (['app/templates/neu.php' => 1, 'app/src/Update/Neu.php' => 1, 'public/assets/img/a.png' => 1, 'public/.user.ini' => 1, 'public/fehler.html' => 1, 'docker/php.ini' => 1, 'NOTICE' => 1, '.env.example' => 1, 'INSTALL.txt' => 1, '.dockerignore' => 1, 'compose.yaml' => 1] as $p => $_) {
    upd_expect("Pfadregel erlaubt: $p", $u, $add($p, str_ends_with($p, '.php') ? '<?php echo 1;' : 'x'), 'OK');
}
check('Pfadregeln: nur die zwei Werkzeuge unter tools/, geprüft und nie installiert', PackagePolicy::classify('tools/sicherung-abholen.sh') === 'info' && PackagePolicy::classify('tools/Sicherung-Homeserver.md') === 'info'
    && (static function (): bool { try { PackagePolicy::classify('tools/anderes.sh'); } catch (\Lichtkammer\Update\PackageRejected) { return true; } return false; })());
check('Pfadregeln: .htaccess unter app/ und public/ zählt als installierbar', PackagePolicy::classify('app/.htaccess') === 'install' && PackagePolicy::classify('public/assets/.htaccess') === 'install');

// --- 7. Zip-Bomben ----------------------------------------------------------------------------------------------------

upd_expect('Bombe: sehr viele Einträge', $u, ['extra' => array_map(static fn(int $i) => ['name' => "app/b/f$i.txt", 'data' => 'x'], range(1, 3200))], 'zu_viele_eintraege');
$big = str_repeat("\0", 7_000_000);
upd_expect('Bombe: viele große Dateien (Summe über 40 MB)', $u, ['extra' => array_map(static fn(int $i) => ['name' => "app/b/f$i.txt", 'data' => $big], range(1, 7))], 'zu_gross_entpackt');
upd_expect('Bombe: eine Datei über 8 MB', $u, ['extra' => [['name' => 'app/b/gross.txt', 'data' => str_repeat("\0", 9_000_000)]]], ['zu_gross_entpackt']);
upd_expect('Bombe: Packrate über 250 (2 MB Nullen)', $u, ['extra' => [['name' => 'app/b/nullen.txt', 'data' => str_repeat("\0", 2_000_000)]]], 'zu_gross_entpackt');
upd_expect('Bombe: Größenangabe im Zip gelogen, echte Daten groß', $u, [
    'files_add' => ['app/b/x.txt' => str_repeat('A', 5000)],
    'entry' => ['app/b/x.txt' => ['usize' => 10]],
], ['groesse_abweichend', 'zip_lesefehler', 'pruefsumme', 'zip_unlesbar']);
upd_expect('Bombe: Manifest verspricht kleine Datei, Zip liefert große', $u, [
    'files_add' => ['app/b/y.txt' => 'klein'], 'zip_content' => ['app/b/y.txt' => str_repeat('B', 3_000_000)],
], ['groesse_abweichend', 'zu_gross_entpackt', 'zip_lesefehler', 'pruefsumme']);
upd_expect('Bombe: PHP-Datei über 2 MB', $u, ['files_add' => ['app/src/Gross.php' => '<?php ' . str_repeat('// x' . "\n", 600000)]], 'zu_gross_entpackt');
$tooBig = upd_package($u);
check('Zip größer als 64 MB wird nicht geöffnet', (static function () use ($u): bool {
    $f = $u . '/riesig.zip';
    $h = fopen($f, 'wb');
    ftruncate($h, PackageChecker::MAX_ZIP_BYTES + 1);
    fclose($h);
    $r = upd_code($f);
    unlink($f);
    return $r === 'zip_unlesbar';
})());

// --- 8. Versionsregeln ------------------------------------------------------------------------------------------------

$vrule = static fn(string $label, array $pkg, array $ctx, string $want) => upd_expect("Version: $label", $u, $pkg, $want, upd_ctx($ctx));
$vrule('gleiche Version', ['version' => '1.0.0'], [], 'version_nicht_neuer');
$vrule('ältere Version', ['version' => '0.9.0'], [], 'version_nicht_neuer');
$vrule('Patch-Update', ['version' => '1.0.1'], [], 'OK');
$vrule('Hauptversion', ['version' => '2.0.0'], [], 'OK');
$vrule('Vorabversion ist kleiner als die Hauptversion', ['version' => '1.1.0-rc1'], ['installed' => '1.1.0', 'max' => '1.1.0'], 'version_nicht_neuer');
$vrule('Vorabversion über der installierten ist erlaubt', ['version' => '1.1.0-rc1'], [], 'OK');
$vrule('von rc auf Hauptversion', ['version' => '1.0.0', 'manifest' => ['min_from' => '0.1.0']], ['installed' => '1.0.0-rc1', 'max' => '1.0.0-rc1', 'revoke' => '0.1.0'], 'OK');
$vrule('rc2 nach rc1', ['version' => '1.1.0-rc2'], ['installed' => '1.1.0-rc1', 'max' => '1.1.0-rc1'], 'OK');
$vrule('Herabstufung unter höchste gesehene (zurückgespielte Datenbank)', ['version' => '1.2.0'], ['max' => '1.5.0'], 'version_herabstufung');
$vrule('wieder auf die höchste gesehene Version', ['version' => '1.5.0'], ['max' => '1.5.0'], 'OK');
$vrule('unter revoke_below', ['version' => '1.2.0'], ['revoke' => '1.3.0'], 'version_gesperrt');
$vrule('genau revoke_below', ['version' => '1.3.0'], ['revoke' => '1.3.0'], 'OK');
$vrule('min_from nicht erreicht', ['manifest' => ['min_from' => '1.1.0']], [], 'version_zwischenschritt');
$vrule('min_from erreicht', ['manifest' => ['min_from' => '1.0.0']], [], 'OK');
// Erstes Release (Version = min_from, tools/release-sign.php): Versionsregeln entfallen, alles andere wird geprüft.
$zf = upd_package($u, ['version' => '1.0.0', 'manifest' => ['min_from' => '1.0.0']]);
$ck = new PackageChecker($releaseKeys, $rootKeys);
check('erstes Release: ohne Sonderfall abgelehnt (gleiche Version)', (static function () use ($ck, $zf) { try { $ck->check($zf, upd_ctx(['installed' => '0.0.0', 'max' => '0.0.0', 'revoke' => '0.0.0'])); return 'OK'; } catch (PackageRejected $e) { return $e->reason; } })() !== 'OK');
$ck->skipVersionRules = true;
check('erstes Release: mit skipVersionRules angenommen', (static function () use ($ck, $zf) { try { $ck->check($zf, upd_ctx(['installed' => '0.0.0', 'max' => '0.0.0', 'revoke' => '0.0.0'])); return 'OK'; } catch (PackageRejected $e) { return $e->reason; } })() === 'OK');
$zp2 = upd_package($u, ['version' => '1.0.0', 'manifest' => ['min_from' => '1.0.0', 'min_php' => '99.0']]);
check('erstes Release: PHP-Regel bleibt geprüft', (static function () use ($ck, $zp2) { try { $ck->check($zp2, upd_ctx()); return 'OK'; } catch (PackageRejected $e) { return $e->reason; } })() === 'php_version');
$vrule('revoke_below des Pakets über der eigenen Version', ['manifest' => ['revoke_below' => '2.0.0']], [], 'manifest_ungueltig');
$vrule('installierte Version unlesbar', [], ['installed' => 'abc'], 'version_unbekannt');
$vrule('VERSION-Datei weicht ab', ['files_add' => ['VERSION' => "1.9.9\n"]], [], 'version_widerspruch');
$vrule('Config.php weicht ab', ['files_add' => ['app/src/Config.php' => "<?php\nfinal class Config { public const VERSION = '1.9.9'; }\n"]], [], 'version_widerspruch');
$vrule('Config.php ohne Versionszeile', ['files_add' => ['app/src/Config.php' => "<?php\nfinal class Config {}\n"]], [], 'version_widerspruch');
$vrule('Kernstück public/index.php fehlt', ['files_add' => ['public/index.php' => null]], [], 'datei_fehlt');
check('Version::valid', Version::valid('1.2.3') && Version::valid('10.20.30-rc1') && Version::valid('1.0.0-dev') && !Version::valid('1.2') && !Version::valid('v1.2.3')
    && !Version::valid('1.2.3-') && !Version::valid('1.2.3 ') && !Version::valid("1.2.3\n") && !Version::valid('1.2.3-RC1') && !Version::valid('01234.0.0'));
check('Version::compare: -dev und -rc sind kleiner', Version::compare('1.0.0-rc1', '1.0.0') < 0 && Version::compare('1.0.0-dev', '1.0.0-rc1') < 0 && Version::compare('1.0.10', '1.0.9') > 0);

// --- 9. PHP, Erweiterungen, Einstellungen, Schema ---------------------------------------------------------------------------

$vrule2 = static fn(string $label, array $pkg, array $ctx, string $want) => upd_expect($label, $u, $pkg, $want, upd_ctx($ctx));
$vrule2('PHP zu alt', ['manifest' => ['min_php' => '99.0']], [], 'php_version');
$vrule2('PHP genau passend', ['manifest' => ['min_php' => '8.3']], ['php' => '8.3.0'], 'OK');
$vrule2('PHP knapp zu alt', ['manifest' => ['min_php' => '8.3.5']], ['php' => '8.3.4'], 'php_version');
$vrule2('Erweiterung fehlt', ['manifest' => ['extensions' => ['gibtesnicht']]], [], 'erweiterung_fehlt');
$vrule2('Erweiterung fehlt auf dem Server', ['manifest' => ['extensions' => ['zip']]], ['ext' => ['sodium']], 'erweiterung_fehlt');
$vrule2('neue Pflicht-Einstellung fehlt', ['manifest' => ['requires_env' => ['LK_NEU_PFLICHT']]], [], 'env_fehlt');
$vrule2('neue Pflicht-Einstellung vorhanden', ['manifest' => ['requires_env' => ['LK_NEU_PFLICHT']]], ['env' => ['LK_NEU_PFLICHT']], 'OK');
$vrule2('Datenbank neuer als das Paket', ['manifest' => ['schema_version' => 5]], ['schema' => 11], 'schema_zu_alt');
$vrule2('Paket mit neuerem Schema', ['manifest' => ['schema_version' => 12]], ['schema' => 11], 'OK');

// --- 10. Syntaxprüfung ----------------------------------------------------------------------------------------------------------

upd_expect('Syntaxfehler in app/', $u, $add('app/src/Kaputt.php', '<?php function {'), 'syntax');
upd_expect('Syntaxfehler in public/index.php', $u, ['files_add' => ['public/index.php' => '<?php if (']], 'syntax');
upd_expect('Syntaxfehler: unbalancierte Klammer', $u, $add('app/src/K2.php', "<?php\nclass A {\n"), 'syntax');
upd_expect('Syntaxfehler: ungültiges Token', $u, $add('app/src/K3.php', "<?php\n\$a = ;\n"), 'syntax');
upd_expect('Syntaxfehler: doppelte Klassenmerkmale', $u, $add('app/src/K4.php', "<?php\nfinal abstract class A {}\n"), 'syntax');
upd_expect('gültiges PHP mit Heredoc und match', $u, $add('app/src/Gut.php', "<?php\n\$x = match(1) { 1 => <<<T\nab\nT, default => 2 };\n"), 'OK');
upd_expect('PHP-Vorlage mit HTML', $u, $add('app/templates/ok.php', "<p><?php if (1): ?>ja<?php endif; ?></p>"), 'OK');

// --- 11. Wurzelsignatur bei geänderter Schlüsselliste ---------------------------------------------------------------------------

$changedKeys = ['files_add' => ['app/src/Update/PublicKey.php' => "<?php // neue Liste\n"]];
upd_expect('Schlüsselliste geändert ohne Wurzelsignatur', $u, $changedKeys, 'root_signatur_fehlt');
upd_expect('Schlüsselliste geändert, Wurzelsignatur gültig', $u, $changedKeys + ['rootsig' => 'ok'], 'OK');
upd_expect('Schlüsselliste geändert, Wurzelsignatur vom falschen Schlüssel', $u, $changedKeys + ['rootsig' => 'wrong'], 'root_signatur_ungueltig');
upd_expect('Schlüsselliste geändert, Release-Schlüssel als Wurzel', $u, $changedKeys + ['rootsig' => 'relkey'], 'root_signatur_ungueltig');
upd_expect('Schlüsselliste geändert, Wurzelsignatur ohne Vorsilbe', $u, $changedKeys + ['rootsig' => 'noprefix'], 'root_signatur_ungueltig');
upd_expect('Schlüsselliste geändert, Wurzelsignatur über anderes Manifest', $u, $changedKeys + ['rootsig' => 'othermanifest'], 'root_signatur_ungueltig');
upd_expect('Schlüsselliste geändert, Wurzel mit Release-Vorsilbe', $u, $changedKeys + ['rootsig' => 'releaseprefix'], 'root_signatur_ungueltig');
upd_expect('Schlüsselliste unverändert, überflüssige Wurzelsignatur stört nicht', $u, ['rootsig' => 'ok'], 'OK');
upd_expect('Stand der installierten Schlüsselliste unbekannt → Wurzelsignatur nötig', $u, [], 'root_signatur_fehlt', upd_ctx(['keyhash' => null]));
upd_expect('Paket ohne Schlüssellistendatei → Wurzelsignatur nötig', $u, ['files_add' => ['app/src/Update/PublicKey.php' => null]], 'root_signatur_fehlt');
upd_expect('Paket ohne Schlüssellistendatei, mit Wurzelsignatur', $u, ['files_add' => ['app/src/Update/PublicKey.php' => null], 'rootsig' => 'ok'], 'OK');
$rr = (new PackageChecker($releaseKeys, $rootKeys))->check(upd_package($u, $changedKeys + ['rootsig' => 'ok']), upd_ctx());
check('Ergebnis nennt die Wurzelsignatur', $rr->rootSigned === true);
$sigOnlyRoot = (new PackageChecker([], $rootKeys));
check('ohne Release-Schlüssel ist nichts gültig', (static function () use ($sigOnlyRoot, $u): bool {
    try {
        $sigOnlyRoot->check(upd_package($u), upd_ctx());
        return false;
    } catch (PackageRejected $e) {
        return $e->reason === 'signatur_ungueltig';
    }
})());

// --- 12. Manifest-Erzeugung und Werkzeug ------------------------------------------------------------------------------------------

$conf = json_decode((string) file_get_contents(__DIR__ . '/../tools/release-manifest.json'), true, 8, JSON_THROW_ON_ERROR);
$pk = $u . '/paket';
foreach (upd_files('1.1.0') as $p => $c) {
    @mkdir(dirname($pk . '/' . $p), 0777, true);
    file_put_contents($pk . '/' . $p, $c);
}
$mb = ManifestBuilder::build($pk, ['key_id' => 't-release'] + $conf, 11, '2026-12-18T10:00:00Z');
$mm = Manifest::parse($mb);
check('ManifestBuilder: Version aus VERSION, Dateien mit Prüfsumme', $mm->appVersion === '1.1.0' && $mm->files['app/src/App.php']['sha256'] === hash('sha256', upd_files('1.1.0')['app/src/App.php']) && count($mm->files) === count(upd_files('1.1.0')));
check('ManifestBuilder: Ausgabe ist wiederholbar', $mb === ManifestBuilder::build($pk, ['key_id' => 't-release'] + $conf, 11, '2026-12-18T10:00:00Z'));
check('release-manifest.json: Felder passen zum Manifest', array_keys($conf) === ['key_id', 'min_from', 'revoke_below', 'min_php', 'extensions', 'requires_env', 'backward_compatible_db']);
file_put_contents($pk . '/MANIFEST.json', 'alt');
check('ManifestBuilder: ein vorhandenes MANIFEST.json wird nicht mitgezählt', !isset(Manifest::parse(ManifestBuilder::build($pk, ['key_id' => 't-release'] + $conf, 11, '2026-12-18T10:00:00Z'))->files['MANIFEST.json']));
unlink($pk . '/MANIFEST.json');
file_put_contents($pk . '/app/.env', 'LK_APP_KEY=x');
check('ManifestBuilder: .env im Paketordner wird abgelehnt', (static function () use ($pk, $conf): bool {
    try {
        ManifestBuilder::build($pk, ['key_id' => 't-release'] + $conf, 11, '2026-12-18T10:00:00Z');
        return false;
    } catch (PackageRejected) {
        return true;
    }
})());
unlink($pk . '/app/.env');
symlink('/etc/passwd', $pk . '/app/link.txt');
check('ManifestBuilder: Symlink im Paketordner wird abgelehnt', (static function () use ($pk, $conf): bool {
    try {
        ManifestBuilder::build($pk, ['key_id' => 't-release'] + $conf, 11, '2026-12-18T10:00:00Z');
        return false;
    } catch (\RuntimeException) {
        return true;
    }
})());
unlink($pk . '/app/link.txt');

// Werkzeug tools/release-sign.php: Wegwerf-Schlüssel in einem Ordner außerhalb des Repositories, Passphrase aus Datei
$tool = static function (array $args, array $env = []) use ($u): array {
    $cmd = array_merge([PHP_BINARY, __DIR__ . '/../tools/release-sign.php'], $args);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, __DIR__ . '/..', $env + ['PATH' => getenv('PATH') ?: '/usr/bin', 'HOME' => $u]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    $rc = proc_close($p);
    return [$rc, $out, $err];
};
$kd = $u . '/schluessel';
$pf = $u . '/pass.txt';
file_put_contents($pf, "Wegwerf-Passphrase-123\n");
chmod($pf, 0600);
$env = ['LK_SIGN_DIR' => $kd];
[$rc, $out, $err] = $tool(['keygen', 'release', 'w-release', '--passfile', $pf], $env);
check('Werkzeug: keygen legt eine Schlüsseldatei an', $rc === 0 && is_file($kd . '/w-release.key'));
check('Werkzeug: Schlüsseldatei nur für den Besitzer lesbar', (fileperms($kd . '/w-release.key') & 0077) === 0);
$kj = json_decode((string) file_get_contents($kd . '/w-release.key'), true);
check('Werkzeug: öffentlicher Schlüssel wird ausgegeben, privater nicht', str_contains($out, $kj['public']) && !str_contains($out . $err, 'secret') && strlen(base64_decode($kj['secret_enc'])) > 64);
$plainSecret = '';
check('Werkzeug: Geheimschlüssel steht nicht im Klartext in der Datei', !str_contains((string) file_get_contents($kd . '/w-release.key'), $plainSecret ?: "\0\0") && !isset($kj['secret']));
[$rc2, , $err2] = $tool(['keygen', 'release', 'w-release', '--passfile', $pf], $env);
check('Werkzeug: vorhandener Schlüssel wird nicht überschrieben', $rc2 !== 0 && str_contains($err2, 'nichts wird überschrieben'));
[$rc3, , $err3] = $tool(['keygen', 'release', 'x1', '--passfile', $pf], ['LK_SIGN_DIR' => __DIR__ . '/../dist/schluessel']);
check('Werkzeug: Schlüsselordner im Repository wird abgelehnt', $rc3 !== 0 && str_contains($err3, 'Repository') && !is_dir(__DIR__ . '/../dist/schluessel'));
$pfIn = __DIR__ . '/../dist/pass-test.txt';
@mkdir(dirname($pfIn), 0777, true);
file_put_contents($pfIn, "Wegwerf-Passphrase-123\n");
chmod($pfIn, 0600);
[$rc4, , $err4] = $tool(['keygen', 'release', 'x2', '--passfile', $pfIn], $env);
unlink($pfIn);
check('Werkzeug: Passphrase-Datei im Repository wird abgelehnt', $rc4 !== 0 && str_contains($err4, 'Repository'));
$pfOpen = $u . '/pass-offen.txt';
file_put_contents($pfOpen, "Wegwerf-Passphrase-123\n");
chmod($pfOpen, 0644);
[$rc5, , $err5] = $tool(['keygen', 'release', 'x3', '--passfile', $pfOpen], $env);
check('Werkzeug: für andere lesbare Passphrase-Datei wird abgelehnt', $rc5 !== 0 && str_contains($err5, 'lesbar'));
$pfShort = $u . '/pass-kurz.txt';
file_put_contents($pfShort, "kurz\n");
chmod($pfShort, 0600);
[$rc6, , $err6] = $tool(['keygen', 'release', 'x4', '--passfile', $pfShort], $env);
check('Werkzeug: zu kurze Passphrase wird abgelehnt', $rc6 !== 0 && str_contains($err6, 'kurz'));
check('Werkzeug: ohne Terminal und ohne Datei keine Passphrase-Abfrage', ($tool(['keygen', 'release', 'x5'], $env)[0] ?? 0) !== 0);
// Paket bauen, Manifest erzeugen, signieren, vom Prüfer annehmen lassen
$pk2 = $u . '/paket2';
foreach (upd_files('1.1.0') as $p => $c) {
    @mkdir(dirname($pk2 . '/' . $p), 0777, true);
    file_put_contents($pk2 . '/' . $p, $c);
}
$confW = $conf;
$confW['key_id'] = 'w-release';
$confDir = $u . '/conf-test'; // das Werkzeug liest tools/release-manifest.json; für den Test mit eigener key_id Manifest selbst bauen
file_put_contents($pk2 . '/MANIFEST.json', ManifestBuilder::build($pk2, $confW, 11, '2026-12-18T10:00:00Z'));
$zp = $u . '/echt.zip';
$z = new ZipArchive();
$z->open($zp, ZipArchive::CREATE);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pk2, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $z->addFile($f->getPathname(), 'lichtkammer-1.1.0/' . substr($f->getPathname(), strlen($pk2) + 1));
}
$z->close();
[$rs, $so, $se] = $tool(['sign', $zp, '--key', $kd . '/w-release.key', '--passfile', $pf, '--selbst-pruefen'], $env);
check('Werkzeug: sign hängt die Signatur an und schreibt die Prüfsumme', $rs === 0 && str_contains($so, 'Signiert mit w-release') && is_file($zp . '.sha256') && trim((string) file_get_contents($zp . '.sha256')) === hash_file('sha256', $zp) . '  echt.zip');
$wKeys = ['w-release' => $kj['public']];
$okTool = (new PackageChecker($wKeys, $rootKeys))->check($zp, upd_ctx());
check('Prüfer nimmt das mit dem Werkzeug signierte Paket an', $okTool->version() === '1.1.0' && $okTool->signedBy === 'w-release');
check('Prüfer lehnt dasselbe Paket mit anderer Schlüsselliste ab', (static function () use ($zp, $releaseKeys, $rootKeys): bool {
    try {
        (new PackageChecker($releaseKeys, $rootKeys))->check($zp, upd_ctx());
        return false;
    } catch (PackageRejected $e) {
        return $e->reason === 'signatur_ungueltig';
    }
})());
check('Werkzeug: Geheimschlüssel erscheint nirgends in der Ausgabe', !str_contains($so . $se, $kj['secret_enc']));
$pfWrong = $u . '/pass-falsch.txt';
file_put_contents($pfWrong, "Eine-andere-Passphrase\n");
chmod($pfWrong, 0600);
[$rw, , $ew] = $tool(['sign', $zp, '--key', $kd . '/w-release.key', '--passfile', $pfWrong, '--selbst-pruefen'], $env);
check('Werkzeug: falsche Passphrase wird abgelehnt', $rw !== 0 && str_contains($ew, 'Falsche Passphrase'));
[$rk] = $tool(['sign', $zp, '--key', $kd . '/gibt-es-nicht.key', '--passfile', $pf, '--selbst-pruefen'], $env);
check('Werkzeug: fehlende Schlüsseldatei wird abgelehnt', $rk !== 0);
// key_id im Manifest passt nicht zum Schlüssel
[$rg, , $eg] = $tool(['keygen', 'release', 'andere-id', '--passfile', $pf], $env);
[$rm, , $em] = $tool(['sign', $zp, '--key', $kd . '/andere-id.key', '--passfile', $pf, '--selbst-pruefen'], $env);
check('Werkzeug: key_id des Manifests muss zum Schlüssel passen', $rg === 0 && $rm !== 0 && str_contains($em, 'key_id'));
// Wurzelsignatur
[$rr1] = $tool(['keygen', 'root', 'w-wurzel', '--passfile', $pf], $env);
[$rr2, $ro] = $tool(['sign', $zp, '--key', $kd . '/w-release.key', '--root-key', $kd . '/w-wurzel.key', '--passfile', $pf, '--selbst-pruefen'], $env);
$rkj = json_decode((string) file_get_contents($kd . '/w-wurzel.key'), true);
$withRoot = (new PackageChecker($wKeys, ['w-wurzel' => $rkj['public']]));
$changed = upd_ctx(['keyhash' => hash('sha256', 'andere Liste')]);
check('Werkzeug: Wurzelsignatur wird angehängt und vom Prüfer verlangt und angenommen', $rr1 === 0 && $rr2 === 0 && $withRoot->check($zp, $changed)->rootSigned === true);
// Fable-Prüfung: eigene Passphrase für den Wurzelschlüssel (--root-passfile); dieselbe Datei reicht dann nicht mehr
$pfRoot = $u . '/pass-wurzel.txt';
file_put_contents($pfRoot, "Andere-Wurzel-Passphrase-456\n");
chmod($pfRoot, 0600);
[$rs1] = $tool(['keygen', 'root', 'w-wurzel2', '--passfile', $pfRoot], $env);
[$rs2, , $es2] = $tool(['sign', $zp, '--key', $kd . '/w-release.key', '--root-key', $kd . '/w-wurzel2.key', '--passfile', $pf, '--selbst-pruefen'], $env);
[$rs3] = $tool(['sign', $zp, '--key', $kd . '/w-release.key', '--root-key', $kd . '/w-wurzel2.key', '--passfile', $pf, '--root-passfile', $pfRoot, '--selbst-pruefen'], $env);
check('Werkzeug: Wurzelschlüssel mit eigener Passphrase: mit der Release-Passphrase nicht zu öffnen, mit --root-passfile ja', $rs1 === 0 && $rs2 !== 0 && str_contains($es2, 'Falsche Passphrase') && $rs3 === 0);

// F7 (Bericht 54): sign prüft das fertige Zip mit dem PackageChecker; bei Ablehnung bleibt das Zip unverändert
$zf = $u . '/f7.zip';
copy($u . '/echt.zip', $zf);
$za = new ZipArchive();
$za->open($zf);
$za->deleteName('lichtkammer-1.1.0/MANIFEST.sig');
$za->deleteName('lichtkammer-1.1.0/MANIFEST.root.sig');
$za->close();
$before = hash_file('sha256', $zf);
[$f1, , $fe1] = $tool(['sign', $zf, '--key', $kd . '/w-release.key', '--passfile', $pf], $env);
check('F7: ohne --selbst-pruefen prüft sign gegen PublicKey.php (Platzhalter) und lehnt ab, Zip unverändert, keine Prüfsumme',
    $f1 !== 0 && str_contains($fe1, 'Der Prüfer lehnt das fertige Paket ab') && hash_file('sha256', $zf) === $before && !is_file($zf . '.signiert-tmp'));
// Paket mit veraltetem Manifest (Datei nach dem Manifest geändert)
$za = new ZipArchive();
$za->open($zf);
$za->addFromString('lichtkammer-1.1.0/app/neu-nach-manifest.txt', 'x');
$za->addFromString('lichtkammer-1.1.0/app/src/Config.php', '<?php // geändert nach dem Manifest');
$za->close();
$before = hash_file('sha256', $zf);
[$f2, , $fe2] = $tool(['sign', $zf, '--key', $kd . '/w-release.key', '--passfile', $pf, '--selbst-pruefen'], $env);
check('F7: veraltetes Manifest wird beim Signieren abgelehnt und nicht signiert', $f2 !== 0 && str_contains($fe2, 'lehnt das fertige Paket ab') && hash_file('sha256', $zf) === $before);
$za = new ZipArchive();
$za->open($zf);
check('F7: abgelehntes Zip enthält keine Signatur', $za->locateName('lichtkammer-1.1.0/MANIFEST.sig') === false);
$za->close();
// Entscheidung 19.12.2026 (Bericht 54 F3, Option A): Wurzelsignatur auch für den Vertrauenskern (Update-Klassen, index.php, bootstrap.php)
$coreOld = [
    'app/src/Update/PublicKey.php' => hash('sha256', UPD_KEYFILE),
    'public/index.php' => hash('sha256', upd_files('1.1.0')['public/index.php']),
];
$chk = new PackageChecker($releaseKeys, $rootKeys);
$coreCode = static function (array $o, array $core) use ($chk, $u): string {
    try {
        $chk->check(upd_package($u, ['version' => '1.1.0'] + $o), upd_ctx(['installed' => '1.0.0', 'coreHashes' => $core]));
        return 'OK';
    } catch (PackageRejected $e) {
        return $e->reason;
    }
};
$newUpd = ['files_add' => ['app/src/Update/Updater.php' => "<?php\n// neuer Updater\n"]];
check('Vertrauenskern: gleiche Kerndateien → keine Wurzelsignatur nötig', $coreCode([], $coreOld) === 'OK');
check('Vertrauenskern: geänderte index.php ohne Wurzelsignatur → abgelehnt', $coreCode(['files_add' => ['public/index.php' => "<?php\n// anders\n"]], $coreOld) === 'root_signatur_fehlt');
check('Vertrauenskern: neue Update-Klasse ohne Wurzelsignatur → abgelehnt', $coreCode($newUpd, $coreOld) === 'root_signatur_fehlt');
check('Vertrauenskern: geänderte bootstrap.php ohne Wurzelsignatur → abgelehnt', $coreCode(['files_add' => ['app/bootstrap.php' => "<?php\n"]], $coreOld) === 'root_signatur_fehlt');
check('Vertrauenskern: entfernte Update-Klasse ohne Wurzelsignatur → abgelehnt', $coreCode([], $coreOld + ['app/src/Update/Gone.php' => str_repeat('a', 64)]) === 'root_signatur_fehlt');
check('Vertrauenskern: geänderter Kern mit gültiger Wurzelsignatur → angenommen', $coreCode($newUpd + ['rootsig' => 'ok'], $coreOld) === 'OK');
check('Vertrauenskern: geänderter Kern mit falscher Wurzelsignatur → abgelehnt', $coreCode($newUpd + ['rootsig' => 'wrong'], $coreOld) === 'root_signatur_ungueltig');
check('Vertrauenskern: Release-Schlüssel allein ersetzt die Wurzelsignatur nicht', $coreCode($newUpd + ['rootsig' => 'relkey'], $coreOld) === 'root_signatur_ungueltig');
// Manifest-Befehl
$pk3 = $u . '/paket3';
foreach (upd_files('1.1.0') as $p => $c) {
    @mkdir(dirname($pk3 . '/' . $p), 0777, true);
    file_put_contents($pk3 . '/' . $p, $c);
}
[$rman, $oman] = $tool(['manifest', $pk3, '2026-12-18T10:00:00Z']);
check('Werkzeug: manifest schreibt ein gültiges MANIFEST.json (key_id aus der Konfiguration)', $rman === 0 && Manifest::parse((string) file_get_contents($pk3 . '/MANIFEST.json'))->keyId === $conf['key_id']
    && Manifest::parse((string) file_get_contents($pk3 . '/MANIFEST.json'))->schemaVersion === count(\Lichtkammer\Auth\Schema::migrations()));
@rmdir(__DIR__ . '/../dist');

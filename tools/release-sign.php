<?php
declare(strict_types=1);

/**
 * Werkzeug für Update-Pakete (Entwurf 15, Abschnitt 10): Schlüssel erzeugen, Manifest bauen, Paket signieren.
 * Aufruf nur über tools/release-sign.sh. Der private Schlüssel wird nie ausgegeben, nie im Repository abgelegt und
 * liegt nur verschlüsselt (Passphrase, Argon2id) in einer Datei außerhalb des Repositories.
 *
 *   keygen <release|root> <key_id>      neues Schlüsselpaar; Datei <key_id>.key im Schlüsselordner
 *   manifest <Paketordner> <ISO-Zeit>   schreibt <Paketordner>/MANIFEST.json (braucht keinen Schlüssel)
 *   sign <zip> --key DATEI [--root-key DATEI] [--vorgaenger ZIP] [--selbst-pruefen]
 *        hängt MANIFEST.sig (und MANIFEST.root.sig) an das Zip und prüft das fertige Zip mit dem PackageChecker
 *        (Bericht 54 F7), so wie es eine Installation täte: gegen die festen Schlüssel aus PublicKey.php. Abgelehnt = Abbruch,
 *        das Zip bleibt unverändert. --vorgaenger <Zip der Vorgängerversion> prüft zusätzlich, ob die Wurzelsignatur nötig
 *        ist (Schlüsselliste oder Vertrauenskern geändert); ohne ihn nur ein Hinweis. --selbst-pruefen nimmt statt PublicKey.php
 *        die öffentlichen Teile der Signierschlüssel (nur Tests).
 * Passphrase: verdeckte Eingabe oder --passfile DATEI (Datei außerhalb des Repositories, Rechte 600).
 * Schlüsselordner: $LK_SIGN_DIR oder ~/.lichtkammer-update
 */

require __DIR__ . '/../app/bootstrap.php';

use Lichtkammer\Auth\Schema;
use Lichtkammer\Update\Manifest;
use Lichtkammer\Update\ManifestBuilder;
use Lichtkammer\Update\Context;
use Lichtkammer\Update\PackageChecker;
use Lichtkammer\Update\PackageRejected;
use Lichtkammer\Update\PublicKey;
use Lichtkammer\Update\Signature;
use Lichtkammer\Update\TrustCore;
use Lichtkammer\Update\Version;

const KEY_FORMAT = 1;

function fail(string $m): never
{
    fwrite(STDERR, "Abbruch: $m\n");
    exit(1);
}

$repo = realpath(__DIR__ . '/..') ?: fail('Repository nicht gefunden.');

/** Liegt der Pfad im Repository? (auch wenn die Datei noch nicht existiert) */
function inRepo(string $path, string $repo): bool
{
    $dir = realpath(dirname($path));
    $full = ($dir === false ? $path : $dir . '/' . basename($path));
    return $full === $repo || str_starts_with($full . '/', $repo . '/');
}

function keyDir(string $repo): string
{
    $d = getenv('LK_SIGN_DIR') ?: ((getenv('HOME') ?: '') . '/.lichtkammer-update');
    if ($d === '/.lichtkammer-update' || $d === '') {
        fail('Kein Schlüsselordner (LK_SIGN_DIR oder HOME setzen).');
    }
    if (inRepo($d . '/x', $repo)) {
        fail('Der Schlüsselordner darf nicht im Repository liegen.');
    }
    if (!is_dir($d) && !mkdir($d, 0700, true)) {
        fail('Schlüsselordner nicht anlegbar.');
    }
    chmod($d, 0700);
    return $d;
}

/** Passphrase aus Datei oder verdeckter Eingabe; kommt nie in eine Ausgabe oder Befehlszeile. */
function passphrase(?string $passfile, string $repo, bool $twice, string $label = 'Passphrase: '): string
{
    if ($passfile !== null) {
        if (inRepo($passfile, $repo)) {
            fail('Die Passphrase-Datei darf nicht im Repository liegen.');
        }
        if (!is_file($passfile) || (fileperms($passfile) & 0077) !== 0) {
            fail('Passphrase-Datei fehlt oder ist für andere lesbar (Rechte 600 nötig).');
        }
        $p = rtrim((string) file_get_contents($passfile), "\r\n");
    } else {
        if (!function_exists('posix_isatty') || !posix_isatty(STDIN)) {
            fail('Keine Eingabe möglich: Terminal nötig (docker run -it) oder --passfile benutzen.');
        }
        $ask = static function (string $label): string {
            fwrite(STDERR, $label);
            shell_exec('stty -echo');
            $l = fgets(STDIN);
            shell_exec('stty echo');
            fwrite(STDERR, "\n");
            return rtrim((string) $l, "\r\n");
        };
        $p = $ask($label);
        if ($twice && $ask('Noch einmal: ') !== $p) {
            fail('Die Eingaben stimmen nicht überein.');
        }
    }
    if (strlen($p) < 12) {
        fail('Passphrase zu kurz (mindestens 12 Zeichen).');
    }
    return $p;
}

/** @return array{key_id:string,public:string,secret:string} */
function loadKey(string $file, string $pass): array
{
    $j = json_decode((string) @file_get_contents($file), true);
    if (!is_array($j) || ($j['v'] ?? 0) !== KEY_FORMAT) {
        fail('Schlüsseldatei unlesbar.');
    }
    $salt = base64_decode((string) $j['salt'], true);
    $nonce = base64_decode((string) $j['nonce'], true);
    $ct = base64_decode((string) $j['secret_enc'], true);
    if ($salt === false || $nonce === false || $ct === false) {
        fail('Schlüsseldatei beschädigt.');
    }
    $k = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pass, $salt, (int) $j['ops'], (int) $j['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    $sk = sodium_crypto_secretbox_open($ct, $nonce, $k);
    sodium_memzero($k);
    if ($sk === false || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
        fail('Falsche Passphrase.');
    }
    return ['key_id' => (string) $j['key_id'], 'public' => (string) $j['public'], 'secret' => $sk];
}

/**
 * Prüft das fertige Zip wie eine Installation (Bericht 54 F7).
 * Der Stand der "installierten" Version kommt aus dem Manifest (min_from) und, falls gegeben, aus dem Vorgänger-Zip.
 * @throws PackageRejected
 */
function checkFinished(string $zipFile, Manifest $m, string $relPub, ?string $rootPub, array $opt, string $repo): void
{
    $self = isset($opt['selbst-pruefen']);
    $checker = $self
        ? new PackageChecker([$m->keyId => $relPub], $rootPub !== null ? ['selbst-wurzel' => $rootPub] : [])
        : PackageChecker::standard();
    $keyHash = null;
    $core = null;
    $tmp = null;
    if (isset($opt['vorgaenger'])) {
        $pz = new ZipArchive();
        if (!is_file($opt['vorgaenger']) || $pz->open($opt['vorgaenger']) !== true) {
            fail('--vorgaenger: Zip nicht lesbar.');
        }
        $tmp = sys_get_temp_dir() . '/lk-vorgaenger-' . bin2hex(random_bytes(6));
        mkdir($tmp, 0700);
        $pz->extractTo($tmp); // eigenes, vertrauenswürdiges Release-Zip
        $pz->close();
        $dirs = glob($tmp . '/*', GLOB_ONLYDIR) ?: [];
        if (count($dirs) !== 1) {
            fail('--vorgaenger: unerwarteter Aufbau.');
        }
        $h = @hash_file('sha256', $dirs[0] . '/app/src/Update/PublicKey.php');
        $keyHash = $h === false ? null : $h;
        $core = TrustCore::installed($dirs[0] . '/app', $dirs[0] . '/public/index.php');
    } else {
        // Ohne Vorgänger gilt die Schlüsselliste des neuen Pakets als „unverändert“; ob die Wurzelsignatur nötig ist, bleibt offen.
        $z = new ZipArchive();
        $z->open($zipFile);
        $kf = $z->getFromName(explode('/', (string) $z->getNameIndex(0))[0] . '/app/src/Update/PublicKey.php');
        $z->close();
        $keyHash = $kf === false ? null : hash('sha256', $kf);
        fwrite(STDERR, "Hinweis: ohne --vorgaenger <Zip der Vorgängerversion> bleibt offen, ob die Wurzelsignatur nötig ist (Schlüsselliste, Vertrauenskern).\n");
    }
    $min = $m->minFrom;
    $ctx = new Context(
        Version::compare($m->appVersion, $min) > 0 ? $min : '0.0.0',
        '0.0.0',
        '0.0.0',
        PHP_VERSION,
        array_unique(array_merge(array_map('strtolower', get_loaded_extensions()), $m->extensions)),
        $m->requiresEnv,
        $m->schemaVersion,
        $keyHash,
        $core,
    );
    try {
        // Erstes Release (Version = min_from): die Versionsregeln sind nicht prüfbar, alles andere (Signatur, Inhalt, Dateien) schon.
        if (Version::compare($m->appVersion, $min) === 0) {
            $checker->skipVersionRules = true;
            fwrite(STDERR, "Hinweis: Version gleich min_from, Versionsregeln nicht prüfbar; das Paket wird sonst vollständig geprüft.\n");
        }
        $r = $checker->check($zipFile, $ctx);
    } finally {
        if ($tmp !== null) {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }
    echo "Prüfer: Paket {$r->version()} angenommen (signiert von {$r->signedBy}" . ($r->rootSigned ? ', Wurzelsignatur geprüft' : '') . ", {$r->totalBytes} Byte).\n";
}

$args = array_slice($argv, 1);
$cmd = array_shift($args);
$opt = [];
$pos = [];
while ($args) {
    $a = array_shift($args);
    if ($a === '--selbst-pruefen') {
        $opt['selbst-pruefen'] = '1';
    } elseif (str_starts_with($a, '--')) {
        $opt[substr($a, 2)] = array_shift($args) ?? fail("Wert für $a fehlt.");
    } else {
        $pos[] = $a;
    }
}

switch ($cmd) {
    case 'keygen':
        [$role, $id] = $pos + [null, null];
        if (!in_array($role, ['release', 'root'], true) || !is_string($id) || preg_match('/^[a-z0-9._-]{1,40}$/D', $id) !== 1) {
            fail('keygen <release|root> <key_id>   (key_id: a-z 0-9 . _ -)');
        }
        $file = keyDir($repo) . '/' . $id . '.key';
        if (file_exists($file)) {
            fail("$file gibt es schon; nichts wird überschrieben.");
        }
        $pass = passphrase($opt['passfile'] ?? null, $repo, !isset($opt['passfile']));
        $kp = sodium_crypto_sign_keypair();
        $sk = sodium_crypto_sign_secretkey($kp);
        $pk = sodium_crypto_sign_publickey($kp);
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;
        $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE;
        $k = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pass, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
        $blob = json_encode(['v' => KEY_FORMAT, 'role' => $role, 'key_id' => $id, 'public' => base64_encode($pk),
            'salt' => base64_encode($salt), 'nonce' => base64_encode($nonce), 'ops' => $ops, 'mem' => $mem,
            'secret_enc' => base64_encode(sodium_crypto_secretbox($sk, $nonce, $k))], JSON_THROW_ON_ERROR) . "\n";
        $old = umask(0177);
        file_put_contents($file, $blob);
        umask($old);
        sodium_memzero($sk);
        sodium_memzero($kp);
        sodium_memzero($k);
        sodium_memzero($pass);
        echo "Schlüssel angelegt: $file (verschlüsselt, nie weitergeben, getrennt sichern)\n";
        echo "Öffentlicher Teil für app/src/Update/PublicKey.php ($role):\n    '$id' => '" . base64_encode($pk) . "',\n";
        break;

    case 'manifest':
        [$dir, $at] = $pos + [null, null];
        if (!is_string($dir) || !is_dir($dir) || !is_string($at)) {
            fail('manifest <Paketordner> <ISO-Zeit, z. B. 2026-12-18T10:00:00Z>');
        }
        $conf = json_decode((string) file_get_contents(__DIR__ . '/release-manifest.json'), true, 8, JSON_THROW_ON_ERROR);
        $bytes = ManifestBuilder::build($dir, $conf, count(Schema::migrations()), $at);
        Manifest::parse($bytes); // das Ergebnis muss den eigenen Regeln genügen
        file_put_contents(rtrim($dir, '/') . '/MANIFEST.json', $bytes);
        echo "MANIFEST.json geschrieben (" . strlen($bytes) . " Byte)\n";
        break;

    case 'sign':
        $zipPath = $pos[0] ?? fail('sign <zip> --key DATEI [--root-key DATEI]');
        $keyFile = $opt['key'] ?? fail('--key fehlt.');
        $pass = passphrase($opt['passfile'] ?? null, $repo, false);
        $key = loadKey($keyFile, $pass);
        // Fable-Prüfung (Bericht 54): Der Wurzelschlüssel hat eine EIGENE Passphrase. Sonst öffnet eine Passphrase beide Schlüssel,
        // und der Wurzelschlüssel (offline gedacht) wäre kein zweites Geheimnis. Ohne Terminal: --root-passfile; nur bei
        // --passfile ohne --root-passfile (Tests, Notfall) gilt dieselbe Passphrase, mit Hinweis.
        $root = null;
        if (isset($opt['root-key'])) {
            if (isset($opt['root-passfile'])) {
                $rootPass = passphrase($opt['root-passfile'], $repo, false);
            } elseif (isset($opt['passfile'])) {
                fwrite(STDERR, "Hinweis: Wurzelschlüssel mit derselben Passphrase-Datei geöffnet; besser --root-passfile mit eigener Passphrase.\n");
                $rootPass = $pass;
            } else {
                $rootPass = passphrase(null, $repo, false, 'Passphrase des Wurzelschlüssels: ');
            }
            $root = loadKey($opt['root-key'], $rootPass);
        }
        $zip = new ZipArchive();
        if (!is_file($zipPath) || $zip->open($zipPath) !== true) {
            fail('Zip nicht lesbar.');
        }
        $top = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $top = explode('/', (string) $zip->getNameIndex($i))[0];
            break;
        }
        $mBytes = $top !== null ? $zip->getFromName($top . '/MANIFEST.json') : false;
        if ($mBytes === false) {
            fail('MANIFEST.json fehlt im Zip (zuerst "manifest" ausführen und neu packen).');
        }
        $m = Manifest::parse($mBytes);
        if ($m->keyId !== $key['key_id']) {
            fail("Das Manifest nennt key_id {$m->keyId}, der Schlüssel heißt {$key['key_id']} (tools/release-manifest.json).");
        }
        $sig = Signature::sign(Signature::PREFIX_RELEASE, $mBytes, $key['secret']);
        if (!Signature::verify(Signature::PREFIX_RELEASE, $mBytes, $sig, $key['public'])) {
            fail('Eigene Gegenprobe der Signatur schlug fehl.');
        }
        $work = $zipPath . '.signiert-tmp';
        if (!copy($zipPath, $work)) {
            fail('Arbeitskopie nicht anlegbar.');
        }
        $zip->close();
        $zip = new ZipArchive();
        if ($zip->open($work) !== true) {
            fail('Arbeitskopie nicht lesbar.');
        }
        $zip->addFromString($top . '/MANIFEST.sig', $sig, ZipArchive::FL_OVERWRITE);
        if ($root !== null) {
            $rs = Signature::sign(Signature::PREFIX_ROOT, $mBytes, $root['secret']);
            $zip->addFromString($top . '/MANIFEST.root.sig', $rs, ZipArchive::FL_OVERWRITE);
        }
        $zip->close();
        sodium_memzero($key['secret']);
        // F7: Das fertige Zip durch den Prüfer der Installationen schicken; bei Ablehnung nichts übernehmen.
        try {
            checkFinished($work, $m, $key['public'], $root['public'] ?? null, $opt, $repo);
        } catch (PackageRejected $e) {
            @unlink($work);
            fail("Der Prüfer lehnt das fertige Paket ab: {$e->reason} ({$e->detail}). Das Zip bleibt unverändert; nichts wird freigegeben.");
        }
        if (!rename($work, $zipPath)) {
            @unlink($work);
            fail('Signiertes Zip nicht übernehmbar.');
        }
        $sum = hash_file('sha256', $zipPath);
        file_put_contents($zipPath . '.sha256', $sum . '  ' . basename($zipPath) . "\n");
        echo "Signiert mit {$key['key_id']}" . ($root ? " und Wurzelschlüssel {$root['key_id']}" : '') . ".\nSHA-256: $sum\n";
        break;

    default:
        fail('Befehle: keygen, manifest, sign (siehe Kopf der Datei).');
}

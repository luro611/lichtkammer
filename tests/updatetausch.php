<?php
declare(strict_types=1);

// Update im Admin, Block 2 (Entwurf 15, 10.10 T1 bis T6, A1 bis A4, Z1, Z2, D1): entpacken, sichern, tauschen, zurückstellen.
// Echte Verzeichnisbäume in einem temporären Ordner; Abbrüche werden über den Fehlerhaken des Updaters an jedem Schritt erzwungen.
// Die Hilfen upd_package(), upd_ctx() usw. kommen aus tests/update.php (muss vorher geladen sein).

use Lichtkammer\Update\HtaccessBlock;
use Lichtkammer\Update\Maintenance;
use Lichtkammer\Update\PackageRejected;
use Lichtkammer\Update\UpdateFailed;
use Lichtkammer\Update\Updater;

if (!function_exists('upd_package')) {
    return;
}
global $releaseKeys, $rootKeys;

$tw = lk_new_tmp($tmp, 'tausch');
const TW_HT_CUR = "# Hoster: PHP 8.3\nAddHandler x-php83 .php\n# BEGIN Lichtkammer\nOLDRULES\n# END Lichtkammer\n# Betreiber\nHeader set X-Foo bar\n";
const TW_HT_NEW = "# BEGIN Lichtkammer\nNEWRULES\n# END Lichtkammer\n";
const TW_T0 = 1_800_000_000;

// --- Hilfen ---------------------------------------------------------------------------------------------

/** @return array<string,string> Pfad => SHA-256 aller Dateien unter $dir (auch Punktdateien) */
function tw_snap(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $out[substr($f->getPathname(), strlen($dir) + 1)] = hash_file('sha256', $f->getPathname());
        }
    }
    ksort($out);
    return $out;
}

function tw_rrm(string $d): void
{
    exec('rm -rf ' . escapeshellarg($d));
}

/** Pakete einmal bauen (unabhängig vom Ordner). @return array{old:string,new:string} */
function tw_packages(string $dir, array $newOpt = []): array
{
    $old = upd_package($dir, ['version' => '1.0.0', 'files_add' => [
        'app/bootstrap.php' => "<?php\n", 'public/assets/js/old.js' => "old();\n", 'app/src/Gone.php' => "<?php\n// wird entfernt\n", 'public/.htaccess' => TW_HT_CUR,
    ]]);
    $new = upd_package($dir, $newOpt + ['version' => '1.1.0', 'files_add' => [
        'app/bootstrap.php' => "<?php\n", 'public/.htaccess' => TW_HT_NEW, 'public/assets/js/new.js' => "neu();\n", 'public/assets/css/app.css' => "a{color:blue}\n",
        'app/src/Extra.php' => "<?php\n// neu\n",
    ]]);
    return ['old' => $old, 'new' => $new];
}

/** Installiert den alten Stand (aus dem Paket 1.0.0) so wie auf all-inkl: public/ im Webroot, app/ darin. @return array<string,mixed> */
function tw_env(string $base, string $oldZip): array
{
    $web = $base . '/web';
    $data = $base . '/data';
    mkdir($web, 0755, true);
    mkdir($data . '/site', 0700, true);
    $z = new ZipArchive();
    $z->open($oldZip);
    $root = 'lichtkammer-1.0.0/';
    for ($i = 0; $i < $z->numFiles; $i++) {
        $n = (string) $z->getNameIndex($i);
        $rel = substr($n, strlen($root));
        if ($rel === '' || str_ends_with($rel, '/')) {
            continue;
        }
        if (str_starts_with($rel, 'app/') || str_starts_with($rel, 'public/')) {
            $dest = str_starts_with($rel, 'public/') ? $web . '/' . substr($rel, 7) : $web . '/' . $rel;
        } elseif ($rel === 'MANIFEST.json' || $rel === 'MANIFEST.sig') {
            $dest = $web . '/app/' . $rel;
        } else {
            continue;
        }
        @mkdir(dirname($dest), 0755, true);
        file_put_contents($dest, (string) $z->getFromName($n));
    }
    $z->close();
    file_put_contents($web . '/app/.env', "LK_APP_KEY=geheim-123\n");
    chmod($web . '/app/.env', 0600);
    mkdir($web . '/app/eigen', 0755);
    file_put_contents($web . '/app/eigen/notiz.txt', "meine Notiz\n");
    file_put_contents($web . '/.htaccess', TW_HT_CUR);
    $pdo = new PDO('sqlite:' . $data . '/lichtkammer.sqlite');
    $pdo->exec('CREATE TABLE t(a TEXT); INSERT INTO t VALUES (\'daten\')');
    $pdo = null;
    $tm = new stdClass();
    $tm->t = TW_T0;
    return ['web' => $web, 'data' => $data, 'app' => $web . '/app', 'tm' => $tm, 'base' => $base];
}

function tw_updater(array $e, ?Closure $fault = null): Updater
{
    global $releaseKeys, $rootKeys;
    $tm = $e['tm'];
    $u = new Updater($e['app'], $e['web'], $e['data'], $releaseKeys, $rootKeys, static fn (): int => $tm->t);
    $u->fault = $fault;
    return $u;
}

/** @return array{0:string,1:Updater} */
function tw_full(array $e, string $zip): array
{
    $u = tw_updater($e);
    $id = $u->prepare($zip, upd_ctx());
    $u->backup($id);
    $u->swap($id);
    return [$id, $u];
}

function tw_throws(callable $f): string
{
    try {
        $f();
        return 'OK';
    } catch (UpdateFailed $x) {
        return $x->reason;
    } catch (PackageRejected $x) {
        return 'P:' . $x->reason;
    }
}

function tw_new_env(string $base, array $pk): array
{
    static $n = 0;
    return tw_env($base . '/e' . (++$n), $pk['old']);
}

mkdir($tw . '/pk', 0755);
$pk = tw_packages($tw . '/pk');
$ctxOk = upd_ctx();

// --- 0. Stand des alten Aufbaus ---------------------------------------------------------------------------
$e0 = tw_new_env($tw, $pk);
$initial = tw_snap($e0['web']);
check('Tausch: Ausgangsaufbau hat altes Manifest und .env', isset($initial['app/MANIFEST.json'], $initial['app/.env'], $initial['assets/js/old.js']));

// --- 1. Der gute Ablauf --------------------------------------------------------------------------------------
$u = tw_updater($e0);
$res = tw_throws(function () use ($u, $pk, &$id) {
    $id = $u->prepare($pk['new'], upd_ctx());
});
check('prepare: gutes Paket wird entpackt', $res === 'OK' && Updater::validId($id) && $u->state()['phase'] === 'entpackt');
$upd = $e0['data'] . '/update';
check('prepare: Ordner update/ mit Rechten 700, außerhalb des Webroots', is_dir($upd) && (fileperms($upd) & 0777) === 0700 && !str_starts_with(realpath($upd), realpath($e0['web']) . '/'));
check('prepare: neu-<id> enthält app/, public/ und das Manifest', is_file("$upd/neu-$id/app/src/App.php") && is_file("$upd/neu-$id/public/index.php") && is_file("$upd/neu-$id/MANIFEST.json") && is_file("$upd/neu-$id/app/MANIFEST.json"));
check('prepare: Rechte kommen nie aus dem Zip (Dateien 644)', (fileperms("$upd/neu-$id/app/src/App.php") & 0777) === 0644);
check('prepare: nichts im Webroot verändert', tw_snap($e0['web']) === $initial);
check('prepare: Wurzeldateien (README, Dockerfile) werden nicht installiert', !file_exists("$upd/neu-$id/README.md") && !file_exists("$upd/neu-$id/Dockerfile"));
$st = json_decode((string) file_get_contents("$upd/state.json"), true);
check('Z1: state.json enthält nur Kennung, Phase, Zeit', array_keys($st) === ['id', 'phase', 'at'] && !str_contains((string) file_get_contents("$upd/state.json"), '/'));

// geänderten installierten Code melden (T4), vor dem Sichern
file_put_contents($e0['app'] . '/src/App.php', "<?php\n// vom Betreiber geändert\n");
$rep = $u->backup($id);
check('T4: geänderter installierter Code wird gemeldet (kein Abbruch)', in_array('app/src/App.php', $rep['modified'], true));
check('T1: Eigenes aus app/ wird zur Übernahme vorgemerkt', in_array('.env', $rep['carry'], true) && in_array('eigen/notiz.txt', $rep['carry'], true) && !in_array('src/Gone.php', $rep['carry'], true));
check('T4: entfernte Datei der alten Version steht in der Liste', in_array('assets/js/old.js', $rep['removed'], true));
check('backup: Phase gesichert, Wartungsmodus an', $u->state()['phase'] === 'gesichert' && Maintenance::active($e0['data'], TW_T0 + 1));
$dbBak = $u->dbBackup($id);
check('D1: eigene Datenbankkopie dieses Vorgangs, Rechte 600, lesbar', $dbBak !== null && (fileperms($dbBak) & 0777) === 0600
    && (new PDO('sqlite:' . $dbBak))->query('SELECT a FROM t')->fetchColumn() === 'daten');
check('backup: alte public-Dateien liegen in alt-<id>/public', is_file("$upd/alt-$id/public/index.php") && is_file("$upd/alt-$id/public/.htaccess") && is_file("$upd/alt-$id/public/assets/js/old.js"));
check('backup: nichts im Webroot verändert', tw_snap($e0['web']) === array_merge($initial, ['app/src/App.php' => hash('sha256', "<?php\n// vom Betreiber geändert\n")]));
$envBefore = (string) file_get_contents($e0['app'] . '/.env');

$sw = $u->swap($id);
check('swap: Phase getauscht, keine Warnungen', $u->state()['phase'] === 'getauscht' && $sw['warnings'] === []);
check('T1: .env Byte für Byte übernommen, Rechte 600', (string) file_get_contents($e0['app'] . '/.env') === $envBefore && (fileperms($e0['app'] . '/.env') & 0777) === 0600);
check('T1: eigene Datei übernommen', (string) file_get_contents($e0['app'] . '/eigen/notiz.txt') === "meine Notiz\n");
check('swap: neuer Code ist da, alter Stand liegt in alt-<id>/app', str_contains((string) file_get_contents($e0['app'] . '/src/Config.php'), "'1.1.0'")
    && is_file($e0['app'] . '/src/Extra.php') && is_file("$upd/alt-$id/app/.env") && is_file("$upd/alt-$id/app/src/Config.php"));
check('T4: entfernte Datei der alten Version ist aus app/ und public/ weg und liegt im Altordner', !file_exists($e0['app'] . '/src/Gone.php') && !file_exists($e0['web'] . '/assets/js/old.js') && is_file("$upd/alt-$id/public/assets/js/old.js"));
check('swap: neue public-Dateien an Ort und Stelle', (string) file_get_contents($e0['web'] . '/assets/css/app.css') === "a{color:blue}\n" && is_file($e0['web'] . '/assets/js/new.js')
    && str_contains((string) file_get_contents($e0['web'] . '/index.php'), 'bootstrap.php'));
$ht = (string) file_get_contents($e0['web'] . '/.htaccess');
check('T3: .htaccess nur im Block ersetzt, Fremdzeilen davor und danach bleiben', $ht === "# Hoster: PHP 8.3\nAddHandler x-php83 .php\n# BEGIN Lichtkammer\nNEWRULES\n# END Lichtkammer\n# Betreiber\nHeader set X-Foo bar\n");
check('swap: Manifest der neuen Version liegt in app/ (T4)', is_file($e0['app'] . '/MANIFEST.json') && is_file($e0['app'] . '/MANIFEST.sig'));
$pend = json_decode((string) file_get_contents("$upd/pending.json"), true);
check('A2: pending.json mit Kennung, Frist 10 Minuten, ohne Pfade', $pend['id'] === $id && $pend['deadline'] === TW_T0 + 600 && $pend['db_compatible'] === true && !str_contains((string) file_get_contents("$upd/pending.json"), '/'));
check('A2: Hinweisdatei im Webroot zeigt auf update/ und app/', is_file($e0['web'] . '/.lk-update') && str_starts_with((string) file_get_contents($e0['web'] . '/.lk-update'), $upd));
check('A4: Wartungsmodus noch an, Sperre des Builders wieder frei', Maintenance::active($e0['data'], TW_T0 + 5) && ($h = fopen($e0['data'] . '/site/.lock', 'c')) && flock($h, LOCK_EX | LOCK_NB));
$happy = tw_snap($e0['web']);
unset($happy['.lk-update']);
$logLines = array_map(static fn ($l) => json_decode($l, true)['e'], file("$upd/log.jsonl", FILE_IGNORE_NEW_LINES));
check('R3: Protokoll update/log.jsonl hält jeden Schritt fest', $logLines === ['entpackt', 'gesichert', 'getauscht'] && (fileperms("$upd/log.jsonl") & 0777) === 0600);

// doppelter Aufruf
check('doppelter swap ändert nichts', tw_throws(fn () => $u->swap($id)) === 'OK' && array_diff_key(tw_snap($e0['web']), ['.lk-update' => 1]) === $happy);
check('swap in falscher Phase wird abgelehnt', tw_throws(fn () => $u->backup($id)) === 'falsche_phase');
check('zweiter Vorgang, solange einer läuft: abgelehnt', tw_throws(fn () => $u->prepare($pk['new'], upd_ctx(['installed' => '1.1.0']))) === 'vorgang_laeuft');

$u->markMigrated($id);
check('markMigrated: Phase migriert', $u->state()['phase'] === 'migriert');
mkdir("$upd/alt-0000000000000000");
mkdir("$upd/neu-1111111111111111");
$u->confirm($id);
check('confirm: Frist, Hinweisdatei und Wartung weg, Phase bestaetigt', !file_exists("$upd/pending.json") && !file_exists($e0['web'] . '/.lk-update') && !Maintenance::active($e0['data'], TW_T0 + 5) && $u->state()['phase'] === 'bestaetigt');
check('confirm: Älteres aufgeräumt, alt-<id> bleibt', !is_dir("$upd/alt-0000000000000000") && !is_dir("$upd/neu-1111111111111111") && is_dir("$upd/alt-$id/app") && !is_dir("$upd/neu-$id"));
check('confirm: kein zweiter Vorgang mehr aktiv', $u->active() === null);
check('confirm: Rückstellen nach Bestätigung nicht mehr möglich', tw_throws(fn () => $u->rollback($id)) === 'nicht_zurueckstellbar');

// --- 2. T5: nach dem Umschalten kein Nachladen von Klassen ----------------------------------------------------
$e = tw_new_env($tw, $pk);
$ul = tw_updater($e);
$idl = $ul->prepare($pk['new'], upd_ctx());
$ul->backup($idl);
$late = [];
$flag = false;
$al = static function (string $c) use (&$late, &$flag): void {
    if ($flag) {
        $late[] = $c;
    }
};
spl_autoload_register($al, true, true);
$ul->fault = static function (string $p) use (&$flag): void {
    if ($p === 'swap:app:before') {
        $flag = true;
    }
};
$ul->swap($idl);
spl_autoload_unregister($al);
check('T5: nach dem ersten rename von app/ wird keine Klasse mehr geladen (' . implode(',', $late) . ')', $flag && $late === []);
tw_rrm($e['base']);

// T5 (Prüfung 53): Der ganze Code ist vor dem Umschalten geladen, auch was erst die Antwort braucht (Response, SecurityHeaders in
// index.php). In einem frischen PHP-Prozess prüfen, weil im Testprozess längst alles geladen ist.
$realApp = realpath(__DIR__ . '/../app');
$prog = '$app = $argv[1]; require $app . "/bootstrap.php"; $before = count(array_filter(get_declared_classes(), static fn ($c) => str_starts_with($c, "Lichtkammer\\\\")));'
    . '(new Lichtkammer\\Update\\Updater($app, sys_get_temp_dir(), sys_get_temp_dir()))->preloadCode();'
    . '$want = []; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app . "/src", FilesystemIterator::SKIP_DOTS)) as $f) {'
    . ' if (str_ends_with($f->getFilename(), ".php")) { $want[] = "Lichtkammer\\\\" . str_replace("/", "\\\\", substr($f->getPathname(), strlen($app . "/src/"), -4)); } }'
    . '$have = array_flip(array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()));'
    . '$miss = array_filter($want, static fn ($c) => !isset($have[$c])); echo $before < 50 ? "ok " : "zu viel vorher ", count($want), " ", implode(",", $miss);';
$out = (string) shell_exec(PHP_BINARY . ' -d display_errors=1 -r ' . escapeshellarg($prog) . ' ' . escapeshellarg($realApp) . ' 2>&1');
check('T5: preloadCode lädt jede Klasse aus app/src (auch SecurityHeaders, Response) in einem frischen Prozess: ' . trim($out), preg_match('/^ok (\d+) $/', trim($out) . ' ', $pm) === 1 && (int) $pm[1] > 50);

// --- 3. Abbruch an jedem Schritt: weitermachen und zurückstellen ----------------------------------------------
$points = [];
$e = tw_new_env($tw, $pk);
$ud = tw_updater($e, static function (string $p) use (&$points): void {
    $points[] = $p;
});
$idd = $ud->prepare($pk['new'], upd_ctx());
$ud->backup($idd);
$ud->swap($idd);
$ud->rollback($idd);
tw_rrm($e['base']);
check('Abbruch: Haken liefert die Schritte (' . count($points) . ')', count($points) > 20 && in_array('swap:app:mid', $points, true) && in_array('rollback:app:mid', $points, true));

$bad = [];
foreach (array_unique($points) as $pt) {
    // (a) Abbruch, dann zweiter Aufruf macht weiter
    $e = tw_new_env($tw, $pk);
    $init = tw_snap($e['web']);
    $isRb = str_starts_with($pt, 'rollback:');
    $u1 = tw_updater($e, static function (string $p) use ($pt): void {
        if ($p === $pt) {
            throw new RuntimeException('Abbruch bei ' . $p);
        }
    });
    $id1 = null;
    try {
        $id1 = $u1->prepare($pk['new'], upd_ctx());
        if (!$isRb) {
            $u1->backup($id1);
            $u1->swap($id1);
        }
    } catch (RuntimeException $x) {
        $id1 ??= ($u1->state() ?? [])['id'] ?? null;
    }
    $u2 = tw_updater($e);
    if ($isRb) {
        $u2->backup($id1);
        $u2->swap($id1);
        try {
            $u1->rollback($id1);
        } catch (RuntimeException $x) {
        }
        $u2->rollback($id1);
        $snap = tw_snap($e['web']);
        $ok = $u2->state()['phase'] === 'zurueckgestellt' && array_intersect_key($snap, $init) === $init && !isset($snap['.lk-update'])
            && !file_exists($e['data'] . '/update/pending.json') && !Maintenance::active($e['data'], TW_T0 + 1)
            && (string) file_get_contents($e['app'] . '/.env') === "LK_APP_KEY=geheim-123\n";
        if (!$ok) {
            $bad[] = "zurückstellen nach Abbruch bei $pt";
        }
        tw_rrm($e['base']);
        continue;
    }
    if ($id1 === null || $u2->state() === null) {
        // Abbruch beim Entpacken: nichts darf zurückbleiben
        $ok = $u2->active() === null && glob($e['data'] . '/update/neu-*') === [] && tw_snap($e['web']) === $init;
        if (!$ok) {
            $bad[] = "Abbruch beim Entpacken ($pt) hinterlässt Reste";
        }
        tw_rrm($e['base']);
        continue;
    }
    $ph = $u2->state()['phase'];
    for ($i = 0; $i < 4 && $ph !== 'getauscht'; $i++) {
        $ph = $u2->next($id1);
    }
    $snap = tw_snap($e['web']);
    unset($snap['.lk-update']);
    $ok = $ph === 'getauscht' && $snap === $happy && (string) file_get_contents($e['app'] . '/.env') === "LK_APP_KEY=geheim-123\n"
        && is_file($e['app'] . '/eigen/notiz.txt') && file_exists($e['data'] . '/update/pending.json');
    if (!$ok) {
        $bad[] = "weitermachen nach Abbruch bei $pt";
    }
    tw_rrm($e['base']);

    // (b) Abbruch, dann zurückstellen: alter Stand komplett wieder da
    $e = tw_new_env($tw, $pk);
    $init = tw_snap($e['web']);
    $u1 = tw_updater($e, static function (string $p) use ($pt): void {
        if ($p === $pt) {
            throw new RuntimeException('Abbruch bei ' . $p);
        }
    });
    $id1 = null;
    try {
        $id1 = $u1->prepare($pk['new'], upd_ctx());
        $u1->backup($id1);
        $u1->swap($id1);
    } catch (RuntimeException $x) {
        $id1 ??= ($u1->state() ?? [])['id'] ?? null;
    }
    $u2 = tw_updater($e);
    if ($u2->state() !== null && $u2->active() !== null) {
        $u2->rollback($id1);
    }
    $snap = tw_snap($e['web']);
    $ok = $snap === $init && !Maintenance::active($e['data'], TW_T0 + 1) && !file_exists($e['data'] . '/update/pending.json')
        && $u2->active() === null && (fileperms($e['app'] . '/.env') & 0777) === 0600;
    if (!$ok) {
        $bad[] = "zurückstellen nach Abbruch bei $pt: " . implode(',', array_keys(array_diff_assoc($snap, $init) + array_diff_assoc($init, $snap)));
    }
    tw_rrm($e['base']);
}
check('Abbruch an jedem Schritt (' . count(array_unique($points)) . ' Stellen): weitermachen und zurückstellen stimmen' . ($bad ? ' – ' . implode('; ', array_slice($bad, 0, 5)) : ''), $bad === []);

// --- 3b. Fable-Prüfung: Dateisystemgrenze zwischen Datenordner und Webroot (Ordner-rename scheitert, Datei-rename nicht) ---
$shm = '/dev/shm';
if (is_dir($shm) && is_writable($shm) && @stat($shm)['dev'] !== @stat($tw)['dev']) {
    $e = tw_new_env($tw, $pk);
    $xdata = $shm . '/lk-xdev-' . bin2hex(random_bytes(4));
    tw_rrm($xdata);
    exec('cp -a ' . escapeshellarg($e['data']) . ' ' . escapeshellarg($xdata));
    $e['data'] = $xdata;
    $u = tw_updater($e);
    $before = tw_snap($e['web']);
    check('Fable: Datenordner auf anderem Dateisystem → Vorabprüfung meldet rename_nicht_moeglich (Ordner-Probe), nichts verändert',
        tw_throws(fn () => $u->prepare($pk['new'], upd_ctx())) === 'rename_nicht_moeglich' && $u->state() === null && tw_snap($e['web']) === $before
        && glob($xdata . '/update/probe-*') === [] && glob($e['web'] . '/.lk-probe-*') === []);
    tw_rrm($xdata);
    tw_rrm($e['base']);
} else {
    check('Fable: Dateisystemgrenze nicht prüfbar (kein eigenes /dev/shm), übersprungen', true);
}

// --- 4. T1: .env fehlt, Eigenes bleibt, Übernahme ---------------------------------------------------------------
$e = tw_new_env($tw, $pk);
unlink($e['app'] . '/.env');
$u = tw_updater($e);
check('T1: ohne app/.env wird nicht einmal entpackt', tw_throws(fn () => $u->prepare($pk['new'], upd_ctx())) === 'env_fehlt' && $u->state() === null && glob($e['data'] . '/update/neu-*') === []);
$u->requireEnv = false;
$idn = $u->prepare($pk['new'], upd_ctx());
$u->backup($idn);
$u->swap($idn);
check('T1: mit requireEnv=false (Einstellungen aus der Umgebung) läuft es durch, Eigenes bleibt', is_file($e['app'] . '/eigen/notiz.txt') && !file_exists($e['app'] . '/.env'));
tw_rrm($e['base']);

// .env verschwindet zwischen den Schritten
$e = tw_new_env($tw, $pk);
$u = tw_updater($e);
$idn = $u->prepare($pk['new'], upd_ctx());
$u->backup($idn);
unlink($e['app'] . '/.env');
check('T1: .env fehlt vor dem Tausch: Abbruch vor dem ersten rename, alter Stand unverändert', tw_throws(fn () => $u->swap($idn)) === 'env_fehlt'
    && is_dir($e['app'] . '/src') && !is_dir($e['data'] . '/update/alt-' . $idn . '/app') && !file_exists($e['web'] . '/assets/js/new.js'));
tw_rrm($e['base']);

// --- 5. T3: .htaccess ----------------------------------------------------------------------------------------------
$e = tw_new_env($tw, $pk);
file_put_contents($e['web'] . '/.htaccess', "# eigene Datei ohne Markierung\nSetEnv X 1\n");
[$idh, $u] = tw_full($e, $pk['new']);
check('T3: unbekannte .htaccess ohne Markierung bleibt unberührt, Hinweis kommt', (string) file_get_contents($e['web'] . '/.htaccess') === "# eigene Datei ohne Markierung\nSetEnv X 1\n"
    && is_file($e['web'] . '/assets/js/new.js') && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), '1.1.0'));
tw_rrm($e['base']);

$e = tw_new_env($tw, $pk);
unlink($e['web'] . '/.htaccess');
[$idh, $u] = tw_full($e, $pk['new']);
check('T3: fehlende .htaccess wird neu angelegt', (string) file_get_contents($e['web'] . '/.htaccess') === TW_HT_NEW);
tw_rrm($e['base']);

$e = tw_new_env($tw, $pk);
$u = tw_updater($e);
$u->health = static fn (): bool => false;
$idh = $u->prepare($pk['new'], upd_ctx());
$u->backup($idh);
$w = $u->swap($idh);
check('T3: antwortet der Webserver nicht mehr, kommt die alte .htaccess sofort zurück', in_array('htaccess_zurueck', $w['warnings'], true) && (string) file_get_contents($e['web'] . '/.htaccess') === TW_HT_CUR);
tw_rrm($e['base']);

$e = tw_new_env($tw, $pk);
$u = tw_updater($e);
$u->health = static fn (): ?bool => null;
$idn = $u->prepare($pk['new'], upd_ctx());
$u->backup($idn);
$w = $u->swap($idn);
check('F6: keine Antwort auf /health: Hinweis „nicht beurteilbar“, neue .htaccess bleibt', in_array('health_unklar', $w['warnings'], true) && !in_array('htaccess_zurueck', $w['warnings'], true) && (string) file_get_contents($e['web'] . '/.htaccess') !== TW_HT_CUR);
tw_rrm($e['base']);

check('HtaccessBlock: Block ersetzen, Fremdzeilen bleiben', HtaccessBlock::merge(TW_HT_CUR, TW_HT_NEW) === str_replace('OLDRULES', 'NEWRULES', TW_HT_CUR));
check('HtaccessBlock: gleicher Inhalt = gleich', ($why = null) === null && HtaccessBlock::merge(TW_HT_NEW, TW_HT_NEW, $why) === null && $why === 'gleich');
check('HtaccessBlock: ohne Markierung und unbekannt = fremd', HtaccessBlock::merge("x\n", TW_HT_NEW, $why) === null && $why === 'fremd');
check('HtaccessBlock: doppelte Markierung = fremd', HtaccessBlock::merge(TW_HT_CUR . TW_HT_CUR, TW_HT_NEW, $why) === null && $why === 'fremd');
check('HtaccessBlock: END vor BEGIN = fremd', HtaccessBlock::merge("# END Lichtkammer\n# BEGIN Lichtkammer\n", TW_HT_NEW, $why) === null && $why === 'fremd');
check('HtaccessBlock: neues Paket ohne Block = kein Tausch', HtaccessBlock::merge(TW_HT_CUR, "nur Regeln\n", $why) === null && $why === 'neu_ohne_block');
check('HtaccessBlock: fehlende Datei = neue Datei', HtaccessBlock::merge(null, TW_HT_NEW) === TW_HT_NEW);
$repoHt = (string) file_get_contents(__DIR__ . '/../public/.htaccess');
check('HtaccessBlock: die mitgelieferte .htaccess hat genau einen Block und sperrt app.alt, *.neu, *.alt (T2)',
    HtaccessBlock::extract($repoHt) !== null && str_contains($repoHt, '^app[.-]') && str_contains($repoHt, '\\.(neu|alt)$'));
check('HtaccessBlock: Block der mitgelieferten Datei auf sich selbst angewandt = gleich', HtaccessBlock::merge($repoHt, $repoHt, $why) === null && $why === 'gleich');

// --- 6. A1: Vorabprüfung -----------------------------------------------------------------------------------------------
$e = tw_new_env($tw, $pk);
$u = tw_updater($e);
$u->diskFree = static fn (string $d): int => 1000;
check('A1: zu wenig freier Platz: abgelehnt, nichts angelegt', tw_throws(fn () => $u->prepare($pk['new'], upd_ctx())) === 'platz' && $u->state() === null && glob($e['data'] . '/update/neu-*') === []);
$u->diskFree = null;
$u->writable = static fn (string $d): bool => !str_ends_with($d, 'web');
check('A1: nicht schreibbarer Webroot: abgelehnt', tw_throws(fn () => $u->prepare($pk['new'], upd_ctx())) === 'nicht_schreibbar');
$u->writable = null;
$ue = new Updater($e['app'], $e['web'], $e['web'] . '/data', $releaseKeys, $rootKeys);
@mkdir($e['web'] . '/data');
check('T2: Datenordner im Webroot: kein Update', tw_throws(fn () => $ue->prepare($pk['new'], upd_ctx())) === 'daten_im_webroot');
check('A1: fehlende Pflicht-Einstellung im Paket: abgelehnt (Prüfer), nichts entpackt', ($r = tw_throws(fn () => $u->prepare(upd_package($tw . '/pk', ['version' => '1.1.0', 'manifest' => ['requires_env' => ['LK_NEU']]]), upd_ctx()))) === 'P:env_fehlt' && glob($e['data'] . '/update/neu-*') === []);
check('A1: PHP-Syntaxfehler im Paket: abgelehnt, nichts entpackt', tw_throws(fn () => $u->prepare(upd_package($tw . '/pk', ['version' => '1.1.0', 'files_add' => ['app/src/Kaputt.php' => "<?php\nfunction {"]]), upd_ctx()))
    === 'P:syntax' && glob($e['data'] . '/update/neu-*') === []);
check('A1: falsche Signatur: abgelehnt', tw_throws(fn () => $u->prepare(upd_package($tw . '/pk', ['version' => '1.1.0', 'sig' => 'bad']), upd_ctx())) === 'P:signatur_ungueltig');
check('A1: nach den Ablehnungen ist der alte Stand unverändert', str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.0.0'") && is_file($e['app'] . '/.env'));
tw_rrm($e['base']);

// echte Schreibstörung: public/assets ist eine Datei → der Tausch bricht vor app/ ab, alter Stand bleibt
$e = tw_new_env($tw, $pk);
$init = tw_snap($e['web']);
$u = tw_updater($e);
$idw = $u->prepare($pk['new'], upd_ctx());
$u->backup($idw);
tw_rrm($e['web'] . '/assets');
file_put_contents($e['web'] . '/assets', 'ich bin eine Datei');
$r = tw_throws(fn () => $u->swap($idw));
check('Schreibstörung im Tausch: Abbruch vor app/, alter Code läuft weiter', $r !== 'OK' && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.0.0'") && is_file($e['app'] . '/.env') && $u->state()['phase'] === 'gesichert');
unlink($e['web'] . '/assets');
$u->rollback($idw);
check('Schreibstörung: zurückstellen räumt Wartung und Hinweise auf', !Maintenance::active($e['data'], TW_T0) && !file_exists($e['web'] . '/.lk-update'));
tw_rrm($e['base']);

// --- 7. Z1: Zustand ist nicht vertrauenswürdig ------------------------------------------------------------------
foreach (['veraendert' => 'vorbereitet_veraendert', 'zusaetzlich' => 'vorbereitet_zusaetzlich', 'manifest' => 'signatur_ungueltig', 'sig' => 'signatur_ungueltig', 'fehlt' => 'vorbereitet_unvollstaendig'] as $how => $want) {
    $e = tw_new_env($tw, $pk);
    $u = tw_updater($e);
    $iz = $u->prepare($pk['new'], upd_ctx());
    $n = $e['data'] . '/update/neu-' . $iz;
    match ($how) {
        'veraendert' => file_put_contents($n . '/app/src/App.php', "<?php\n// eingeschleust\n"),
        'zusaetzlich' => file_put_contents($n . '/public/shell.php', "<?php\n"),
        'manifest' => file_put_contents($n . '/MANIFEST.json', str_replace('1.1.0', '9.9.9', (string) file_get_contents($n . '/MANIFEST.json'))),
        'sig' => file_put_contents($n . '/MANIFEST.sig', str_repeat("\1", 64)),
        'fehlt' => unlink($n . '/public/assets/js/new.js'),
    };
    check("Z1: Vorbereitetes verändert ($how): backup lehnt ab ($want)", tw_throws(fn () => $u->backup($iz)) === $want && tw_snap($e['web']) === $initial);
    tw_rrm($e['base']);
}
$e = tw_new_env($tw, $pk);
$u = tw_updater($e);
$iz = $u->prepare($pk['new'], upd_ctx());
$u->backup($iz);
file_put_contents($e['data'] . '/update/neu-' . $iz . '/public/assets/css/app.css', 'x{}');
check('Z1: zwischen backup und swap verändert: swap lehnt ab, app/ unberührt', tw_throws(fn () => $u->swap($iz)) === 'vorbereitet_veraendert' && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.0.0'")
    && !is_dir($e['data'] . '/update/alt-' . $iz . '/app'));
tw_rrm($e['base']);
$e = tw_new_env($tw, $pk);
$u = tw_updater($e);
$iz = $u->prepare($pk['new'], upd_ctx());
file_put_contents($e['data'] . '/update/state.json', json_encode(['id' => '../../etc', 'phase' => 'gesichert', 'at' => 1]));
check('Z1: Zustandsdatei mit fremder Kennung wird nicht benutzt', $u->state() === null && tw_throws(fn () => $u->swap($iz)) === 'kein_vorgang');
tw_rrm($e['base']);

// --- 8. Sperren: zwei Aufrufe gleichzeitig, Builder ---------------------------------------------------------------------
$e = tw_new_env($tw, $pk);
$u = tw_updater($e);
$ib = $u->prepare($pk['new'], upd_ctx());
$h = fopen($e['data'] . '/update/.lock', 'c');
flock($h, LOCK_EX | LOCK_NB);
check('Z2: zweiter Schritt gleichzeitig: gesperrt', tw_throws(fn () => $u->backup($ib)) === 'gesperrt' && tw_throws(fn () => $u->rollback($ib)) === 'gesperrt');
flock($h, LOCK_UN);
fclose($h);
$u->backup($ib);
$u->backup($ib);
check('Z2: backup zweimal hintereinander ist harmlos', $u->state()['phase'] === 'gesichert');
$bh = fopen($e['data'] . '/site/.lock', 'c');
flock($bh, LOCK_EX | LOCK_NB);
check('A4: läuft gerade ein Veröffentlichen (site/.lock), wird nicht getauscht', tw_throws(fn () => $u->swap($ib)) === 'veroeffentlichen_laeuft' && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.0.0'"));
flock($bh, LOCK_UN);
fclose($bh);
check('A4: danach geht der Tausch', tw_throws(fn () => $u->swap($ib)) === 'OK');
tw_rrm($e['base']);

// --- 9. F4: Rückweg nach Migration -----------------------------------------------------------------------------------------
$e = tw_new_env($tw, $pk);
[$im, $u] = tw_full($e, $pk['new']);
$u->markMigrated($im);
$dbSha = hash_file('sha256', $e['data'] . '/lichtkammer.sqlite');
$pdo = new PDO('sqlite:' . $e['data'] . '/lichtkammer.sqlite');
$pdo->exec("INSERT INTO t VALUES ('neuer Eintrag nach dem Update')");
$pdo = null;
$dbSha = hash_file('sha256', $e['data'] . '/lichtkammer.sqlite');
$rb = $u->rollback($im);
check('F4: Rückstellen nach Migration meldet "migriert" und bietet die Sicherung an', $rb['migrated'] === true && $rb['dbBackup'] !== null && is_file($rb['dbBackup']));
check('F4: die laufende Datenbank wird nicht angerührt (nur anbieten, nicht einspielen)', hash_file('sha256', $e['data'] . '/lichtkammer.sqlite') === $dbSha);
check('F4: der Code ist trotzdem wieder der alte', str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.0.0'") && tw_snap($e['web']) === $initial);
check('Rückstellen: zweimal nicht möglich', tw_throws(fn () => $u->rollback($im)) === 'nicht_zurueckstellbar' && $u->active() === null);
check('Rückstellen: neue Dateien (new.js) sind weg, entfernte (old.js) zurück', !file_exists($e['web'] . '/assets/js/new.js') && is_file($e['web'] . '/assets/js/old.js'));
tw_rrm($e['base']);

// Phase entpackt: zurückstellen = verwerfen
$e = tw_new_env($tw, $pk);
$u = tw_updater($e);
$ir = $u->prepare($pk['new'], upd_ctx());
$u->rollback($ir);
check('rollback in Phase entpackt verwirft alles Vorbereitete', $u->state()['phase'] === 'abgebrochen' && !is_dir($e['data'] . '/update/neu-' . $ir) && $u->active() === null);
$u->prepare($pk['new'], upd_ctx());
check('nach einem Abbruch ist ein neuer Vorgang möglich', $u->active() !== null);
tw_rrm($e['base']);

// confirm räumt Datenbankkopien früherer Updates weg, die des laufenden Vorgangs bleibt
$e = tw_new_env($tw, $pk);
[$idc, $u] = tw_full($e, $pk['new']);
$oldCopy = $e['data'] . '/update/db-vor-' . str_repeat('1', 16) . '.sqlite';
file_put_contents($oldCopy, 'alt');
$u->markMigrated($idc);
$u->confirm($idc);
check('confirm: Datenbankkopie eines früheren Updates ist weg, die eigene bleibt', !file_exists($oldCopy) && is_file($e['data'] . '/update/db-vor-' . $idc . '.sqlite'));
tw_rrm($e['base']);

// --- 10. A2: Selbstheilung in public/index.php --------------------------------------------------------------------------------
$src = (string) file_get_contents(__DIR__ . '/../public/index.php');
check('A2: index.php enthält die Prüfung vor dem Laden von app/', preg_match('~// BEGIN update-guard.*?// END update-guard~s', $src, $gm) === 1 && strpos($src, 'lk_update_guard(__DIR__') < strpos($src, "require \$appDir . '/bootstrap.php'"));
if (!function_exists('lk_update_guard')) {
    eval($gm[0]);
}
$guardEnv = static function () use ($tw, $pk): array {
    $e = tw_new_env($tw, $pk);
    [$id, $u] = tw_full($e, $pk['new']);
    return [$e, $id, $u];
};
[$e, $id, $u] = $guardEnv();
check('A2: Frist läuft noch: nichts passiert', lk_update_guard($e['web'], $e['app'], TW_T0 + 100) === null && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.1.0'"));
check('A2: kein Hinweisdatei: nichts passiert', (function () use ($e) {
    rename($e['web'] . '/.lk-update', $e['web'] . '/.x');
    $r = lk_update_guard($e['web'], $e['app'], TW_T0 + 9999);
    rename($e['web'] . '/.x', $e['web'] . '/.lk-update');
    return $r === null;
})());
$r = lk_update_guard($e['web'], $e['app'], TW_T0 + 601);
$snap = tw_snap($e['web']);
check('A2: nach 10 Minuten unbestätigt: alter Stand ist zurück (Code, .env, public)', $r === 'neu_laden' && array_intersect_key($snap, $initial) === $initial
    && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.0.0'") && is_file($e['app'] . '/.env') && !isset($snap['.lk-update']));
$stg = json_decode((string) file_get_contents($e['data'] . '/update/state.json'), true);
check('A2: Frist, Hinweisdatei und Wartung weg, Zustand zurueckgestellt, Protokoll', !file_exists($e['data'] . '/update/pending.json') && $stg['phase'] === 'zurueckgestellt' && !Maintenance::active($e['data'], TW_T0 + 601)
    && str_contains((string) file_get_contents($e['data'] . '/update/log.jsonl'), 'selbstheilung'));
check('A2: danach läuft der Guard ins Leere', lk_update_guard($e['web'], $e['app'], TW_T0 + 9999) === null);
check('A2: Datenbank wird nicht angefasst', (new PDO('sqlite:' . $e['data'] . '/lichtkammer.sqlite'))->query('SELECT a FROM t')->fetchColumn() === 'daten');
tw_rrm($e['base']);

[$e, $id, $u] = $guardEnv();
$pj = json_decode((string) file_get_contents($e['data'] . '/update/pending.json'), true);
$pj['db_compatible'] = false;
file_put_contents($e['data'] . '/update/pending.json', json_encode($pj));
check('A2: Datenbank nicht rückwärtsverträglich: keine Zeitrückschaltung', lk_update_guard($e['web'], $e['app'], TW_T0 + 5000) === null && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.1.0'"));
tw_rrm($e['base']);

[$e, $id, $u] = $guardEnv();
$pj = json_decode((string) file_get_contents($e['data'] . '/update/pending.json'), true);
$pj['id'] = '../../../tmp';
file_put_contents($e['data'] . '/update/pending.json', json_encode($pj));
check('A2: manipulierte Kennung in pending.json schaltet nichts um', lk_update_guard($e['web'], $e['app'], TW_T0 + 5000) === null && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.1.0'"));
$pj['id'] = str_repeat('a', 16);
file_put_contents($e['data'] . '/update/pending.json', json_encode($pj));
check('A2: unbekannte (gültig geformte) Kennung ohne Sicherung schaltet nichts um', lk_update_guard($e['web'], $e['app'], TW_T0 + 5000) === null && is_dir($e['app'] . '/src'));
tw_rrm($e['base']);

// Rückschaltung scheitert (rename von app/ geht nicht): nicht still als erledigt melden, Zustand und Hinweisdatei bleiben
[$e, $id, $u] = $guardEnv();
mkdir($e['data'] . '/update/verworfen-' . $id . '-' . (TW_T0 + 601) . '/blockiert', 0700, true);
$r = lk_update_guard($e['web'], $e['app'], TW_T0 + 601);
check('A2: scheitert das Wegräumen von app/, bleibt alles stehen (kein Erfolg gemeldet, Hinweisdatei und Frist bleiben)', $r === null
    && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.1.0'") && is_file($e['web'] . '/.lk-update') && is_file($e['data'] . '/update/pending.json')
    && is_dir($e['data'] . '/update/alt-' . $id . '/app') && json_decode((string) file_get_contents($e['data'] . '/update/state.json'), true)['phase'] === 'getauscht');
tw_rrm($e['data'] . '/update/verworfen-' . $id . '-' . (TW_T0 + 601));
check('A2: beim nächsten Aufruf ohne Hindernis klappt es', lk_update_guard($e['web'], $e['app'], TW_T0 + 602) === 'neu_laden' && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.0.0'"));
tw_rrm($e['base']);

// Lücke: app/ fehlt (Abbruch zwischen den beiden rename), Frist noch nicht abgelaufen
$e = tw_new_env($tw, $pk);
$ug = tw_updater($e, static function (string $p): void {
    if ($p === 'swap:app:mid') {
        throw new RuntimeException('Abbruch');
    }
});
$ig = $ug->prepare($pk['new'], upd_ctx());
$ug->backup($ig);
try {
    $ug->swap($ig);
} catch (RuntimeException $x) {
}
check('A2: Lücke: app/ fehlt nach dem Abbruch', !is_dir($e['app']));
$lh = fopen($e['data'] . '/update/.lock', 'c');
flock($lh, LOCK_EX | LOCK_NB);
check('A2: Lücke, aber der Updater arbeitet noch (Sperre): nur Wartungsantwort, nichts umgeschaltet', lk_update_guard($e['web'], $e['app'], TW_T0 + 1) === 'neu_laden' && !is_dir($e['app']));
flock($lh, LOCK_UN);
fclose($lh);
check('A2: Lücke ohne Sperre: sofort der alte Stand zurück, auch bevor die Frist abläuft', lk_update_guard($e['web'], $e['app'], TW_T0 + 1) === 'neu_laden'
    && str_contains((string) file_get_contents($e['app'] . '/src/Config.php'), "'1.0.0'") && is_file($e['app'] . '/.env'));
tw_rrm($e['base']);

// --- 11. A4: Wartungsmodus -------------------------------------------------------------------------------------------------------
$d = $tw . '/wartung';
mkdir($d . '/update', 0700, true);
check('A4: ohne Merker keine Wartung', !Maintenance::active($d, TW_T0));
Maintenance::on($d, TW_T0);
check('A4: aktiv bis zu 10 Minuten, danach erloschen', Maintenance::active($d, TW_T0 + 599) && !Maintenance::active($d, TW_T0 + 600) && !Maintenance::active($d, TW_T0 - 5));
Maintenance::off($d);
check('A4: aus', !Maintenance::active($d, TW_T0 + 1));
check('A4: gesperrt werden nur schreibende Admin-Aufrufe (nicht die Update-Seite, nicht GET, nicht Besucher)', Maintenance::blocks('POST', '/admin/medien/upload') && Maintenance::blocks('POST', '/admin/veroeffentlichen')
    && !Maintenance::blocks('GET', '/admin/medien') && !Maintenance::blocks('POST', '/admin/update') && !Maintenance::blocks('POST', '/admin/update/pruefen') && !Maintenance::blocks('POST', '/kontakt') && !Maintenance::blocks('GET', '/health'));
file_put_contents($d . '/update/maintenance.json', '{"at":"x"}');
check('A4: kaputter Merker gilt nicht als Wartung', !Maintenance::active($d, TW_T0));

// Einbindung in die App
$mk = lk_make($tw . '/app-wartung');
$br = new TestBrowser($mk['app'], $mk['config']);
$dd = $mk['config']->dataDir();
@mkdir($dd . '/update', 0700, true);
Maintenance::on($dd, TEST_START);
$rP = $br->request('POST', '/admin/login', ['x' => 'y']);
check('A4: App antwortet bei schreibendem Admin-Aufruf mit 503 und Retry-After', $rP->status === 503 && isset($rP->headers['Retry-After']));
check('A4: Besucherseite und /health bleiben offen', $br->request('GET', '/health')->status === 200 && $br->request('GET', '/admin/login')->status !== 503);
$mk['clock']->advance(Maintenance::TTL + 1);
check('A4: nach Ablauf kein 503 mehr', $br->request('POST', '/admin/login', ['x' => 'y'])->status !== 503);

tw_rrm($tw);

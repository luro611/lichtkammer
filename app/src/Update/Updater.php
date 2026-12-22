<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

use ZipArchive;

/**
 * Update einspielen (Entwurf 15, 10.5 und 10.10 T1 bis T6, A1 bis A4, Z1, Z2, D1): entpacken, sichern, tauschen,
 * zurückstellen. Reiner Ablauf ohne Oberfläche; die Oberfläche (U4) ruft die Schritte je in einer eigenen Anfrage auf:
 *
 *   prepare()  prüft das Zip (PackageChecker) und entpackt nach <Daten>/update/neu-<id>/      → Phase entpackt
 *   backup()   Datenbankkopie, alte public/-Dateien nach alt-<id>/, Wartungsmodus an        → Phase gesichert
 *   swap()     Tausch (assets, app, .htaccess, index.php); danach NUR rename/Zustand, dann Weiterleitung → Phase getauscht
 *   markMigrated() (nach der Migration, in einer neuen Anfrage)                                → Phase migriert
 *   confirm()  der neue Stand läuft: Frist, Wartung und Hinweisdatei weg                      → Phase bestaetigt
 *   rollback() Code zurück (nie die Datenbank, F4: sie wird nur angeboten)                    → Phase zurueckgestellt
 *   next()     macht nach einem Abbruch dort weiter, wo der Vorgang steht
 *
 * Vertrauen: state.json enthält nur Kennung, Phase und Zeit. Jede Phase prüft die Signatur des abgelegten Manifests
 * neu und hasht die vorbereiteten Dateien vor dem Tausch erneut (Z1). Pfade kommen nie aus der Zustandsdatei.
 * Alles liegt außerhalb des Webroots (T2); im Webroot entstehen nur Zwischennamen, die mit "." beginnen.
 */
final class Updater
{
    public const PHASES = ['entpackt', 'gesichert', 'getauscht', 'migriert', 'bestaetigt'];
    public const TERMINAL = ['bestaetigt', 'zurueckgestellt', 'abgebrochen'];
    /** Frist, in der der neue Stand bestätigt sein muss, sonst schaltet index.php zurück (A2). */
    public const GRACE = 600;
    public const POINTER = '.lk-update';
    public const MAX_CARRY_BYTES = 67108864;

    /** Nur für Tests: wird an jedem Schritt aufgerufen (Abbruch simulieren). @var (\Closure(string):void)|null */
    public ?\Closure $fault = null;
    /** Prüfung des Webservers nach dem Tausch der .htaccess (T3), z. B. eine Anfrage an /health. @var (\Closure():?bool)|null; null = nicht beurteilbar */
    public ?\Closure $health = null;
    /** Nur für Tests: freier Platz (Byte). @var (\Closure(string):float|int|false)|null */
    public ?\Closure $diskFree = null;
    /** Nur für Tests: Schreibprüfung eines Ordners. @var (\Closure(string):bool)|null */
    public ?\Closure $writable = null;
    /** Ohne app/.env wird nicht getauscht (T1). Nur falsch, wenn die Einstellungen nachweislich aus der Umgebung kommen. */
    public bool $requireEnv = true;

    private readonly string $dataDir;
    private readonly string $u;
    private readonly PackageChecker $checker;

    /**
     * @param array<string,string>|null $releaseKeys key_id => öffentlicher Schlüssel (Standard: PublicKey::release())
     * @param array<string,string>|null $rootKeys    key_id => öffentlicher Schlüssel (Standard: PublicKey::root())
     */
    public function __construct(
        private readonly string $appDir,
        private readonly string $publicDir,
        string $dataDir,
        private readonly ?array $releaseKeys = null,
        private readonly ?array $rootKeys = null,
        private readonly ?\Closure $clock = null,
    ) {
        $this->dataDir = rtrim($dataDir, '/');
        $this->u = $this->dataDir . '/update';
        $this->checker = new PackageChecker($releaseKeys ?? PublicKey::release(), $rootKeys ?? PublicKey::root());
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{16}$/D', $id) === 1;
    }

    // ------------------------------------------------------------------ Zustand ------------------------------

    /** @return array{id:string,phase:string,at:int}|null */
    public function state(): ?array
    {
        $j = json_decode((string) @file_get_contents($this->u . '/state.json'), true);
        if (!is_array($j) || !is_string($j['id'] ?? null) || !self::validId($j['id']) || !is_string($j['phase'] ?? null)
            || !in_array($j['phase'], [...self::PHASES, 'zurueckgestellt', 'abgebrochen'], true) || !is_int($j['at'] ?? null)) {
            return null;
        }
        return ['id' => $j['id'], 'phase' => $j['phase'], 'at' => $j['at']];
    }

    /** Läuft gerade ein Vorgang (nicht abgeschlossen, nicht zurückgestellt)? */
    public function active(): ?array
    {
        $s = $this->state();
        return $s !== null && !in_array($s['phase'], self::TERMINAL, true) ? $s : null;
    }

    /** Die Datenbank-Sicherung dieses Vorgangs, falls es sie gibt (für das Angebot nach F4). */
    public function dbBackup(string $id): ?string
    {
        $f = $this->u . '/db-vor-' . $id . '.sqlite';
        return self::validId($id) && is_file($f) ? $f : null;
    }

    /**
     * T5: Lädt jede Klasse aus app/src, solange dort noch der Stand liegt, der diese Anfrage bedient. Sonst lädt der Autoloader
     * nach dem Umschalten (oder Zurückstellen) Klassen, die erst die Antwort braucht (Response, SecurityHeaders in index.php),
     * aus dem anderen Stand: Mischcode in einer Anfrage.
     */
    public function preloadCode(): void
    {
        $src = $this->appDir . '/src';
        if (!is_dir($src)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (!$f->isFile() || $f->isLink() || !str_ends_with($f->getFilename(), '.php')) {
                continue;
            }
            $rel = substr($f->getPathname(), strlen($src) + 1, -4);
            if (preg_match('~^[A-Za-z0-9_/]+$~D', $rel) === 1) {
                class_exists('Lichtkammer\\' . str_replace('/', '\\', $rel)); // über den Autoloader, auch Schnittstellen, Merkmale und Aufzählungen
            }
        }
    }

    // ------------------------------------------------------------------ 1. Prüfen und entpacken --------------

    /** @throws PackageRejected|UpdateFailed @return string Kennung des Vorgangs */
    public function prepare(string $zipPath, Context $ctx): string
    {
        $this->ensureUpdateDir();
        $lock = $this->lock();
        try {
            if ($this->active() !== null) {
                throw new UpdateFailed('vorgang_laeuft');
            }
            $res = $this->checker->check($zipPath, $ctx);
            $this->preflight(null, $res->totalBytes);
            $id = bin2hex(random_bytes(8));
            $neu = $this->u . '/neu-' . $id;
            try {
                $this->mkdir($neu);
                $this->extract($zipPath, $res, $neu);
                $this->fault('prepare:entpackt');
                $this->writeState($id, 'entpackt');
            } catch (\Throwable $t) {
                $this->rrm($neu);
                throw $t;
            }
            $this->log('entpackt', $id, ['version' => $res->version()]);
            return $id;
        } finally {
            $this->unlock($lock);
        }
    }

    // ------------------------------------------------------------------ 2. Sichern ------------------------------

    /**
     * @return array{modified:list<string>,carry:list<string>,warnings:list<string>,removed:list<string>}
     * @throws UpdateFailed
     */
    public function backup(string $id): array
    {
        $lock = $this->lock();
        try {
            $s = $this->requirePhase($id, ['entpackt', 'gesichert']);
            $m = $this->verifyStored($id);
            $this->verifyPrepared($id, $m);
            $plan = $this->inspect($id, $m);
            $this->preflight($id, 0);
            Maintenance::on($this->dataDir, $this->now());
            // Datenbankkopie (D1): eigene Kopie dieses Vorgangs, unter Zwischennamen, dann umbenennen
            $db = $this->dataDir . '/lichtkammer.sqlite';
            $target = $this->u . '/db-vor-' . $id . '.sqlite';
            if (is_file($db) && !is_file($target)) {
                $need = (int) filesize($db) * 2;
                if ($this->free() < $need) {
                    throw new UpdateFailed('platz', 'Datenbankkopie');
                }
                $tmp = $target . '.' . getmypid() . '.tmp';
                @unlink($tmp);
                $old = umask(0077);
                try {
                    $pdo = new \PDO('sqlite:' . $db, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
                    $pdo->exec('PRAGMA busy_timeout = 5000');
                    $pdo->exec('VACUUM INTO ' . $pdo->quote($tmp));
                    $pdo = null;
                    if (!@rename($tmp, $target)) {
                        throw new UpdateFailed('db_sicherung', 'rename');
                    }
                } catch (UpdateFailed $e) {
                    @unlink($tmp);
                    throw $e;
                } catch (\Throwable) {
                    @unlink($tmp);
                    throw new UpdateFailed('db_sicherung', 'VACUUM INTO');
                } finally {
                    umask($old);
                }
            }
            $this->fault('backup:db');
            // alte public/-Dateien, die ersetzt oder entfernt werden (und immer .htaccess und index.php)
            $alt = $this->u . '/alt-' . $id . '/public';
            $this->mkdir($alt);
            foreach ($plan['publicTouched'] as $rel) {
                $src = $this->publicDir . '/' . $rel;
                if (is_file($src) && !is_link($src)) {
                    $this->copyFile($src, $alt . '/' . $rel, 0644);
                }
                $this->fault('backup:public:' . $rel);
            }
            if ($s['phase'] === 'entpackt') {
                $this->writeState($id, 'gesichert');
            }
            $this->log('gesichert', $id, ['modified' => count($plan['modified']), 'carry' => count($plan['carry'])]);
            return ['modified' => $plan['modified'], 'carry' => $plan['carry'], 'warnings' => $plan['warnings'], 'removed' => $plan['removed']];
        } finally {
            $this->unlock($lock);
        }
    }

    // ------------------------------------------------------------------ 3. Tauschen -----------------------------

    /**
     * Danach nichts mehr aus dem alten Code nachladen (T5): alles Nötige wird vor dem ersten rename geladen oder berechnet,
     * danach nur rename, Zustand schreiben. Die Oberfläche leitet anschließend in einer NEUEN Anfrage weiter.
     *
     * @return array{warnings:list<string>}
     * @throws UpdateFailed
     */
    public function swap(string $id): array
    {
        // T5: den ganzen laufenden Code jetzt laden, auch was die Anfrage erst nach dem Umschalten braucht (Response, SecurityHeaders …)
        $this->preloadCode();
        $lock = $this->lock();
        $siteLock = null;
        try {
            $s = $this->requirePhase($id, ['gesichert', 'getauscht']);
            $m = $this->verifyStored($id);
            $neu = $this->u . '/neu-' . $id;
            $altApp = $this->u . '/alt-' . $id . '/app';
            $warnings = [];
            $appDone = is_dir($altApp) && !is_dir($neu . '/app') && is_dir($this->appDir);
            if ($s['phase'] === 'getauscht' && $appDone) {
                return ['warnings' => []];
            }
            $this->verifyPrepared($id, $m);          // Z1: unmittelbar vor dem Tausch noch einmal hashen
            $this->preflight($id, 0);
            $plan = $this->inspect($id, $m);
            // Sperre des Builders (A4): kein Veröffentlichen parallel
            if (is_dir($this->dataDir . '/site')) {
                $siteLock = @fopen($this->dataDir . '/site/.lock', 'c');
                if ($siteLock === false || !flock($siteLock, LOCK_EX | LOCK_NB)) {
                    throw new UpdateFailed('veroeffentlichen_laeuft');
                }
            }
            Maintenance::on($this->dataDir, $this->now());
            // T1: neuer app-Ordner = Paket + alles Eigene aus dem alten (.env). Quelle ist der alte Stand, egal wo er gerade liegt.
            if (is_dir($neu . '/app')) {
                $this->carryOver($m, $neu . '/app', is_dir($altApp) ? $altApp : $this->appDir, $plan);
                $this->fault('swap:carry');
            }
            // .htaccess (T3) vorab berechnen: nach dem Umschalten wird nichts mehr gelesen oder geladen
            $htNew = $neu . '/public/.htaccess';
            $htMerged = null;
            $htWhy = null;
            if (is_file($htNew)) {
                $cur = is_file($this->publicDir . '/.htaccess') ? (string) file_get_contents($this->publicDir . '/.htaccess') : null;
                $htMerged = HtaccessBlock::merge($cur, (string) file_get_contents($htNew), $htWhy);
                if ($htMerged === null && $htWhy !== 'gleich') {
                    $warnings[] = 'htaccess_manuell';
                }
            }
            // Ablauf festlegen: public ohne index.php/.htaccess (assets zuerst), entfernte Dateien, app, .htaccess, index.php (T6)
            $files = [];
            foreach (array_keys($m->files) as $p) {
                if (str_starts_with($p, 'public/') && $p !== 'public/index.php' && $p !== 'public/.htaccess' && $this->isInstall($p)) {
                    $files[] = substr($p, 7);
                }
            }
            usort($files, static fn (string $a, string $b): int => [str_starts_with($a, 'assets/') ? 0 : 1, $a] <=> [str_starts_with($b, 'assets/') ? 0 : 1, $b]);
            $pubOld = $this->publicDir;
            $app = $this->appDir;
            $this->writePending($id, $m);
            $this->fault('swap:pending');
            // --- ab hier nur noch Dateisystem-Funktionen ---
            foreach ($files as $rel) {
                $this->placePublic($neu . '/public/' . $rel, $pubOld . '/' . $rel, $m->files['public/' . $rel]['sha256']);
                $this->fault('swap:public:' . $rel);
            }
            foreach ($plan['removed'] as $rel) {
                if (is_file($pubOld . '/' . $rel) && !is_link($pubOld . '/' . $rel)) {
                    $this->ensureDir(dirname($this->u . '/alt-' . $id . '/public/' . $rel));
                    @rename($pubOld . '/' . $rel, $this->u . '/alt-' . $id . '/public/' . $rel);
                }
                $this->fault('swap:removed:' . $rel);
            }
            $this->fault('swap:app:before');
            if (is_dir($neu . '/app')) {
                if (is_dir($app)) {
                    if (is_dir($altApp)) {
                        throw new UpdateFailed('zustand_unklar', 'app und alt/app');
                    }
                    if (!@rename($app, $altApp)) {
                        throw new UpdateFailed('rename', 'app');
                    }
                }
                $this->fault('swap:app:mid');
                if (!@rename($neu . '/app', $app)) {
                    throw new UpdateFailed('rename', 'neu/app');
                }
            } elseif (!is_dir($app)) {
                throw new UpdateFailed('zustand_unklar', 'kein app');
            }
            $this->fault('swap:app:after');
            if ($htMerged !== null) {
                $tmp = $pubOld . '/.lk-neu-' . $id;
                if (@file_put_contents($tmp, $htMerged) === false || !@rename($tmp, $pubOld . '/.htaccess')) {
                    @unlink($tmp);
                    throw new UpdateFailed('schreiben', '.htaccess');
                }
                @chmod($pubOld . '/.htaccess', 0644);
                $this->fault('swap:htaccess');
                $h = $this->health !== null ? ($this->health)() : true;
                if ($h === null) {
                    $warnings[] = 'health_unklar';
                } elseif ($h === false) {
                    $old = $this->u . '/alt-' . $id . '/public/.htaccess';
                    if (is_file($old)) {
                        @copy($old, $tmp);
                        @rename($tmp, $pubOld . '/.htaccess');
                    }
                    $warnings[] = 'htaccess_zurueck';
                }
            }
            $this->placePublic($neu . '/public/index.php', $pubOld . '/index.php', $m->files['public/index.php']['sha256']);
            $this->fault('swap:index');
            $this->opcacheReset();
            $this->writeState($id, 'getauscht');
            $this->log('getauscht', $id, ['warnings' => $warnings]);
            return ['warnings' => $warnings];
        } finally {
            if ($siteLock) {
                flock($siteLock, LOCK_UN);
                fclose($siteLock);
            }
            $this->unlock($lock);
        }
    }

    // ------------------------------------------------------------------ 4. danach -------------------------------

    public function markMigrated(string $id): void
    {
        $lock = $this->lock();
        try {
            $this->requirePhase($id, ['getauscht', 'migriert']);
            $this->writeState($id, 'migriert');
            $this->log('migriert', $id, []);
        } finally {
            $this->unlock($lock);
        }
    }

    /** Der neue Stand hat eine Admin-Anfrage vollständig bedient: Frist und Wartung enden, alte Vorgänge werden aufgeräumt. */
    public function confirm(string $id): void
    {
        $lock = $this->lock();
        try {
            $this->requirePhase($id, ['getauscht', 'migriert']);
            @unlink($this->u . '/pending.json');
            @unlink($this->publicDir . '/' . self::POINTER);
            Maintenance::off($this->dataDir);
            $this->writeState($id, 'bestaetigt');
            foreach (scandir($this->u) ?: [] as $b) { // alles Ältere weg; alt-<id> bleibt bis zum nächsten erfolgreichen Update
                if (preg_match('/^(alt|neu|verworfen|paket)-/', $b) === 1 && !str_contains($b, '-' . $id)) {
                    $p = $this->u . '/' . $b;
                    is_dir($p) ? $this->rrm($p) : @unlink($p);
                }
            }
            $this->rrm($this->u . '/neu-' . $id);
            @unlink($this->u . '/paket-' . $id . '.zip');
            foreach (scandir($this->u) ?: [] as $b) { // Datenbankkopien früherer Updates: sonst wächst update/ mit jedem Update um eine ganze Datenbank
                if (preg_match('/^db-vor-[0-9a-f]{16}\.sqlite$/D', $b) === 1 && $b !== 'db-vor-' . $id . '.sqlite') {
                    @unlink($this->u . '/' . $b);
                }
            }
            $this->log('bestaetigt', $id, []);
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Zurück zur alten Version (Code, nie die Datenbank). Gibt zurück, ob eine Datenbank-Sicherung angeboten werden soll
     * und ob schon migriert wurde (dann warnt die Oberfläche, dass neuere Eingaben beim Rückspielen verloren gehen, F4).
     *
     * @return array{dbBackup:?string,migrated:bool}
     */
    public function rollback(string $id): array
    {
        // Wie in swap() (T5): Wird aus dem neuen Stand zurückgestellt, liegt danach der ALTE Code in app/. Alles, was unten
        // gebraucht wird (auch Klassen, die der alte Stand gar nicht kennt), ist darum vorher geladen.
        $this->preloadCode();
        $lock = $this->lock();
        try {
            $s = $this->state();
            if ($s === null || $s['id'] !== $id) {
                throw new UpdateFailed('kein_vorgang');
            }
            if (in_array($s['phase'], ['bestaetigt', 'zurueckgestellt', 'abgebrochen'], true)) {
                throw new UpdateFailed('nicht_zurueckstellbar', $s['phase']);
            }
            $migrated = $s['phase'] === 'migriert';
            $neu = $this->u . '/neu-' . $id;
            $alt = $this->u . '/alt-' . $id;
            if ($s['phase'] === 'entpackt') {
                $this->rrm($neu);
                $this->rrm($alt);
                @unlink($this->u . '/paket-' . $id . '.zip');
                Maintenance::off($this->dataDir);
                $this->writeState($id, 'abgebrochen');
                $this->log('abgebrochen', $id, []);
                return ['dbBackup' => $this->dbBackup($id), 'migrated' => false];
            }
            // reihum zurück: index.php, .htaccess, app, übrige public-Dateien
            $m = null;
            try {
                $m = $this->verifyStored($id);
            } catch (UpdateFailed) { // Paket nicht mehr prüfbar: trotzdem aus der Sicherung zurück, nur Neues bleibt liegen
            }
            $pub = $this->publicDir;
            $backup = is_dir($alt . '/public') ? $this->walk($alt . '/public') : [];
            uksort($backup, static fn (string $a, string $b): int => [$a === 'index.php' ? 0 : ($a === '.htaccess' ? 1 : (str_starts_with($a, 'assets/') ? 3 : 2)), $a]
                <=> [$b === 'index.php' ? 0 : ($b === '.htaccess' ? 1 : (str_starts_with($b, 'assets/') ? 3 : 2)), $b]);
            foreach (['index.php', '.htaccess'] as $first) {
                if (isset($backup[$first])) {
                    $this->copyFile($backup[$first], $pub . '/' . $first, 0644);
                    unset($backup[$first]);
                }
            }
            $this->fault('rollback:public-first');
            $this->restoreApp($alt . '/app', $this->appDir, $this->u . '/verworfen-' . $id);
            $this->fault('rollback:app');
            foreach ($backup as $rel => $abs) {
                $this->copyFile($abs, $pub . '/' . $rel, 0644);
            }
            if ($m !== null) { // Dateien, die erst das neue Paket mitbrachte
                foreach (array_keys($m->files) as $p) {
                    if (str_starts_with($p, 'public/') && !isset($backup[substr($p, 7)]) && !in_array(substr($p, 7), ['index.php', '.htaccess'], true)
                        && $this->isInstall($p)) {
                        $f = $pub . '/' . substr($p, 7);
                        if (is_file($f) && !is_link($f) && hash_file('sha256', $f) === $m->files[$p]['sha256']) {
                            @unlink($f);
                        }
                    }
                }
            }
            $this->opcacheReset();
            @unlink($this->u . '/pending.json');
            @unlink($pub . '/' . self::POINTER);
            Maintenance::off($this->dataDir);
            $this->writeState($id, 'zurueckgestellt');
            $this->log('zurueckgestellt', $id, ['migrated' => $migrated]);
            return ['dbBackup' => $this->dbBackup($id), 'migrated' => $migrated];
        } finally {
            $this->unlock($lock);
        }
    }

    /** Nach einem Abbruch (zweiter Aufruf): macht dort weiter, wo der Vorgang steht. Gibt die erreichte Phase zurück. */
    public function next(string $id): string
    {
        $s = $this->state();
        if ($s === null || $s['id'] !== $id) {
            throw new UpdateFailed('kein_vorgang');
        }
        switch ($s['phase']) {
            case 'entpackt':
                $this->backup($id);
                return 'gesichert';
            case 'gesichert':
                $this->swap($id);
                return 'getauscht';
            default:
                return $s['phase'];
        }
    }

    // ------------------------------------------------------------------ Vorabprüfung (A1) ----------------------

    /** @throws UpdateFailed */
    private function preflight(?string $id, int $unpacked): void
    {
        $w = $this->writable ?? static fn (string $d): bool => is_dir($d) && is_writable($d);
        foreach ([dirname($this->appDir), $this->publicDir, $this->u] as $d) {
            if (!$w($d)) {
                throw new UpdateFailed('nicht_schreibbar', basename($d));
            }
        }
        // Nach einem halben Tausch (app/ fehlt kurz) liegt der alte Stand unter alt-<id>/app
        $src = $id !== null && is_dir($this->u . '/alt-' . $id . '/app') ? $this->u . '/alt-' . $id . '/app' : $this->appDir;
        if (is_link($this->appDir) || (!is_dir($this->appDir) && $src === $this->appDir) || is_link($this->publicDir)) {
            throw new UpdateFailed('aufbau', 'app oder public');
        }
        // T2: der Datenordner muss außerhalb des Webroots liegen, sonst wären vorbereitete PHP-Dateien aufrufbar
        $data = realpath($this->dataDir);
        $pub = realpath($this->publicDir);
        if ($data === false || $pub === false || $data === $pub || str_starts_with($data . '/', $pub . '/')) {
            throw new UpdateFailed('daten_im_webroot');
        }
        // Umbenennen vom Datenordner in den Webroot und in den Elternordner von app/ muss gehen (U0 prüft es auf dem Server noch einmal)
        // Mit einem ORDNER probieren, nicht mit einer Datei: PHP weicht beim Umbenennen einer Datei über eine Dateisystemgrenze auf
        // Kopieren aus (klappt), bei einem Ordner nicht (Fehler „Invalid cross-device link“). Getauscht werden aber Ordner (app/).
        foreach ([$this->publicDir, dirname($this->appDir)] as $d) {
            $tag = bin2hex(random_bytes(4));
            $a = $this->u . '/probe-' . $tag;
            $b = $d . '/.lk-probe-' . $tag;
            if (!@mkdir($a, 0700) || @file_put_contents($a . '/x', 'x') === false) {
                @unlink($a . '/x');
                @rmdir($a);
                throw new UpdateFailed('platz', 'schreiben');
            }
            $ok = @rename($a, $b);
            foreach ([$a, $b] as $left) {
                @unlink($left . '/x');
                @rmdir($left);
            }
            if (!$ok) {
                throw new UpdateFailed('rename_nicht_moeglich');
            }
        }
        // Platz: das Dreifache des Entpackten, dazu die Datenbank zweimal (D1)
        $db = $this->dataDir . '/lichtkammer.sqlite';
        $need = $unpacked * 3 + (is_file($db) ? (int) filesize($db) * 2 : 0) + 5_000_000;
        if ($this->free() < $need) {
            throw new UpdateFailed('platz', 'zu wenig freier Platz');
        }
        if ($this->requireEnv && !is_file($src . '/.env')) { // T1: ohne .env im alten Stand gibt es nichts zu übernehmen
            throw new UpdateFailed('env_fehlt', 'app/.env');
        }
    }

    // ------------------------------------------------------------------ Entpacken ------------------------------

    private function extract(string $zipPath, CheckResult $res, string $neu): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new UpdateFailed('zip_unlesbar');
        }
        try {
            $first = $zip->getNameIndex(0, ZipArchive::FL_UNCHANGED);
            $root = is_string($first) ? substr($first, 0, (int) strpos($first, '/')) : '';
            if ($root === '') {
                throw new UpdateFailed('zip_unlesbar', 'Wurzel');
            }
            $install = array_flip($res->install);
            foreach ($res->manifest->files as $p => $f) {
                if (!isset($install[$p])) {
                    continue;
                }
                $this->writeFromZip($zip, $root . '/' . $p, $neu . '/' . $p, $f['size'], $f['sha256']);
            }
            foreach (PackagePolicy::SIGNATURE_FILES as $sf) {
                $st = $zip->statName($root . '/' . $sf, ZipArchive::FL_UNCHANGED);
                if ($st !== false) {
                    $this->writeFromZip($zip, $root . '/' . $sf, $neu . '/' . $sf, (int) $st['size'], null);
                }
            }
            // das Manifest der installierten Version liegt in app/ (T4)
            foreach (['MANIFEST.json', 'MANIFEST.sig'] as $sf) {
                $this->copyFile($neu . '/' . $sf, $neu . '/app/' . $sf, 0644);
            }
        } finally {
            $zip->close();
        }
    }

    private function writeFromZip(ZipArchive $zip, string $name, string $dest, int $size, ?string $sha): void
    {
        $in = $zip->getStream($name);
        if ($in === false) {
            throw new UpdateFailed('zip_lesefehler');
        }
        $this->ensureDir(dirname($dest));
        $out = @fopen($dest, 'xb');
        if ($out === false) {
            fclose($in);
            throw new UpdateFailed('schreiben', basename($dest));
        }
        $h = hash_init('sha256');
        $n = 0;
        try {
            while (!feof($in)) {
                $c = fread($in, 65536);
                if ($c === false) {
                    throw new UpdateFailed('zip_lesefehler');
                }
                $n += strlen($c);
                if ($n > $size) {
                    throw new UpdateFailed('groesse_abweichend');
                }
                hash_update($h, $c);
                if ($c !== '' && @fwrite($out, $c) !== strlen($c)) {
                    throw new UpdateFailed('schreiben', 'Platte voll?');
                }
            }
        } finally {
            fclose($in);
            fclose($out);
        }
        if ($n !== $size || ($sha !== null && !hash_equals($sha, hash_final($h)))) {
            throw new UpdateFailed('pruefsumme', basename($dest));
        }
        @chmod($dest, 0644); // Rechte nie aus dem Zip
    }

    // ------------------------------------------------------------------ Prüfen des Abgelegten (Z1) -------------

    /** Signatur des abgelegten Manifests neu prüfen und alles daraus ableiten. @throws UpdateFailed */
    private function verifyStored(string $id): Manifest
    {
        $neu = $this->u . '/neu-' . $id;
        $bytes = @file_get_contents($neu . '/MANIFEST.json', false, null, 0, Manifest::MAX_BYTES + 1);
        $sig = @file_get_contents($neu . '/MANIFEST.sig', false, null, 0, Signature::SIG_BYTES + 1);
        if (!is_string($bytes) || !is_string($sig) || strlen($bytes) > Manifest::MAX_BYTES || strlen($sig) !== Signature::SIG_BYTES) {
            throw new UpdateFailed('manifest_fehlt');
        }
        $keys = $this->releaseKeys ?? PublicKey::release();
        $by = Signature::verifyAny(Signature::PREFIX_RELEASE, $bytes, $sig, $keys);
        if ($by === null) {
            throw new UpdateFailed('signatur_ungueltig');
        }
        try {
            $m = Manifest::parse($bytes);
        } catch (PackageRejected $e) {
            throw new UpdateFailed('manifest_ungueltig', $e->reason);
        }
        if ($m->keyId !== $by) {
            throw new UpdateFailed('signatur_ungueltig', 'key_id');
        }
        // Ändert das Paket die Schlüsselliste, muss die Wurzelsignatur auch jetzt noch stimmen
        // Nach einem halben Tausch (app/ fehlt kurz oder ist schon neu) gilt der Stand von vorher: alt-<id>/app und alt-<id>/public/index.php
        $installed = is_dir($this->u . '/alt-' . $id . '/app') ? $this->u . '/alt-' . $id . '/app' : $this->appDir;
        $oldIndex = $this->u . '/alt-' . $id . '/public/index.php';
        $inst = @hash_file('sha256', $installed . '/src/Update/PublicKey.php');
        $core = TrustCore::installed($installed, is_file($oldIndex) ? $oldIndex : $this->publicDir . '/index.php');
        if (TrustCore::needsRoot($m, $inst === false ? null : $inst, $core)) {
            $rs = @file_get_contents($neu . '/MANIFEST.root.sig', false, null, 0, Signature::SIG_BYTES + 1);
            if (!is_string($rs) || Signature::verifyAny(Signature::PREFIX_ROOT, $bytes, $rs, $this->rootKeys ?? PublicKey::root()) === null) {
                throw new UpdateFailed('root_signatur_ungueltig');
            }
        }
        return $m;
    }

    /** Alle vorbereiteten Dateien erneut gegen das Manifest hashen; nichts darf fehlen oder zusätzlich da sein. @throws UpdateFailed */
    private function verifyPrepared(string $id, Manifest $m): void
    {
        $neu = $this->u . '/neu-' . $id;
        $altApp = $this->u . '/alt-' . $id . '/app';
        $appMoved = is_dir($altApp) && !is_dir($neu . '/app'); // app/ ist schon getauscht: dann gibt es nur noch public
        $expect = [];
        foreach ($m->files as $p => $f) {
            if (!$this->isInstall($p)) {
                continue;
            }
            $expect[$p] = $f;
        }
        foreach ($expect as $p => $f) {
            if ($appMoved && str_starts_with($p, 'app/')) {
                continue;
            }
            $file = $neu . '/' . $p;
            if (!is_file($file) || is_link($file)) {
                if (str_starts_with($p, 'public/') && $this->publicPlaced($p, $f['sha256'])) {
                    continue; // schon an Ort und Stelle (Wiederaufnahme)
                }
                throw new UpdateFailed('vorbereitet_unvollstaendig', basename($p));
            }
            if (filesize($file) !== $f['size'] || !hash_equals($f['sha256'], (string) hash_file('sha256', $file))) {
                throw new UpdateFailed('vorbereitet_veraendert', basename($p));
            }
        }
        foreach (['public'] as $top) { // zusätzliche Dateien im vorbereiteten public: nie
            if (is_dir($neu . '/' . $top)) {
                foreach (array_keys($this->walk($neu . '/' . $top)) as $rel) {
                    if (!isset($expect[$top . '/' . $rel])) {
                        throw new UpdateFailed('vorbereitet_zusaetzlich', basename($rel));
                    }
                }
            }
        }
        if (is_dir($neu . '/app') && !$this->appHasOnlyManifestFiles($neu . '/app', $expect)) {
            // Eigenes aus einem früheren, abgebrochenen Versuch wird in swap() ohnehin neu aufgebaut: dort zuerst bereinigen
            $this->cleanApp($neu . '/app', $expect);
        }
    }

    private function isInstall(string $p): bool
    {
        try {
            return PackagePolicy::classify($p) === PackagePolicy::INSTALL;
        } catch (PackageRejected) {
            return false;
        }
    }

    private function publicPlaced(string $p, string $sha): bool
    {
        $f = $this->publicDir . '/' . substr($p, 7);
        return is_file($f) && !is_link($f) && hash_equals($sha, (string) hash_file('sha256', $f));
    }

    /** @param array<string,array{size:int,sha256:string}> $expect */
    private function appHasOnlyManifestFiles(string $dir, array $expect): bool
    {
        foreach (array_keys($this->walk($dir)) as $rel) {
            if (!isset($expect['app/' . $rel]) && !in_array($rel, ['MANIFEST.json', 'MANIFEST.sig'], true)) {
                return false;
            }
        }
        return true;
    }

    /** Entfernt aus dem vorbereiteten app/ alles, was nicht aus dem Paket stammt (frühere Übernahme), und prüft den Rest. */
    private function cleanApp(string $dir, array $expect): void
    {
        foreach ($this->walk($dir) as $rel => $abs) {
            if (!isset($expect['app/' . $rel]) && !in_array($rel, ['MANIFEST.json', 'MANIFEST.sig'], true)) {
                @unlink($abs);
            }
        }
    }

    // ------------------------------------------------------------------ Bestand und Übernahme (T1, T4) ---------

    /**
     * @return array{modified:list<string>,carry:list<string>,warnings:list<string>,removed:list<string>,publicTouched:list<string>}
     * @throws UpdateFailed
     */
    private function inspect(string $id, Manifest $m): array
    {
        $altApp = $this->u . '/alt-' . $id . '/app';
        $src = is_dir($altApp) ? $altApp : $this->appDir; // nach einem halben Tausch liegt der alte Stand unter alt-<id>
        $old = $this->installedManifest($src);
        $warnings = [];
        $modified = [];
        $removed = [];
        $touched = ['index.php', '.htaccess'];
        $newApp = [];
        foreach (array_keys($m->files) as $p) {
            if (str_starts_with($p, 'app/')) {
                $newApp[substr($p, 4)] = true;
            }
            if (str_starts_with($p, 'public/') && $this->isInstall($p)) {
                $touched[] = substr($p, 7);
            }
        }
        $oldApp = [];
        if ($old === null) {
            $warnings[] = 'altmanifest_fehlt';
        } else {
            foreach ($old->files as $p => $f) {
                if (!$this->isInstall($p)) {
                    continue;
                }
                if (str_starts_with($p, 'app/')) {
                    $oldApp[substr($p, 4)] = true;
                    $cur = $src . '/' . substr($p, 4);
                } else {
                    $cur = $this->publicDir . '/' . substr($p, 7);
                    if (!isset($m->files[$p])) {
                        $removed[] = substr($p, 7);
                        $touched[] = substr($p, 7);
                    }
                }
                if (is_file($cur) && !is_link($cur) && $p !== 'public/.htaccess' && !hash_equals($f['sha256'], (string) hash_file('sha256', $cur))) {
                    $modified[] = $p;
                }
            }
        }
        $carry = [];
        foreach ($this->walk($src) as $rel => $abs) {
            if (in_array($rel, ['MANIFEST.json', 'MANIFEST.sig'], true) || isset($newApp[$rel]) || isset($oldApp[$rel])) {
                continue;
            }
            $carry[] = $rel;
        }
        sort($carry);
        return ['modified' => $modified, 'carry' => $carry, 'warnings' => $warnings, 'removed' => $removed, 'publicTouched' => array_values(array_unique($touched))];
    }

    private function installedManifest(string $appDir): ?Manifest
    {
        $b = @file_get_contents($appDir . '/MANIFEST.json', false, null, 0, Manifest::MAX_BYTES + 1);
        $s = @file_get_contents($appDir . '/MANIFEST.sig', false, null, 0, Signature::SIG_BYTES + 1);
        if (!is_string($b) || !is_string($s) || strlen($b) > Manifest::MAX_BYTES || strlen($s) !== Signature::SIG_BYTES
            || Signature::verifyAny(Signature::PREFIX_RELEASE, $b, $s, $this->releaseKeys ?? PublicKey::release()) === null) {
            return null;
        }
        try {
            return Manifest::parse($b);
        } catch (PackageRejected) {
            return null;
        }
    }

    /** @param array{carry:list<string>} $plan @throws UpdateFailed */
    private function carryOver(Manifest $m, string $newApp, string $oldApp, array $plan): void
    {
        $expect = [];
        foreach (array_keys($m->files) as $p) {
            $expect[$p] = true;
        }
        $this->cleanApp($newApp, $expect);
        $total = 0;
        foreach ($plan['carry'] as $rel) {
            $src = $oldApp . '/' . $rel;
            $sz = (int) filesize($src);
            $total += $sz;
            if ($total > self::MAX_CARRY_BYTES) {
                throw new UpdateFailed('eigene_dateien_zu_gross');
            }
            $perm = $rel === '.env' ? 0600 : ((int) fileperms($src) & 0777);
            $this->copyFile($src, $newApp . '/' . $rel, $perm === 0 ? 0600 : $perm);
            if (hash_file('sha256', $src) !== hash_file('sha256', $newApp . '/' . $rel)) {
                throw new UpdateFailed('uebernahme', $rel);
            }
        }
        if ($this->requireEnv && !is_file($newApp . '/.env')) {
            throw new UpdateFailed('env_fehlt', 'neu/app/.env');
        }
    }

    // ------------------------------------------------------------------ Dateisystem ----------------------------

    private function placePublic(string $from, string $to, string $sha): void
    {
        if (is_file($to) && !is_link($to) && hash_equals($sha, (string) hash_file('sha256', $to))) {
            @unlink($from);
            return;
        }
        if (!is_file($from)) {
            throw new UpdateFailed('zustand_unklar', basename($to));
        }
        $dir = dirname($to);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new UpdateFailed('schreiben', basename($dir));
        }
        if (!@rename($from, $to)) {
            throw new UpdateFailed('rename', basename($to));
        }
    }

    private function restoreApp(string $altApp, string $app, string $discard): void
    {
        if (!is_dir($altApp)) {
            if (is_dir($app)) { // nie getauscht
                return;
            }
            throw new UpdateFailed('zustand_unklar', 'kein app, keine Sicherung');
        }
        if (is_dir($app)) {
            $this->rrm($discard);
            if (!@rename($app, $discard)) {
                throw new UpdateFailed('rename', 'app');
            }
        }
        $this->fault('rollback:app:mid');
        if (!@rename($altApp, $app)) {
            throw new UpdateFailed('rename', 'alt/app');
        }
    }

    /** @return array<string,string> relativer Pfad => absoluter Pfad (nur Dateien; Sondertypen sind ein Fehler) */
    private function walk(string $dir): array
    {
        $out = [];
        if (!is_dir($dir)) {
            return $out;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY);
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isLink() || (!$f->isFile() && !$f->isDir())) {
                throw new UpdateFailed('sondertyp', basename($f->getPathname()));
            }
            if ($f->isFile()) {
                $out[substr($f->getPathname(), strlen($dir) + 1)] = $f->getPathname();
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    private function copyFile(string $from, string $to, int $mode): void
    {
        $this->ensureDir(dirname($to));
        $tmp = dirname($to) . '/.lk-tmp-' . bin2hex(random_bytes(4));
        if (!@copy($from, $tmp)) {
            @unlink($tmp);
            throw new UpdateFailed('schreiben', basename($to));
        }
        if (filesize($tmp) !== filesize($from)) {
            @unlink($tmp);
            throw new UpdateFailed('schreiben', 'Platte voll?');
        }
        @chmod($tmp, $mode);
        if (!@rename($tmp, $to)) {
            @unlink($tmp);
            throw new UpdateFailed('rename', basename($to));
        }
    }

    private function ensureDir(string $d): void
    {
        if (!is_dir($d) && !@mkdir($d, 0755, true) && !is_dir($d)) {
            throw new UpdateFailed('schreiben', basename($d));
        }
    }

    private function mkdir(string $d): void
    {
        if (!@mkdir($d, 0700, true) && !is_dir($d)) {
            throw new UpdateFailed('schreiben', basename($d));
        }
    }

    private function rrm(string $d): void
    {
        if (is_link($d) || is_file($d)) {
            @unlink($d);
            return;
        }
        if (!is_dir($d)) {
            return;
        }
        foreach (scandir($d) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                $this->rrm($d . '/' . $e);
            }
        }
        @rmdir($d);
    }

    private function ensureUpdateDir(): void
    {
        if (!is_dir($this->dataDir)) {
            throw new UpdateFailed('aufbau', 'Datenordner');
        }
        if (!is_dir($this->u)) {
            $old = umask(0077);
            $ok = @mkdir($this->u, 0700, true);
            umask($old);
            if (!$ok && !is_dir($this->u)) {
                throw new UpdateFailed('nicht_schreibbar', 'update');
            }
        }
    }

    /** @return resource */
    private function lock()
    {
        $this->ensureUpdateDir();
        $h = @fopen($this->u . '/.lock', 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            throw new UpdateFailed('gesperrt', 'ein anderer Update-Schritt läuft');
        }
        return $h;
    }

    /** @param resource $h */
    private function unlock($h): void
    {
        flock($h, LOCK_UN);
        fclose($h);
    }

    /** @param list<string> $phases @return array{id:string,phase:string,at:int} */
    private function requirePhase(string $id, array $phases): array
    {
        $s = $this->state();
        if (!self::validId($id) || $s === null || $s['id'] !== $id) {
            throw new UpdateFailed('kein_vorgang');
        }
        if (!in_array($s['phase'], $phases, true)) {
            throw new UpdateFailed('falsche_phase', $s['phase']);
        }
        return $s;
    }

    private function writeState(string $id, string $phase): void
    {
        $this->writeJson($this->u . '/state.json', ['id' => $id, 'phase' => $phase, 'at' => $this->now()]);
    }

    private function writePending(string $id, Manifest $m): void
    {
        $this->writeJson($this->u . '/pending.json', [
            'id' => $id, 'deadline' => $this->now() + self::GRACE, 'version' => $m->appVersion, 'db_compatible' => $m->backwardCompatibleDb,
        ]);
        // Hinweis für index.php, wo der Update-Ordner liegt (index.php kennt die Konfiguration noch nicht)
        $tmp = $this->publicDir . '/.lk-neu-pointer';
        if (@file_put_contents($tmp, $this->u . "\n" . $this->appDir . "\n") === false || !@rename($tmp, $this->publicDir . '/' . self::POINTER)) {
            @unlink($tmp);
            throw new UpdateFailed('schreiben', 'Hinweisdatei');
        }
    }

    /** @param array<string,mixed> $data */
    private function writeJson(string $file, array $data): void
    {
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($data), LOCK_EX) === false) {
            @unlink($tmp);
            throw new UpdateFailed('schreiben', basename($file));
        }
        @chmod($tmp, 0600);
        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            throw new UpdateFailed('schreiben', basename($file));
        }
    }

    /** @param array<string,mixed> $extra */
    private function log(string $event, string $id, array $extra): void
    {
        $line = json_encode(['t' => $this->now(), 'id' => $id, 'e' => $event] + $extra) . "\n";
        $new = !is_file($this->u . '/log.jsonl');
        @file_put_contents($this->u . '/log.jsonl', $line, FILE_APPEND | LOCK_EX);
        if ($new) {
            @chmod($this->u . '/log.jsonl', 0600);
        }
    }

    private function free(): float
    {
        $f = $this->diskFree !== null ? ($this->diskFree)($this->dataDir) : @disk_free_space($this->dataDir);
        return $f === false ? PHP_FLOAT_MAX : (float) $f; // unbekannt: nicht blockieren (Webspace ohne Angabe)
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    private function fault(string $point): void
    {
        if ($this->fault !== null) {
            ($this->fault)($point);
        }
    }

    private function opcacheReset(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
    }
}

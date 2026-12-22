<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

use Lichtkammer\Auth\Clock;
use Lichtkammer\Auth\Database;
use Lichtkammer\Auth\Preflight;
use Lichtkammer\Auth\Schema;
use Lichtkammer\Config;

/**
 * Bindeglied zwischen Oberfläche (Admin/UpdatePages) und Updater (Entwurf 15, 10.2, 10.3, 10.6, 10.10): ob Update hier erlaubt ist
 * (R2), Kontext für den Prüfer, höchste gesehene Version (S5, Datenbank UND update/version.json), hochgeladene Zip-Dateien,
 * Merker built_version (U5) und die deutschen Fehlertexte. Schreibt nur unter <Datenordner>/update/ und in die Tabelle meta.
 */
final class UpdateService
{
    /**
     * Nur Tests: appDir, publicDir, releaseKeys, rootKeys (Listen key_id => Schlüssel), version (laufende Version),
     * health (Closure), prepared (nichts). Im Betrieb immer null.
     *
     * @var array<string,mixed>|null
     */
    public static ?array $test = null;

    public const UPLOAD_PATTERN = '/^[0-9a-f]{16}$/D';

    public function __construct(private readonly Config $config, private readonly Database $db, private readonly Clock $clock)
    {
    }

    public function appDir(): string
    {
        return rtrim((string) (self::$test['appDir'] ?? $this->config->appDir), '/');
    }

    public function publicDir(): string
    {
        return rtrim((string) (self::$test['publicDir'] ?? $this->config->publicDir), '/');
    }

    public function dataDir(): string
    {
        return rtrim($this->config->dataDir(), '/');
    }

    public function updateDir(): string
    {
        return $this->dataDir() . '/update';
    }

    /** Version des laufenden Codes (nur Tests dürfen sie überschreiben). */
    public static function running(): string
    {
        return (string) (self::$test['version'] ?? Config::VERSION);
    }

    /** Version des laufenden Codes. */
    public function version(): string
    {
        return self::running();
    }

    // ------------------------------------------------------------------ Wo ist Update erlaubt (R2) -------------

    /** Kurzcode, warum hier nicht aktualisiert werden kann, oder null (alles in Ordnung). */
    public function unavailable(): ?string
    {
        if ($this->config->get('LK_UPDATE') === '0') {
            return 'abgeschaltet';
        }
        if ($this->config->get('LK_RUNTIME') === 'docker') {
            return 'docker';
        }
        $app = realpath($this->appDir());
        $pub = realpath($this->publicDir());
        if ($app === false || $pub === false || dirname($app) !== $pub || is_dir(dirname($app) . '/.git')) {
            return 'entwicklung'; // app/ liegt nicht direkt im Webroot (Docker, Entwicklung) oder neben app/ liegt ein .git
        }
        $data = $this->dataDir();
        if ($data === '' || Preflight::inside($data, $pub)) {
            return 'daten_im_webroot';
        }
        if (!extension_loaded('zip') || !extension_loaded('sodium')) {
            return 'erweiterung';
        }
        if (!is_writable(dirname($app)) || !is_writable($pub)) {
            return 'nicht_schreibbar';
        }
        return null;
    }

    // ------------------------------------------------------------------ Bausteine -------------------------------

    public function updater(): Updater
    {
        $clock = $this->clock;
        $u = new Updater($this->appDir(), $this->publicDir(), $this->dataDir(), self::$test['releaseKeys'] ?? null, self::$test['rootKeys'] ?? null,
            static fn (): int => $clock->now());
        $u->health = self::$test['health'] ?? $this->healthProbe();
        return $u;
    }

    public function checker(): PackageChecker
    {
        return new PackageChecker(self::$test['releaseKeys'] ?? PublicKey::release(), self::$test['rootKeys'] ?? PublicKey::root());
    }

    public function context(): Context
    {
        [$max, $revoke] = $this->seen();
        $h = @hash_file('sha256', $this->appDir() . '/src/Update/PublicKey.php');
        return new Context($this->version(), $max, $revoke, PHP_VERSION, array_map('strtolower', get_loaded_extensions()), $this->config->keys(),
            $this->dbSchema(), $h === false ? null : $h, TrustCore::installed($this->appDir(), $this->publicDir() . '/index.php'));
    }

    public function dbSchema(): int
    {
        return (int) ($this->db->value("SELECT v FROM meta WHERE k = 'schema_version'") ?? 0);
    }

    /** Hat die Datenbank den Stand, den dieser Code erwartet (Migration lief)? */
    public function dbCurrent(): bool
    {
        return $this->dbSchema() >= count(Schema::migrations());
    }

    /**
     * Gegenprobe des Webservers nach dem Tausch der .htaccess (T3): Anfrage an /health. Nur wenn eine Antwort kommt und sie
     * nicht „ok“ ist, gilt die Probe als gescheitert (false); ist die Anfrage vom Server aus gar nicht möglich (Schleife gesperrt,
     * allow_url_fopen aus), lässt sich nichts beurteilen (null, die Oberfläche nennt das als Hinweis, Bericht 54 F6).
     *
     * @return \Closure():?bool
     */
    private function healthProbe(): \Closure
    {
        $base = $this->config->baseUrl();
        return static function () use ($base): ?bool {
            if ($base === '' || !preg_match('~^https?://~', $base) || !filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
                return null;
            }
            $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0, 'method' => 'GET', 'header' => "Connection: close\r\n"]]);
            $body = @file_get_contents(rtrim($base, '/') . '/health', false, $ctx, 0, 64);
            $hdr = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []); // PHP 8.4+: Funktion statt Magie-Variable
            $status = isset($hdr[0]) && preg_match('~^HTTP/\S+\s+(\d{3})~', (string) $hdr[0], $m) === 1 ? (int) $m[1] : 0;
            if ($body === false && $status === 0) {
                return null; // keine Antwort: nicht beurteilbar
            }
            return $status === 200 && str_starts_with((string) $body, 'ok');
        };
    }

    // ------------------------------------------------------------------ Höchste gesehene Version (S5) -----------

    /** @return array{0:string,1:string} höchste je eingespielte Version, Sperrgrenze „revoke_below“ (jeweils der höhere Wert aus Datenbank und Datei) */
    public function seen(): array
    {
        $max = $this->version();
        $revoke = '0.0.0';
        $file = json_decode((string) @file_get_contents($this->updateDir() . '/version.json'), true);
        $cand = [
            [(string) ($this->db->value("SELECT v FROM meta WHERE k = 'max_version_seen'") ?? ''), (string) ($this->db->value("SELECT v FROM meta WHERE k = 'revoke_below'") ?? '')],
            [is_array($file) ? (string) ($file['max'] ?? '') : '', is_array($file) ? (string) ($file['revoke_below'] ?? '') : ''],
        ];
        foreach ($cand as [$m, $r]) {
            if (Version::valid($m) && Version::compare($m, $max) > 0) {
                $max = $m;
            }
            if (Version::valid($r) && Version::compare($r, $revoke) > 0) {
                $revoke = $r;
            }
        }
        return [$max, $revoke];
    }

    /** Merkt sich Version und Sperrgrenze (nie sinkend), in der Datenbank und in update/version.json. */
    public function record(string $version, string $revokeBelow): void
    {
        [$max, $revoke] = $this->seen();
        if (Version::valid($version) && Version::compare($version, $max) > 0) {
            $max = $version;
        }
        if (Version::valid($revokeBelow) && Version::compare($revokeBelow, $revoke) > 0) {
            $revoke = $revokeBelow;
        }
        foreach (['max_version_seen' => $max, 'revoke_below' => $revoke] as $k => $v) {
            $this->db->run('INSERT INTO meta(k, v) VALUES(?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v', [$k, $v]);
        }
        $this->ensureDir();
        $f = $this->updateDir() . '/version.json';
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode(['max' => $max, 'revoke_below' => $revoke]), LOCK_EX) !== false) {
            @chmod($tmp, 0600);
            @rename($tmp, $f);
        }
    }

    // ------------------------------------------------------------------ Installierte Version / Manifest ---------

    /** Manifest der installierten Version (nur Anzeige, keine Prüfung der Signatur). */
    public function installedManifest(): ?Manifest
    {
        $raw = @file_get_contents($this->appDir() . '/MANIFEST.json', false, null, 0, Manifest::MAX_BYTES + 1);
        if ($raw === false || strlen($raw) > Manifest::MAX_BYTES) {
            return null;
        }
        try {
            return Manifest::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Manifest des vorbereiteten Pakets eines Vorgangs (nur Anzeige: die Signatur prüft der Updater bei jedem Schritt). */
    public function preparedManifest(string $id): ?Manifest
    {
        if (!Updater::validId($id)) {
            return null;
        }
        $raw = @file_get_contents($this->updateDir() . '/neu-' . $id . '/MANIFEST.json', false, null, 0, Manifest::MAX_BYTES + 1);
        if ($raw === false || strlen($raw) > Manifest::MAX_BYTES) {
            return null;
        }
        try {
            return Manifest::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------------ Hochgeladene Zip-Dateien ------------------

    public function ensureDir(): void
    {
        $u = $this->updateDir();
        if (!is_dir($u)) {
            @mkdir($u, 0700, true);
        }
        @chmod($u, 0700);
    }

    public function uploadPath(string $id): ?string
    {
        if (preg_match(self::UPLOAD_PATTERN, $id) !== 1) {
            return null;
        }
        $f = $this->updateDir() . '/upload-' . $id . '.zip';
        return is_file($f) && !is_link($f) ? $f : null;
    }

    /** Legt die hochgeladene Datei in den Arbeitsordner (ersetzt eine frühere), gibt die Kennung zurück oder null. */
    public function storeUpload(string $tmp): ?string
    {
        $this->ensureDir();
        $this->discardUploads();
        $id = bin2hex(random_bytes(8));
        $dest = $this->updateDir() . '/upload-' . $id . '.zip';
        if (!@move_uploaded_file($tmp, $dest) && !@copy($tmp, $dest)) {
            return null;
        }
        @chmod($dest, 0600);
        return $id;
    }

    public function discardUploads(?string $except = null): void
    {
        foreach (glob($this->updateDir() . '/upload-*.zip') ?: [] as $f) {
            if ($except === null || basename($f) !== 'upload-' . $except . '.zip') {
                @unlink($f);
            }
        }
    }

    /** Größte Zip-Datei, die dieser Server annimmt (Byte). */
    public function maxUpload(): int
    {
        $lim = static function (string $v): int {
            $v = trim($v);
            if ($v === '' || $v === '-1' || $v === '0') {
                return PHP_INT_MAX;
            }
            $n = (int) $v;
            return match (strtolower(substr($v, -1))) {
                'g' => $n * 1073741824,
                'm' => $n * 1048576,
                'k' => $n * 1024,
                default => $n,
            };
        };
        return min(PackageChecker::MAX_ZIP_BYTES, $lim((string) ini_get('upload_max_filesize')), $lim((string) ini_get('post_max_size')));
    }

    // ------------------------------------------------------------------ Veröffentlichen nach dem Update (U5) -----

    public function builtVersion(): ?string
    {
        $v = $this->db->value("SELECT v FROM meta WHERE k = 'built_version'");
        return is_string($v) && $v !== '' ? $v : null;
    }

    public function markBuilt(): void
    {
        $this->db->run("INSERT INTO meta(k, v) VALUES('built_version', ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v", [$this->version()]);
    }

    /** Muss die Seite wegen der Version neu veröffentlicht werden? (Es gibt schon eine veröffentlichte Fassung, und sie stammt nicht vom laufenden Code.) */
    public function needsRebuild(bool $hasRelease): bool
    {
        return $hasRelease && $this->builtVersion() !== $this->version();
    }

    // ------------------------------------------------------------------ Texte ------------------------------------

    /** Kurzcode (aus PackageRejected oder UpdateFailed) in einen deutschen Satz mit Handlungsanweisung. */
    public static function text(string $reason, string $detail = ''): string
    {
        $t = [
            'datei_fehlt' => 'Im Paket fehlt eine Datei, die es laut Inhaltsliste geben müsste. Bitte das Paket noch einmal von der Release-Seite laden.',
            'datei_zusaetzlich' => 'Im Paket liegt eine Datei, die nicht in der Inhaltsliste steht. Das Paket wurde verändert und wird nicht eingespielt.',
            'endung_nicht_erlaubt' => 'Das Paket enthält einen Dateityp, der in Lichtkammer-Paketen nicht vorkommt. Es wird nicht eingespielt.',
            'env_fehlt' => 'Die neue Version braucht eine Einstellung, die in Ihrer Konfiguration (Datei app/.env) noch fehlt. Bitte vor dem Update ergänzen; Näheres steht im Änderungsverlauf der neuen Version.',
            'erweiterung_fehlt' => 'Auf diesem Server fehlt eine PHP-Erweiterung, die für das Update nötig ist (zip oder sodium). Das Update per FTP bleibt möglich.',
            'groesse_abweichend' => 'Eine Datei im Paket hat nicht die angegebene Größe. Die Datei ist beschädigt: bitte noch einmal laden.',
            'manifest_ungueltig' => 'Das ist kein gültiges Lichtkammer-Paket (Inhaltsliste unlesbar). Bitte das Zip von der Release-Seite laden und nicht entpacken.',
            'name_doppelt' => 'Das Paket enthält doppelte Dateinamen und wird nicht eingespielt.',
            'name_ungueltig' => 'Das Paket enthält einen unzulässigen Dateinamen und wird nicht eingespielt.',
            'pfad_nicht_erlaubt' => 'Das Paket enthält Dateien an einem Ort, der für Updates nicht vorgesehen ist. Es wird nicht eingespielt.',
            'php_version' => 'Die neue Version braucht eine neuere PHP-Version als auf diesem Server eingestellt ist. Bitte zuerst PHP beim Anbieter hochstellen.',
            'root_signatur_fehlt' => 'Dieses Paket ändert die Schlüsselliste oder den Teil des Programms, der Updates prüft und zurückschaltet, und trägt dafür keine zweite Signatur (Wurzelschlüssel). Es wird nicht eingespielt.',
            'root_signatur_ungueltig' => 'Die zweite Signatur (Wurzelschlüssel) stimmt nicht. Das Paket wird nicht eingespielt.',
            'schema_zu_alt' => 'Das Paket ist älter als der Stand Ihrer Datenbank. Es wird nicht eingespielt.',
            'signatur_ungueltig' => 'Die Signatur stimmt nicht: Das Paket stammt nicht von Lichtkammer oder wurde verändert. Es wird nicht eingespielt. Bitte nur Dateien von der offiziellen Release-Seite verwenden.',
            'sondertyp' => 'Das Paket enthält Verknüpfungen oder andere Sonderdateien und wird nicht eingespielt.',
            'syntax' => 'Eine PHP-Datei im Paket ist fehlerhaft. Das Paket wird nicht eingespielt.',
            'verschluesselt' => 'Das Paket ist verschlüsselt oder mit Passwort geschützt und wird nicht eingespielt.',
            'version_gesperrt' => 'Diese Version ist gesperrt (bekannte Sicherheitslücke) und wird nicht eingespielt.',
            'version_herabstufung' => 'Das Paket ist älter als eine Version, die hier schon einmal lief. Zurückspielen älterer Versionen ist nicht erlaubt.',
            'version_nicht_neuer' => 'Das Paket ist nicht neuer als die installierte Version. Es gibt nichts zu aktualisieren.',
            'version_unbekannt' => 'Die Versionsnummer im Paket hat ein unbekanntes Format.',
            'version_widerspruch' => 'Die Versionsangaben im Paket widersprechen sich. Es wird nicht eingespielt.',
            'version_zwischenschritt' => 'Von Ihrer Version aus muss zuerst eine Zwischenversion eingespielt werden. Näheres steht im Änderungsverlauf der neuen Version.',
            'wurzel_fehlt' => 'Das Zip hat nicht den erwarteten Aufbau (ein Ordner „lichtkammer-…“). Bitte die Datei nicht entpacken und nicht neu verpacken.',
            'zip_lesefehler' => 'Das Zip lässt sich nicht lesen. Der Download war vermutlich unvollständig: bitte noch einmal laden.',
            'zip_unlesbar' => 'Das ist keine gültige Zip-Datei (oder sie ist zu groß). Bitte die Datei lichtkammer-<Version>.zip von der Release-Seite laden.',
            'zu_gross_entpackt' => 'Das Paket wäre entpackt unerwartet groß und wird nicht eingespielt.',
            'zu_viele_eintraege' => 'Das Paket enthält unerwartet viele Dateien und wird nicht eingespielt.',
            // Updater
            'abgeschaltet' => 'Das Update im Admin ist auf diesem Server abgeschaltet (LK_UPDATE=0).',
            'docker' => 'Diese Installation läuft in Docker. Dort wird nicht über den Admin aktualisiert, sondern mit „docker compose pull“ und „docker compose up -d“.',
            'entwicklung' => 'Diese Installation hat nicht den Aufbau eines Webspaces (Entwicklung oder Docker). Das Update im Admin ist dafür nicht gedacht.',
            'erweiterung' => 'Für das Update fehlt eine PHP-Erweiterung (zip oder sodium).',
            'aufbau' => 'Die Ordner dieser Installation haben nicht den erwarteten Aufbau. Bitte das Update per FTP einspielen.',
            'daten_im_webroot' => 'Der Datenordner liegt im öffentlichen Webroot. Dort wird nicht aktualisiert, weil vorbereitete Dateien abrufbar wären. Bitte den Datenordner außerhalb des Webroots einrichten oder das Update per FTP einspielen.',
            'db_sicherung' => 'Die Sicherung der Datenbank vor dem Update ist fehlgeschlagen. Es wurde nichts verändert. Ist im Datenordner noch Platz?',
            'eigene_dateien_zu_gross' => 'In app/ liegen eigene Dateien von erheblicher Größe, die das Update mitnehmen müsste. Bitte das Update per FTP einspielen.',
            'falsche_phase' => 'Dieser Schritt passt nicht zum Stand des Updates. Bitte die Seite neu laden.',
            'gesperrt' => 'Gerade läuft ein anderer Schritt des Updates. Bitte einen Moment warten und die Seite neu laden.',
            'kein_vorgang' => 'Es läuft kein Update.',
            'manifest_fehlt' => 'Die Inhaltsliste des Updates fehlt. Bitte das Update abbrechen und das Paket noch einmal hochladen.',
            'nicht_schreibbar' => 'Der Server erlaubt dem Programm nicht, sich selbst zu aktualisieren (fehlende Schreibrechte). Es wurde nichts verändert. Bitte das Update per FTP einspielen.',
            'nicht_zurueckstellbar' => 'Dieses Update lässt sich nicht mehr zurückstellen (es ist schon bestätigt oder beendet).',
            'platz' => 'Auf dem Server ist nicht genug Platz für das Update. Bitte Platz schaffen (Papierkorb leeren, alte Fassungen) und es noch einmal versuchen.',
            'rename' => 'Der Server hat das Umbenennen eines Ordners verweigert. Das Update wurde angehalten; es kann mit „Weiter“ erneut versucht oder abgebrochen werden.',
            'rename_nicht_moeglich' => 'Dieser Server erlaubt es nicht, Ordner so zu verschieben, wie das Update es braucht. Bitte das Update per FTP einspielen.',
            'schreiben' => 'Eine Datei konnte nicht geschrieben werden. Das Update wurde angehalten; es kann mit „Weiter“ erneut versucht oder abgebrochen werden.',
            'uebernahme' => 'Eigene Dateien oder die Datei app/.env konnten nicht in den neuen Stand übernommen werden. Es wurde nichts getauscht.',
            'veroeffentlichen_laeuft' => 'Gerade wird die Seite veröffentlicht. Bitte kurz warten und dann „Weiter“ wählen.',
            'vorbereitet_unvollstaendig' => 'Die vorbereiteten Dateien sind unvollständig. Bitte das Update abbrechen und neu beginnen.',
            'vorbereitet_veraendert' => 'Die vorbereiteten Dateien haben sich verändert. Aus Sicherheitsgründen wird nicht getauscht. Bitte das Update abbrechen und neu beginnen.',
            'vorbereitet_zusaetzlich' => 'Im Vorbereitungsordner liegen zusätzliche Dateien. Aus Sicherheitsgründen wird nicht getauscht. Bitte das Update abbrechen und neu beginnen.',
            'vorgang_laeuft' => 'Es läuft schon ein Update. Bitte zuerst dieses beenden oder abbrechen.',
            'zustand_unklar' => 'Der Stand der Ordner ist unklar. Bitte „Zurück zur alten Version“ wählen oder die Rettung per FTP verwenden.',
            'pruefsumme' => 'Eine Prüfsumme stimmt nicht. Bitte das Update abbrechen und neu beginnen.',
            'db_rueckspielen' => 'Die Datenbank-Sicherung konnte nicht zurückgespielt werden. Die Datenbank wurde nicht verändert.',
            'veroeffentlichen' => 'Die Seite konnte nicht neu veröffentlicht werden.',
        ];
        $s = $t[$reason] ?? 'Das Update konnte nicht fortgesetzt werden (Kennung ' . preg_replace('/[^a-z0-9_]/', '', $reason) . ').';
        if ($reason === 'env_fehlt' && $detail !== '' && preg_match('/^[A-Z0-9_,. ]{1,120}$/', $detail) === 1) {
            $s .= ' Es fehlt: ' . $detail . '.';
        }
        return $s;
    }

    /** Kurzcode zum Eintragen ins Protokoll (nur Kleinbuchstaben, Ziffern, Unterstrich). */
    public static function code(string $reason): string
    {
        return substr(preg_replace('/[^a-z0-9_]/', '', strtolower($reason)) ?? '', 0, 40);
    }

    /** Kurzprüfsumme einer Datei für das Protokoll. */
    public static function shortHash(string $file): string
    {
        $h = @hash_file('sha256', $file);
        return $h === false ? '' : substr($h, 0, 12);
    }
}

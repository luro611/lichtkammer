<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Datenbank-Sicherung eines Updates zurückspielen (Entwurf 15, 10.10 D2, F4). Nur aus dem Rückweg des laufenden Update-Vorgangs,
 * nur die Sicherung genau dieses Vorgangs (update/db-vor-<Kennung>.sqlite), nie automatisch. Die ersetzte Datenbank bleibt als
 * `lichtkammer.sqlite.vor-ruecksicherung-<Zeit>` liegen. Sitzungen, vertraute Geräte und Sicherungs-Schlüssel werden verworfen,
 * und zwar schon in der Kopie, bevor sie an die Stelle der laufenden Datenbank tritt (Prüfung 61): Gelingt das nicht, wird
 * nichts ersetzt. So gilt nach dem Rückweg nie ein Zugang weiter, der nach dem Update beendet oder widerrufen wurde.
 *
 * Absichtlich nur mit PDO, nie mit der Klasse Database: Die würde die zurückgespielte (ältere) Datenbank mit dem Code, der
 * gerade noch im Speicher ist, sofort wieder vorwärts migrieren.
 */
final class DbRestore
{
    /** Zugänge, die außerhalb der Datenbank weiterleben (Cookie, Schlüssel auf dem Homeserver). Fehlt eine Tabelle (älteres Schema), ist das in Ordnung. */
    public const ACCESS_TABLES = ['sessions', 'trusted_devices', 'backup_tokens'];

    /**
     * Alles, was vor dem Ersetzen stimmen muss (Sicherung da, in sich heil, Platz). Die Oberfläche ruft es VOR dem Zurückstellen
     * des Codes auf: Scheitert das Rückspielen erst danach, läuft alter Code auf einer neueren Datenbank.
     *
     * @throws UpdateFailed
     */
    public static function verify(string $dataDir, string $backup): void
    {
        $dataDir = rtrim($dataDir, '/');
        if (!is_file($backup) || is_link($backup) || !is_file($dataDir . '/lichtkammer.sqlite')) {
            throw new UpdateFailed('db_rueckspielen', 'fehlt');
        }
        try { // die Sicherung muss in sich stimmen, bevor irgendetwas ersetzt wird
            $pdo = new \PDO('sqlite:' . $backup, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $ok = (string) $pdo->query('PRAGMA quick_check')->fetchColumn() === 'ok'
                && (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('users','meta','sessions')")->fetchColumn() === 3;
            $pdo = null;
        } catch (\Throwable) {
            $ok = false;
        }
        if (!$ok) {
            throw new UpdateFailed('db_rueckspielen', 'pruefung');
        }
        $free = @disk_free_space($dataDir);
        if ($free !== false && $free < (int) filesize($backup) * 2 + 1048576) {
            throw new UpdateFailed('platz', 'Datenbank');
        }
    }

    /**
     * @throws UpdateFailed
     * @return string Pfad der ersetzten Datenbank
     */
    public static function restore(string $dataDir, string $backup, int $now): string
    {
        $dataDir = rtrim($dataDir, '/');
        $live = $dataDir . '/lichtkammer.sqlite';
        self::verify($dataDir, $backup);
        $suffix = '.vor-ruecksicherung-' . gmdate('Ymd-His', $now);
        $old = umask(0077);
        try {
            $tmp = $live . '.neu-' . getmypid();
            @unlink($tmp);
            if (!@copy($backup, $tmp)) {
                @unlink($tmp);
                throw new UpdateFailed('db_rueckspielen', 'kopie');
            }
            @chmod($tmp, 0600);
            try { // vor dem Tausch und geschlossen scheitern: sonst lebte ein widerrufener Schlüssel still wieder auf (Entwurf 41, P5)
                self::dropAccess($tmp);
            } catch (\Throwable) {
                foreach (['', '-journal', '-wal', '-shm'] as $ext) {
                    @unlink($tmp . $ext);
                }
                throw new UpdateFailed('db_rueckspielen', 'zugaenge');
            }
            // die laufende Datenbank samt Journal-Dateien zusammen beiseite legen, dann die Sicherung an ihre Stelle
            $moved = [];
            foreach (['', '-wal', '-shm', '-journal'] as $ext) {
                if (is_file($live . $ext)) {
                    if (!@rename($live . $ext, $live . $suffix . $ext)) {
                        foreach ($moved as $m) { // zurück
                            @rename($live . $suffix . $m, $live . $m);
                        }
                        @unlink($tmp);
                        throw new UpdateFailed('db_rueckspielen', 'rename');
                    }
                    $moved[] = $ext;
                }
            }
            if (!@rename($tmp, $live)) {
                foreach ($moved as $m) {
                    @rename($live . $suffix . $m, $live . $m);
                }
                @unlink($tmp);
                throw new UpdateFailed('db_rueckspielen', 'rename');
            }
        } finally {
            umask($old);
        }
        $line = json_encode(['t' => $now, 'e' => 'update_db_restored', 'sessions_ended' => true, 'backup_tokens_removed' => true]) . "\n";
        $log = $dataDir . '/update/log.jsonl';
        if (is_dir(dirname($log))) {
            @file_put_contents($log, $line, FILE_APPEND | LOCK_EX);
        }
        return $live . $suffix;
    }

    /**
     * Alle Zugänge aus der Datei entfernen und nachzählen. Journal-Modus DELETE, damit nach dem Schließen alles in der einen
     * Datei steht, die gleich umbenannt wird (bei WAL läge es sonst in einer Nebendatei). Die App stellt ihren Modus beim Öffnen wieder ein.
     *
     * @throws \Throwable wenn etwas davon nicht gelingt
     */
    private static function dropAccess(string $file): void
    {
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        if (strtolower((string) $pdo->query('PRAGMA journal_mode = DELETE')->fetchColumn()) !== 'delete') {
            throw new \RuntimeException('journal');
        }
        $has = static fn (string $t): bool => $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = '$t'")->fetchColumn() !== false;
        foreach (self::ACCESS_TABLES as $t) {
            if ($has($t)) {
                $pdo->exec("DELETE FROM $t");
            }
        }
        foreach (self::ACCESS_TABLES as $t) {
            if ($has($t) && (int) $pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn() !== 0) {
                throw new \RuntimeException('rest');
            }
        }
        $pdo = null;
    }
}

<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Datenbank-Sicherung eines Updates zurückspielen (Entwurf 15, 10.10 D2, F4). Nur aus dem Rückweg des laufenden Update-Vorgangs,
 * nur die Sicherung genau dieses Vorgangs (update/db-vor-<Kennung>.sqlite), nie automatisch. Die ersetzte Datenbank bleibt als
 * `lichtkammer.sqlite.vor-ruecksicherung-<Zeit>` liegen, alle Sitzungen und Sicherungs-Schlüssel werden verworfen.
 *
 * Absichtlich nur mit PDO, nie mit der Klasse Database: Die würde die zurückgespielte (ältere) Datenbank mit dem Code, der
 * gerade noch im Speicher ist, sofort wieder vorwärts migrieren.
 */
final class DbRestore
{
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
        // Sitzungen verwerfen (alle melden sich neu an); fehlt die Tabelle oder gelingt es nicht, bleibt das Ergebnis trotzdem gültig
        $sessions = true;
        try {
            $pdo = new \PDO('sqlite:' . $live, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('DELETE FROM sessions');
            $pdo = null;
        } catch (\Throwable) {
            $sessions = false;
        }
        // Sicherungs-Schlüssel ebenfalls verwerfen: ein nach dem Update widerrufener wäre sonst wieder gültig (Entwurf 41, P5)
        $tokens = true;
        try {
            $pdo = new \PDO('sqlite:' . $live, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'backup_tokens'")->fetchColumn() !== false) {
                $pdo->exec('DELETE FROM backup_tokens');
            }
            $pdo = null;
        } catch (\Throwable) {
            $tokens = false;
        }
        $line = json_encode(['t' => $now, 'e' => 'update_db_restored', 'sessions_ended' => $sessions, 'backup_tokens_removed' => $tokens]) . "\n";
        $log = $dataDir . '/update/log.jsonl';
        if (is_dir(dirname($log))) {
            @file_put_contents($log, $line, FILE_APPEND | LOCK_EX);
        }
        return $live . $suffix;
    }
}

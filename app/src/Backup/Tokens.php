<?php
declare(strict_types=1);

namespace Lichtkammer\Backup;

use Lichtkammer\Auth\Audit;
use Lichtkammer\Auth\Clock;
use Lichtkammer\Auth\Database;

/**
 * Sicherungs-Schlüssel für den Abruf vom Homeserver (Entwurf 41, mit Abschnitt 12). Form `lkb_<Kennung>_<Geheimnis>`;
 * die Datenbank kennt nur SHA-256 des Geheimnisses. Ein Schlüssel gilt nur, solange er weder widerrufen noch abgelaufen
 * ist und das Konto des Erzeugers Administrator und nicht gesperrt ist (bei jedem Gebrauch geprüft).
 * Der Name ist eine Eingabe und kommt nie ins Protokoll (dort steht nur die Kennung).
 */
final class Tokens
{
    public const MAX_ACTIVE = 3;
    public const LIFETIMES = [90, 365, 730]; // Tage; „ohne Ablauf“ gibt es nicht
    public const PKG_WARN = 4;               // Pakete in 24 Stunden: Hinweis (P1)
    public const PKG_MAX = 6;                // Pakete je Tag, danach 429
    public const REFETCH_WARN = 20;          // Wiederabrufe je Tag (P1)
    public const ADDR_LOG_MAX = 10;          // Einträge „neue Adresse“ je Schlüssel und Tag
    private const DUMMY_HASH = '0000000000000000000000000000000000000000000000000000000000000000';
    private const ACTIVE_SQL = "t.revoked_at IS NULL AND t.expires_at > ? AND u.role = 'admin' AND u.disabled_at IS NULL";

    public function __construct(private readonly Database $db, private readonly Clock $clock)
    {
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^[\p{L}\p{N} _-]{1,40}$/Du', $name) === 1 && trim($name) !== '';
    }

    /**
     * @return array{token:?string,tid:string,error:?string} token = Klartext, nur jetzt
     */
    public function create(string $name, int $days, int $userId, string $once): array
    {
        $fail = static fn (string $e): array => ['token' => null, 'tid' => '', 'error' => $e];
        if (!self::validName($name)) {
            return $fail('Bitte einen Namen mit 1 bis 40 Zeichen wählen (Buchstaben, Ziffern, Leerzeichen, Bindestrich, Unterstrich).');
        }
        if (!in_array($days, self::LIFETIMES, true)) {
            return $fail('Bitte eine der angebotenen Laufzeiten wählen.');
        }
        return $this->db->tx(function () use ($name, $days, $userId, $once, $fail): array {
            if ($this->onceUsed($once)) {
                return $fail('Dieses Formular wurde schon abgeschickt; es entsteht kein zweiter Schlüssel.');
            }
            $now = $this->clock->now();
            if ((int) $this->db->value('SELECT COUNT(*) FROM backup_tokens WHERE revoked_at IS NULL AND expires_at > ?', [$now]) >= self::MAX_ACTIVE) {
                return $fail('Es gibt schon ' . self::MAX_ACTIVE . ' gültige Schlüssel. Bitte erst einen widerrufen.');
            }
            $tid = bin2hex(random_bytes(4));
            $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $this->db->run(
                'INSERT INTO backup_tokens(name, token_id, secret_hash, once_hash, created_at, created_by, expires_at) VALUES(?,?,?,?,?,?,?)',
                [$name, $tid, hash('sha256', $secret), hash('sha256', $once), $now, $userId, $now + $days * 86400],
            );
            $this->db->run("UPDATE backup_tokens SET revoke_reason = ''"); // ein neuer Schlüssel ist da: Hinweis auf automatisch widerrufene erledigt
            return ['token' => 'lkb_' . $tid . '_' . $secret, 'tid' => $tid, 'error' => null];
        });
    }

    public function onceUsed(string $once): bool
    {
        return $once === '' || $this->db->value('SELECT 1 FROM backup_tokens WHERE once_hash = ?', [hash('sha256', $once)]) !== null;
    }

    /** Hinweis auf einen automatisch widerrufenen Schlüssel ausblenden. */
    public function dismissRevoked(int $id, int $userId, string $prefix, Audit $audit): void
    {
        $this->db->tx(function () use ($id, $userId, $prefix, $audit): void {
            $tid = $this->db->value("SELECT token_id FROM backup_tokens WHERE id = ? AND revoked_at IS NOT NULL AND revoke_reason <> ''", [$id]);
            if ($tid === null) {
                return;
            }
            $this->db->run("UPDATE backup_tokens SET revoke_reason = '' WHERE id = ?", [$id]);
            $audit->log('backup_token_hint_hidden', $userId, 'key=' . $tid, $prefix);
        });
    }

    /**
     * Hinweise auf auffällige Abrufe ausblenden, aber nur bis zum Protokollstand $upto, den die Seite gezeigt hat:
     * Was danach dazukam, bleibt stehen (ein alter Browser-Tab darf nichts Ungesehenes wegnehmen).
     */
    public function dismissSignals(int $id, int $upto, int $userId, string $prefix, Audit $audit): void
    {
        $this->db->tx(function () use ($id, $upto, $userId, $prefix, $audit): void {
            $t = $this->db->one('SELECT token_id FROM backup_tokens WHERE id = ? AND revoked_at IS NULL', [$id]);
            $upto = min($upto, $this->lastAuditId());
            if ($t === null || (!$this->openSignal($t, 'backup_token_many', $upto) && !$this->openSignal($t, 'backup_token_refetch', $upto))) {
                return;
            }
            // refetch_count neu beginnen, sonst bliebe es am selben Tag nach dem Ausblenden still
            $this->db->run('UPDATE backup_tokens SET refetch_count = 0 WHERE id = ?', [$id]);
            $audit->log('backup_token_hint_hidden', $userId, 'key=' . $t['token_id'] . ',bis=' . $upto, $prefix);
        });
    }

    private function lastAuditId(): int
    {
        return (int) $this->db->value('SELECT COALESCE(MAX(id), 0) FROM audit_log');
    }

    /**
     * Ein ausgeliefertes Paket protokollieren; ab PKG_WARN in 24 Stunden zusätzlich die Auffälligkeit (bleibt bis Widerruf oder Ausblenden, E1).
     *
     * @param array<string,mixed> $t
     */
    public function notePackage(array $t, string $prefix, Audit $audit): void
    {
        $detail = 'via=token,key=' . $t['token_id'];
        $this->db->tx(function () use ($detail, $prefix, $audit): void {
            $audit->log('backup_package', null, $detail, $prefix);
            $n = (int) $this->db->value("SELECT COUNT(*) FROM audit_log WHERE event = 'backup_package' AND detail = ? AND at > ?", [$detail, $this->clock->now() - 86400]);
            if ($n >= self::PKG_WARN) {
                $audit->log('backup_token_many', null, $detail, $prefix);
            }
        });
    }

    /** @return string|null Kennung des widerrufenen Schlüssels oder null */
    public function revoke(int $id): ?string
    {
        return $this->db->tx(function () use ($id): ?string {
            $tid = $this->db->value('SELECT token_id FROM backup_tokens WHERE id = ? AND revoked_at IS NULL', [$id]);
            if ($tid === null) {
                return null;
            }
            $this->db->run('UPDATE backup_tokens SET revoked_at = ? WHERE id = ?', [$this->clock->now(), $id]);
            return (string) $tid;
        });
    }

    /** Alle Schlüssel eines Kontos widerrufen (Zurücksetzen, Notfall-Reset, Sperren, Herabstufen). Der Grund „konto“ löst das Hinweisband aus, sonst endete die Sicherung still (Prüfung 60, D1). Läuft in der Transaktion des Aufrufers. */
    public static function revokeForUser(Database $db, Audit $audit, int $userId, int $now, string $ipPrefix): void
    {
        foreach ($db->all('SELECT token_id FROM backup_tokens WHERE created_by = ? AND revoked_at IS NULL', [$userId]) as $r) {
            $audit->log('backup_token_revoked', $userId, 'key=' . $r['token_id'], $ipPrefix);
        }
        $db->run("UPDATE backup_tokens SET revoked_at = ?, revoke_reason = 'konto' WHERE created_by = ? AND revoked_at IS NULL", [$now, $userId]);
    }

    public function anyActive(): bool
    {
        return $this->db->value('SELECT 1 FROM backup_tokens t JOIN users u ON u.id = t.created_by WHERE ' . self::ACTIVE_SQL . ' LIMIT 1', [$this->clock->now()]) !== null;
    }

    /** Prüft den Wert des Kopfes `Authorization`. @return array<string,mixed>|null die Zeile des Schlüssels */
    public function authenticate(string $header): ?array
    {
        $ok = preg_match('/^Bearer lkb_([0-9a-f]{8})_([A-Za-z0-9_-]{43})$/D', $header, $m) === 1;
        $row = $ok ? $this->db->one('SELECT t.* FROM backup_tokens t JOIN users u ON u.id = t.created_by WHERE t.token_id = ? AND ' . self::ACTIVE_SQL, [$m[1], $this->clock->now()]) : null;
        // auch ohne Treffer vergleichen: gleiche Antwortzeit
        $match = hash_equals($row === null ? self::DUMMY_HASH : (string) $row['secret_hash'], hash('sha256', $ok ? $m[2] : ''));
        return $row !== null && $match ? $row : null;
    }

    /**
     * „Zuletzt benutzt“ vermerken, höchstens einmal je Minute (P6), bei neuer Adresse sofort.
     *
     * @param array<string,mixed> $t
     */
    public function touch(array $t, string $prefix, Audit $audit): void
    {
        $now = $this->clock->now();
        $old = (string) $t['last_ip_prefix'];
        $changed = $old !== '' && $old !== $prefix;
        if (!$changed && $t['last_used_at'] !== null && $now - (int) $t['last_used_at'] < 60) {
            return;
        }
        if ($changed && $this->addressIsNews($t, $prefix, intdiv($now, 86400) * 86400)) {
            $audit->log('backup_token_address', null, 'via=token,key=' . $t['token_id'], $prefix);
        }
        $this->db->run('UPDATE backup_tokens SET last_used_at = ?, last_ip_prefix = ?, use_count = use_count + 1 WHERE id = ?', [$now, $prefix, $t['id']]);
    }

    /** Ein Paket für heute vormerken; false, wenn die Tagesgrenze erreicht ist. */
    public function takePackage(int $id): bool
    {
        $day = intdiv($this->clock->now(), 86400);
        return $this->db->run(
            'UPDATE backup_tokens SET pkg_count = CASE WHEN pkg_day = ? THEN pkg_count + 1 ELSE 1 END, pkg_day = ? WHERE id = ? AND (pkg_day <> ? OR pkg_count < ?)',
            [$day, $day, $id, $day, self::PKG_MAX],
        )->rowCount() === 1;
    }

    /**
     * Beginn des Abrufs eines Originals (ab Byte 0 oder ein anderes Foto als zuletzt): Mengen, höchste Foto-Nummer, Wiederabrufe (P1) und einmal je Lauf das Protokoll (P6).
     */
    public function noteOriginal(int $id, int $photoId, int $size, string $prefix, Audit $audit): void
    {
        $this->db->tx(function () use ($id, $photoId, $size, $prefix, $audit): void {
            $t = $this->db->one('SELECT * FROM backup_tokens WHERE id = ?', [$id]);
            if ($t === null) {
                return;
            }
            $now = $this->clock->now();
            $day = intdiv($now, 86400);
            $count = (int) $t['refetch_day'] === $day ? (int) $t['refetch_count'] : 0;
            if ($photoId < (int) $t['max_photo_id']) {
                $count++;
                if ($count === self::REFETCH_WARN) {
                    $audit->log('backup_token_refetch', null, 'via=token,key=' . $t['token_id'], $prefix);
                }
            }
            if ($t['last_orig_at'] === null || $now - (int) $t['last_orig_at'] >= 3600) {
                $audit->log('backup_originals', null, 'via=token,key=' . $t['token_id'], $prefix);
            }
            $this->db->run(
                'UPDATE backup_tokens SET max_photo_id = MAX(max_photo_id, CAST(? AS INTEGER)), refetch_day = ?, refetch_count = ?, orig_count = orig_count + 1, orig_bytes = orig_bytes + ?, last_orig_at = ?, last_orig_id = ? WHERE id = ?',
                [$photoId, $day, $count, $size, $now, $photoId, $id],
            );
        });
    }

    /** Alle Schlüssel für die Verwaltungsseite, neueste zuerst. @return list<array<string,mixed>> */
    public function all(): array
    {
        $now = $this->clock->now();
        $out = [];
        $upto = $this->lastAuditId(); // vor den Abfragen: was später kommt, blendet der Knopf nicht aus
        foreach ($this->db->all('SELECT t.*, u.username, u.role, u.disabled_at FROM backup_tokens t JOIN users u ON u.id = t.created_by ORDER BY t.id DESC') as $r) {
            $r['status'] = match (true) {
                $r['revoked_at'] !== null => 'widerrufen',
                (int) $r['expires_at'] <= $now => 'abgelaufen',
                $r['role'] !== 'admin' || $r['disabled_at'] !== null => 'ungültig (Konto)',
                default => 'aktiv',
            };
            // Auffälligkeiten (E1): stehen, bis der Schlüssel widerrufen oder der Hinweis ausgeblendet ist
            $r['hint_many'] = $r['revoked_at'] === null && $this->openSignal($r, 'backup_token_many');
            $r['hint_refetch'] = $r['revoked_at'] === null && $this->openSignal($r, 'backup_token_refetch');
            $r['hint_upto'] = $upto;
            $out[] = $r;
        }
        return $out;
    }

    /** Hinweise für Band und Systemprüfung; auffällige Abrufe auch bei abgelaufenen Schlüsseln. @return list<string> */
    public function warnings(): array
    {
        $now = $this->clock->now();
        $active = array_values(array_filter($this->all(), static fn (array $t): bool => $t['status'] === 'aktiv'));
        $w = [];
        if ($active !== []) {
            // An der letzten vollständig gesendeten Sicherung messen, nicht an last_used_at: das setzt schon jeder ping (Prüfung 60)
            $last = max((int) $this->db->value("SELECT v FROM meta WHERE k = 'last_backup_at'"), min(array_map(static fn (array $t): int => (int) $t['created_at'], $active)));
            if ($now - $last > 3 * 86400) {
                $w[] = 'Seit ' . intdiv($now - $last, 86400) . ' Tagen ist keine Sicherung mehr vollständig abgeholt worden, obwohl es einen gültigen Sicherungs-Schlüssel gibt. Bitte auf dem Homeserver nachsehen.';
            }
        }
        foreach ($this->all() as $t) {
            $name = '„' . $t['name'] . '“';
            if ($active === [] && in_array($t['status'], ['abgelaufen', 'ungültig (Konto)'], true)) { // sonst endet die Sicherung still (Prüfung 59, B3)
                $w[] = 'Der Sicherungs-Schlüssel ' . $name . ' gilt nicht mehr (' . ($t['status'] === 'abgelaufen' ? 'abgelaufen' : 'das Konto ist gesperrt oder kein Administrator mehr') . '), der Homeserver holt damit keine Sicherung. Bitte einen neuen erzeugen oder diesen widerrufen.';
            }
            if ($active === [] && $t['revoke_reason'] !== '') {
                $w[] = 'Der Sicherungs-Schlüssel ' . $name . ' wurde automatisch widerrufen, weil das Konto ' . $t['username'] . ' gesperrt, zurückgesetzt oder herabgestuft wurde. Der Homeserver holt keine Sicherung mehr. Bitte einen neuen erzeugen (Verwaltung → Sicherung) oder den Hinweis dort ausblenden.';
            }
            if ($t['status'] === 'aktiv' && (int) $t['expires_at'] - $now <= 30 * 86400) {
                $w[] = 'Der Sicherungs-Schlüssel ' . $name . ' läuft am ' . gmdate('d.m.Y', (int) $t['expires_at']) . ' ab. Bitte rechtzeitig einen neuen erzeugen.';
            }
            $hide = ' War es gewollt, den Hinweis unter Verwaltung → Sicherung ausblenden.';
            if ($t['hint_many']) {
                $w[] = 'Der Sicherungs-Schlüssel ' . $name . ' hat ungewöhnlich oft die Sicherung geholt (' . self::PKG_WARN . ' oder mehr Pakete in 24 Stunden). Warst du das nicht, bitte widerrufen.' . $hide;
            }
            if ($t['hint_refetch']) {
                $w[] = 'Mit dem Sicherungs-Schlüssel ' . $name . ' wurden viele Originale erneut abgerufen. Nach einem neu aufgesetzten Homeserver ist das normal (dann einen neuen Schlüssel erzeugen und diesen widerrufen), sonst bitte widerrufen.' . $hide;
            }
        }
        return $w;
    }

    /**
     * Neue Adresse heute noch nicht vermerkt? Je Adresse, nicht je Tag: Wechselt der Homeserver selbst täglich die Adresse,
     * verbrauchte er sonst den einen Eintrag, und eine fremde fiele nicht auf (Prüfung 59, B2). Höchstens ADDR_LOG_MAX je Tag.
     *
     * @param array<string,mixed> $t
     */
    private function addressIsNews(array $t, string $prefix, int $since): bool
    {
        $r = $this->db->one(
            "SELECT COUNT(*) AS n, COALESCE(SUM(ip_prefix = ?), 0) AS same FROM audit_log WHERE event = 'backup_token_address' AND detail = ? AND at >= ?",
            [$prefix, 'via=token,key=' . $t['token_id'], $since],
        );
        return (int) $r['same'] === 0 && (int) $r['n'] < self::ADDR_LOG_MAX;
    }

    /**
     * Gibt es einen Eintrag dieser Art, der neuer ist als alles bisher Ausgeblendete (und höchstens $upto)?
     *
     * @param array<string,mixed> $t
     */
    private function openSignal(array $t, string $event, int $upto = PHP_INT_MAX): bool
    {
        $hidden = 'key=' . $t['token_id'] . ',bis=';
        return $this->db->value(
            "SELECT 1 FROM audit_log WHERE event = ? AND detail = ? AND id <= CAST(? AS INTEGER) AND id > COALESCE((SELECT MAX(CAST(substr(detail, CAST(? AS INTEGER)) AS INTEGER)) FROM audit_log WHERE event = 'backup_token_hint_hidden' AND detail LIKE ?), 0) LIMIT 1",
            [$event, 'via=token,key=' . $t['token_id'], $upto, strlen($hidden) + 1, $hidden . '%'],
        ) !== null;
    }
}

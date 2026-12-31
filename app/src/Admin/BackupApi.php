<?php
declare(strict_types=1);

namespace Lichtkammer\Admin;

use Lichtkammer\Auth\ClientIp;
use Lichtkammer\Backup\Tokens;
use Lichtkammer\Request;
use Lichtkammer\Response;
use Lichtkammer\Update\Maintenance;

/**
 * Abruf der Sicherung mit Schlüssel (Entwurf 41, Abschnitt 12). Vier Wege, nur GET, direkt am Router mit eigener Hülle:
 * keine Sitzung, kein Cookie, kein CSRF, keine Vorlagen. Nur diese Wege lesen den Kopf `Authorization`.
 * Geschrieben werden nur Zähler und Protokoll.
 */
trait BackupApi
{
    private function registerBackupApi(): void
    {
        foreach (['ping' => 'apiPing', 'paket' => 'apiPackage', 'liste' => 'apiList', 'original/{id}' => 'apiOriginal'] as $path => $handler) {
            $wrapped = fn (Request $req, array $params): Response => $this->apiGuard($req, $params, $handler);
            $this->router->get('/admin/api/sicherung/' . $path, $wrapped);
            $this->router->post('/admin/api/sicherung/' . $path, $wrapped); // sonst liefe POST in die Fehlerseite mit Sitzung
        }
    }

    private function tokens(): Tokens
    {
        return new Tokens($this->s->db, $this->s->clock);
    }

    /** @param array<string,string> $params */
    private function apiGuard(Request $req, array $params, string $handler): Response
    {
        if (!$this->transportOk($req)) {
            return self::apiText("Nur über HTTPS\n", 400);
        }
        if ($req->method() !== 'GET') { // auch HEAD (P4), vor der Schlüsselprüfung
            return self::apiText("Nicht gefunden\n", 404);
        }
        if (Maintenance::active($this->config->dataDir(), $this->s->clock->now())) {
            return self::apiText("Wartung\n", 503, ['Retry-After' => '60']);
        }
        $tokens = $this->tokens();
        if (!$tokens->anyActive()) {
            return self::apiText("Nicht gefunden\n", 404); // nichts zählen, nichts schreiben (P3)
        }
        $ip = ClientIp::forms($req->remoteAddr());
        $t = $tokens->authenticate($req->header('Authorization'));
        if ($t === null) {
            return $this->apiFailed($ip);
        }
        $tokens->touch($t, $ip['prefix'], $this->s->audit);
        return $this->{$handler}($req, $params, $t, $ip['prefix']);
    }

    /**
     * Nur Fehlversuche werden gebucht (P3). Eigene Regeln, nicht die globale Bremse der Anmeldung.
     *
     * @param array{key:string,prefix:string} $ip
     */
    private function apiFailed(array $ip): Response
    {
        $l = $this->s->limiter;
        $g = $l->gate([
            ['kind' => 'tokfail', 'key' => $l->key('tokfail', $ip['key']), 'lock' => 10, 'delay' => false],
            ['kind' => 'tokglobal', 'key' => $l->key('tokglobal', 'alle'), 'lock' => 60, 'delay' => false],
        ], false, 1, 1);
        if (!$g['ok']) {
            return self::apiText("Zu viele Versuche\n", 429, ['Retry-After' => (string) $g['retry']]);
        }
        $l->noteUnknownFailure($ip['key']);
        if (in_array('tokfail', $g['locked_now'], true)) {
            $this->s->audit->log('backup_token_locked', null, '', $ip['prefix']);
        }
        return self::apiText("Nicht berechtigt\n", 401);
    }

    /** @param array<string,string> $headers */
    private static function apiText(string $body, int $status = 200, array $headers = []): Response
    {
        return new Response($body, $status, $headers + [
            'Content-Type' => 'text/plain; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** Begrenzung je Schlüssel; @param array<string,mixed> $t */
    private function apiLimit(array $t, string $kind, int $limit): ?Response
    {
        $g = $this->s->limiter->gate([['kind' => $kind, 'key' => $this->s->limiter->key($kind, (string) $t['token_id']), 'lock' => $limit, 'delay' => false]], false, 1, 1);
        return $g['ok'] ? null : self::apiText("Zu viele Abrufe\n", 429, ['Retry-After' => (string) $g['retry']]);
    }

    /** @param array<string,string> $p @param array<string,mixed> $t */
    private function apiPing(Request $req, array $p, array $t, string $prefix): Response
    {
        return self::apiText($t['name'] . "\n");
    }

    /** @param array<string,string> $p @param array<string,mixed> $t */
    private function apiPackage(Request $req, array $p, array $t, string $prefix): Response
    {
        if (($r = $this->apiLimit($t, 'tokpkg', 2)) !== null) {
            return $r;
        }
        if (!$this->tokens()->takePackage((int) $t['id'])) {
            return self::apiText("Zu viele Pakete heute\n", 429, ['Retry-After' => (string) (86400 - $this->s->clock->now() % 86400)]);
        }
        try {
            $pkg = $this->backup()->package();
        } catch (\RuntimeException $e) {
            error_log('Lichtkammer: Sicherung: ' . $e->getMessage());
            return self::apiText("Die Sicherung konnte nicht erzeugt werden\n", 500);
        }
        $this->s->audit->log('backup_package', null, 'via=token,key=' . $t['token_id'], $prefix);
        return Response::generated($pkg['length'], self::backupHeaders('lichtkammer-sicherung-' . gmdate('Ymd-His', $this->s->clock->now()) . '.tar'), $pkg['emit']);
    }

    /** @param array<string,string> $p @param array<string,mixed> $t */
    private function apiList(Request $req, array $p, array $t, string $prefix): Response
    {
        $out = '';
        $o = $this->backup()->originals();
        foreach ($o['rows'] as $r) {
            $out .= $r['id'] . "\t" . $r['sha'] . "\t" . $r['size'] . "\t" . $r['rel'] . "\n";
        }
        // Originale, die in der Datenbank stehen, aber nicht als Datei vorliegen: Das Skript meldet sie als Fehler (Prüfung 60, D2)
        return self::apiText($out, 200, ['X-Lichtkammer-Fehlend' => (string) ($o['absent'] + $o['odd'])]);
    }

    /** @param array<string,string> $p @param array<string,mixed> $t */
    private function apiOriginal(Request $req, array $p, array $t, string $prefix): Response
    {
        $id = $this->idParam((string) ($p['id'] ?? ''));
        if ($id === null) {
            return self::apiText("Nicht gefunden\n", 404);
        }
        if (($r = $this->apiLimit($t, 'tokorig', 600)) !== null) {
            return $r;
        }
        $f = $this->backup()->originalFile($id);
        if ($f === null) {
            return self::apiText("Nicht gefunden\n", 404);
        }
        [$response, $from] = self::rangeFile($req, $f, $id);
        // Zählt je Foto, nicht nur ab Byte 0: „bytes=1-“ würde sonst alle Signale umgehen (Prüfung 59, B1). Weitere Stücke desselben Fotos zählen nicht.
        if ($from === 0 || ($from !== null && (int) $t['last_orig_id'] !== $id)) {
            $this->tokens()->noteOriginal((int) $t['id'], $id, $f['size'], $prefix, $this->s->audit);
        }
        return $response;
    }
}

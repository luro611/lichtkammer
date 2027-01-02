<?php
declare(strict_types=1);

// Sicherung per Token (Entwurf 41 mit Abschnitt 12, Prüfbericht 56): Schlüssel, vier Wege, Sperre, Auffälligkeiten.

use Lichtkammer\Admin\AdminController;
use Lichtkammer\Backup\Restore;
use Lichtkammer\Backup\Tokens;
use Lichtkammer\Request;
use Lichtkammer\Response;
use Lichtkammer\Update\DbRestore;
use Lichtkammer\Update\Maintenance;
use Lichtkammer\View;

require_once __DIR__ . '/support.php';

$s = lk_new_tmp($tmp, 'token');
$body = static function (Response $r): string {
    $buf = '';
    if ($r->emit !== null) {
        ($r->emit)(static function (string $c) use (&$buf): void {
            $buf .= $c;
        });
        return $buf;
    }
    if ($r->stream !== null) {
        [$path, $from, $len] = $r->stream;
        return (string) file_get_contents($path, false, null, $from, $len);
    }
    return $r->body;
};

$A = lk_make($s . '/a', ['LK_ORIGINALS_DIR' => $s . '/orig', 'LK_DATA_DIR' => $s . '/data']);
$sa = lk_setup($A);
$svc = $A['app']->services();
$db = $svc->db;
$id1 = (int) lk_upload($sa['b'], 'eins.jpg', lk_jpeg(640, 400))['photo_id'];
$id2 = (int) lk_upload($sa['b'], 'zwei.jpg', lk_jpeg(500, 500))['photo_id'];
$rel1 = (string) $db->value('SELECT original_path FROM photos WHERE id = ?', [$id1]);
$bytes1 = (string) file_get_contents($s . '/orig/' . $rel1);

$api = static fn (string $path, ?string $token, array $server = [], string $method = 'GET', string $ip = '198.51.100.20'): Response
    => (new TestBrowser($A['app'], $A['config'], $ip))->request($method, '/admin/api/sicherung/' . $path, [], $server + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]));
$state = static fn (): string => json_encode([$db->all('SELECT * FROM backup_tokens'), $db->all('SELECT kind, at FROM login_attempts'), $db->all('SELECT * FROM login_failures'), (int) $db->value('SELECT COUNT(*) FROM audit_log')]);
$events = static fn (string $event): int => (int) $db->value('SELECT COUNT(*) FROM audit_log WHERE event = ?', [$event]);

// ------------------------------------------------------------ ohne Schlüssel
$fake = 'lkb_00000000_' . str_repeat('A', 43);
$before = $state();
check('Token: ohne aktiven Schlüssel alle vier Wege 404', $api('ping', $fake)->status === 404 && $api('paket', $fake)->status === 404 && $api('liste', null)->status === 404 && $api('original/' . $id1, $fake)->status === 404);
check('Token: ohne aktiven Schlüssel wird nichts geschrieben', $state() === $before);

// ------------------------------------------------------------ Erzeugen
$b = lk_login($A, 'lutz', TEST_PASSWORD, $sa['secret']);
$form = static function () use (&$b): Response {
    return $b->get('/admin/sicherung');
};
$once = static fn (Response $r): string => preg_match('/name="once" value="([0-9a-f]{32})"/', $r->body, $m) === 1 ? $m[1] : '';
$make = static function (string $name, ?string $o = null, int $days = 365, ?string $code = null) use (&$b, $A, $sa, $form, $once): array {
    $A['clock']->advance(31);
    $p = $form();
    $post = ['_csrf' => TestBrowser::csrf($p), 'once' => $o ?? $once($p), 'name' => $name, 'days' => (string) $days, 'current_password' => TEST_PASSWORD, 'code' => $code ?? lk_totp($sa['secret'], $A['clock'])];
    $r = $b->post('/admin/sicherung/schluessel', $post);
    return ['r' => $r, 'post' => $post, 'token' => preg_match('/value="(lkb_[0-9a-f]{8}_[A-Za-z0-9_-]{43})"/', $r->body, $m) === 1 ? $m[1] : ''];
};
$bad = $make('falsch', null, 365, '000000');
check('Token: ohne richtigen Code kein Schlüssel', $bad['r']->status === 400 && (int) $db->value('SELECT COUNT(*) FROM backup_tokens') === 0);
check('Token: unerlaubter Name abgelehnt', $make('a<b>')['r']->status === 400 && (int) $db->value('SELECT COUNT(*) FROM backup_tokens') === 0);
check('Token: Laufzeit nur aus der Liste', $make('x', null, 100000)['r']->status === 400);
$k = $make('Geheimname-homeserver');
$token = $k['token'];
$tid = substr($token, 4, 8);
check('Token: erzeugt und einmal angezeigt, ohne Umleitung und Cookie', $k['r']->status === 200 && $token !== '' && $k['r']->cookies === [] && $k['r']->headers['Cache-Control'] === 'no-store');
check('Token: in der Datenbank nur der Hash', (string) $db->value('SELECT secret_hash FROM backup_tokens') === hash('sha256', substr($token, 13)) && !str_contains((string) json_encode($db->all('SELECT * FROM backup_tokens')), substr($token, 13)));
check('Token: wird danach nie wieder angezeigt', !str_contains($form()->body, substr($token, 13)));
$A['clock']->advance(31);
$again = $b->post('/admin/sicherung/schluessel', ['code' => lk_totp($sa['secret'], $A['clock'])] + $k['post']);
check('Token: erneutes Absenden erzeugt keinen zweiten Schlüssel', $again->status === 409 && (int) $db->value('SELECT COUNT(*) FROM backup_tokens') === 1);

// ------------------------------------------------------------ die vier Wege
$ping = $api('ping', $token);
check('Token: ping nennt den Namen, ohne Cookie, no-store', $ping->status === 200 && $ping->body === "Geheimname-homeserver\n" && $ping->cookies === [] && $ping->headers['Cache-Control'] === 'private, no-store' && !isset($ping->headers['Access-Control-Allow-Origin']));
$list = $api('liste', $token);
check('Token: Liste meldet 0 fehlende Originale', ($list->headers['X-Lichtkammer-Fehlend'] ?? '') === '0');
rename($s . '/orig/' . $rel1, $s . '/orig-weg');
$gap = $api('liste', $token);
rename($s . '/orig-weg', $s . '/orig/' . $rel1);
check('Token: Liste meldet ein auf dem Server fehlendes Original', ($gap->headers['X-Lichtkammer-Fehlend'] ?? '') === '1' && substr_count($gap->body, "\n") === 1);
check('Token: Liste mit Nummer, Prüfsumme, Größe, Pfad', $list->status === 200 && str_contains($list->body, $id1 . "\t" . hash('sha256', $bytes1) . "\t" . strlen($bytes1) . "\t" . $rel1 . "\n") && substr_count($list->body, "\n") === 2);
$pkg = $api('paket', $token);
$tar = $body($pkg);
check('Token: Paket wie im Browserweg', $pkg->status === 200 && (int) $pkg->headers['Content-Length'] === strlen($tar) && str_contains($tar, 'MANIFEST.json'));
file_put_contents($s . '/paket.tar', $tar);
$full = $api('original/' . $id1, $token);
check('Token: Original ganz', $full->status === 200 && $body($full) === $bytes1 && $full->headers['Accept-Ranges'] === 'bytes');
$part = $api('original/' . $id1, $token, ['HTTP_RANGE' => 'bytes=10-19']);
check('Token: Range → 206', $part->status === 206 && $body($part) === substr($bytes1, 10, 10));
check('Token: Range hinter dem Ende, Unsinn und zu lange Zahl → 416', $api('original/' . $id1, $token, ['HTTP_RANGE' => 'bytes=' . strlen($bytes1) . '-'])->status === 416
    && $api('original/' . $id1, $token, ['HTTP_RANGE' => 'bytes=a-b'])->status === 416 && $api('original/' . $id1, $token, ['HTTP_RANGE' => 'bytes=' . str_repeat('9', 30) . '-'])->status === 416);
check('Token: unbekannte Nummer → 404', $api('original/99999', $token)->status === 404 && $api('original/abc', $token)->status === 404);
$api('original/' . $id2, $token);
check('Token: Protokoll nur Kennung, Original einmal je Lauf', $events('backup_originals') === 1 && $events('backup_package') === 1 && (string) $db->value("SELECT detail FROM audit_log WHERE event = 'backup_originals'") === 'via=token,key=' . $tid && $db->value("SELECT user_id FROM audit_log WHERE event = 'backup_package'") === null);
check('Token: Mengen stehen in der Tabelle', (int) $db->value('SELECT orig_count FROM backup_tokens') === 2);
$api('original/' . $id1, $token);
check('Token: höchste Foto-Nummer sinkt nicht, der Wiederabruf zählt', (int) $db->value('SELECT max_photo_id FROM backup_tokens') === $id2 && (int) $db->value('SELECT refetch_count FROM backup_tokens') === 1);
check('Token: Protokollkette heil', $svc->audit->verify()['ok']);

// ------------------------------------------------------------ Methoden, Transport, Wartung
$used = (int) $db->value('SELECT pkg_count FROM backup_tokens');
check('Token: HEAD und POST → 404, ohne Verbrauch und ohne Datenbankkopie', $api('paket', $token, [], 'HEAD')->status === 404 && $api('paket', $token, [], 'POST')->status === 404 && (int) $db->value('SELECT pkg_count FROM backup_tokens') === $used && glob($s . '/data/sicherung-*') === []);
$http = new TestBrowser($A['app'], $A['config']);
$http->https = false;
check('Token: ohne HTTPS abgewiesen', $http->request('GET', '/admin/api/sicherung/ping', [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token])->status === 400);
check('Token: in der Adresse wird er nicht gelesen', $api('ping?token=' . $token, null)->status === 401);
@mkdir($s . '/data/update', 0700, true);
Maintenance::on($s . '/data', $A['clock']->now());
$m = $api('ping', $token);
check('Token: während eines Updates 503 mit Retry-After', $m->status === 503 && $m->headers['Retry-After'] === '60');
Maintenance::off($s . '/data');

// ------------------------------------------------------------ Sitzung bleibt unberührt
$A['clock']->advance(120); // eine volle Sitzung würde jetzt ihr last_seen_at fortschreiben
$rows = json_encode($db->all('SELECT * FROM sessions'));
$withCookie = $b->request('GET', '/admin/api/sicherung/ping', [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
check('Token: mit Sitzungs-Cookie und Schlüssel bleibt die Sitzung unberührt, kein Set-Cookie', $withCookie->status === 200 && $withCookie->cookies === [] && json_encode($db->all('SELECT * FROM sessions')) === $rows);
check('Token: ein Sitzungs-Cookie allein hilft nicht', $b->get('/admin/api/sicherung/paket')->status === 401);

// ------------------------------------------------------------ Gegenprobe über alle Wege
$routes = (new AdminController($svc, new View($A['config']->appDir . '/templates', $A['config']), $A['config']))->routes();
$open = [];
foreach ($routes as $i => $route) {
    $path = (string) preg_replace('/\{[a-z]+\}/', (string) $id1, $route['pattern']);
    $anon = (new TestBrowser($A['app'], $A['config'], '192.0.2.' . (($i % 120) + 1)))->request($route['method'], $path);
    $with = (new TestBrowser($A['app'], $A['config'], '192.0.2.' . (($i % 120) + 130)))->request($route['method'], $path, [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
    if (str_starts_with($route['pattern'], '/admin/api/sicherung/') && $route['method'] === 'GET') {
        if (in_array($with->status, [200, 206], true)) {
            $open[] = $route['pattern'];
        }
    } elseif ($with->status !== $anon->status || ($with->headers['Location'] ?? '') !== ($anon->headers['Location'] ?? '')) {
        check('Token: Weg verhält sich mit Schlüssel wie ohne Anmeldung: ' . $route['method'] . ' ' . $route['pattern'], false);
    }
}
check('Token: Gegenprobe über ' . count($routes) . ' Wege: nur die vier öffnen sich', count($routes) > 100 && count($open) === 4);

// ------------------------------------------------------------ gleiche Fehlantworten, Sperre
$A['clock']->advance(1000);
$wrong = [null, $fake, 'lkb_' . $tid . '_' . str_repeat('B', 43), 'unsinn', 'lkb_' . $tid . '_' . substr($token, 13) . 'x'];
$answers = [];
foreach ($wrong as $i => $w) {
    $r = $api('ping', $w, [], 'GET', '198.51.100.' . (40 + $i));
    $answers[] = $r->status . $r->body . json_encode($r->headers);
}
check('Token: ohne Kopf, falsche Kennung, falsches Geheimnis: dieselbe 401', count(array_unique($answers)) === 1 && str_starts_with($answers[0], '401'));

$A['clock']->advance(1000);
$st = [];
for ($i = 0; $i < 12; $i++) {
    $st[] = $api('ping', $fake, [], 'GET', '198.51.100.99')->status;
}
check('Token: nach 10 Fehlversuchen 429 für die Adresse', array_slice($st, 0, 10) === array_fill(0, 10, 401) && $st[10] === 429 && $st[11] === 429);
check('Token: ein Protokolleintrag zur Sperre', $events('backup_token_locked') === 1);
check('Token: die Sperre trifft den gültigen Schlüssel nicht, auch nicht von derselben Adresse', $api('ping', $token, [], 'GET', '198.51.100.99')->status === 200);
for ($i = 0; $i < 80; $i++) {
    $api('ping', $fake, [], 'GET', '203.0.113.' . (100 + $i));
}
check('Token: globale Bremse begrenzt die Schreibvorgänge auf 60', (int) $db->value("SELECT COUNT(*) FROM login_attempts WHERE kind = 'tokglobal'") === 60 && $api('ping', $fake, [], 'GET', '203.0.113.250')->status === 429);
check('Token: gültiger Schlüssel kommt trotz globaler Bremse durch', $api('ping', $token)->status === 200);
check('Token: die Anmeldung wird nicht mitgebremst', (int) $db->value("SELECT COUNT(*) FROM login_attempts WHERE kind = 'global'") === 0 && lk_in(lk_login($A, 'lutz', TEST_PASSWORD, $sa['secret'], '203.0.113.251')));

// ------------------------------------------------------------ Auffälligkeiten (P1)
$A['clock']->advance(86400);
$moves = $events('backup_token_address');
$api('ping', $token, [], 'GET', '192.0.2.200');
$api('ping', $token, [], 'GET', '198.51.100.20');
$api('ping', $token, [], 'GET', '192.0.2.200');
$api('ping', $token, [], 'GET', '198.51.100.20');
check('Token: Adresswechsel ins Protokoll, je Adresse höchstens einmal am Tag', $events('backup_token_address') === $moves + 2);
$api('ping', $token, [], 'GET', '203.0.113.77');
check('Token: eine weitere fremde Adresse am selben Tag bleibt sichtbar', $events('backup_token_address') === $moves + 3 && str_starts_with((string) $db->value("SELECT ip_prefix FROM audit_log WHERE event = 'backup_token_address' ORDER BY id DESC LIMIT 1"), '203.0.113.'));
for ($i = 1; $i <= 15; $i++) {
    $api('ping', $token, [], 'GET', '10.0.' . $i . '.1');
}
check('Token: höchstens 10 Einträge zu Adressen am Tag', $events('backup_token_address') === $moves + Tokens::ADDR_LOG_MAX);
$api('ping', $token);
$pst = [];
for ($i = 0; $i < 7; $i++) {
    if ($i % 2 === 0) {
        $A['clock']->advance(901);
    }
    $r = $api('paket', $token);
    $body($r);
    $pst[] = $r->status;
}
check('Token: höchstens 6 Pakete je Tag', $pst === [200, 200, 200, 200, 200, 200, 429]);
$tk = new Tokens($db, $A['clock']);
check('Token: Hinweis bei ungewöhnlich vielen Paketen', str_contains(implode(' ', $tk->warnings()), 'ungewöhnlich oft'));
$A['clock']->advance(901);
$api('paket', $token);
$body($api('paket', $token));
check('Token: höchstens 2 Pakete je Viertelstunde (auch am nächsten Tag)', (static function () use ($A, $api, $token, $body): bool {
    $A['clock']->advance(86400);
    $x = $api('paket', $token);
    $body($x);
    $y = $api('paket', $token);
    $body($y);
    return $x->status === 200 && $y->status === 200 && $api('paket', $token)->status === 429;
})());
$A['clock']->advance(86400);
for ($i = 0; $i < 19; $i++) {
    $api('original/' . $id1, $token);
}
check('Token: 19 Wiederabrufe noch ohne Meldung', $events('backup_token_refetch') === 0);
$api('original/' . $id1, $token, ['HTTP_RANGE' => 'bytes=10-']); // Fortsetzen zählt nicht
check('Token: Fortsetzen zählt nicht', $events('backup_token_refetch') === 0);
$api('original/' . $id1, $token);
$api('original/' . $id1, $token);
check('Token: ab 20 Wiederabrufen ein Protokolleintrag und ein Hinweis', $events('backup_token_refetch') === 1 && str_contains(implode(' ', $tk->warnings()), 'erneut abgerufen'));
$b = lk_login($A, 'lutz', TEST_PASSWORD, $sa['secret']);
$b = lk_login($A, 'lutz', TEST_PASSWORD, $sa['secret']);
check('Token: Hinweisband und Systemprüfung', str_contains($b->get('/admin')->body, 'erneut abgerufen') && str_contains($b->get('/admin/system')->body, 'Sicherungs-Schlüssel'));
$A['clock']->advance(86400);
for ($i = 0; $i < 11; $i++) { // ohne Byte 0: darf die Zähler nicht umgehen
    $api('original/' . $id2, $token, ['HTTP_RANGE' => 'bytes=1-']);
    $api('original/' . $id1, $token, ['HTTP_RANGE' => 'bytes=1-']);
    $api('original/' . $id1, $token, ['HTTP_RANGE' => 'bytes=5-']); // weiteres Stück desselben Fotos
}
check('Token: Abruf ohne Byte 0 zählt als Wiederabruf', (int) $db->value('SELECT refetch_count FROM backup_tokens') === 11 && $events('backup_originals') >= 2);
$A['clock']->advance(4 * 86400);
$api('ping', $token); // ein gelungener ping ist keine Sicherung
check('Token: Hinweis, wenn seit 3 Tagen keine Sicherung ankam, auch bei täglichem ping', preg_match('/Seit ([4-9]|\d\d) Tagen ist keine Sicherung/', implode(' ', $tk->warnings())) === 1);
$body($api('paket', $token));
check('Token: vollständig abgeholtes Paket nimmt den Hinweis weg', !str_contains(implode(' ', $tk->warnings()), 'keine Sicherung mehr vollständig'));
$A['clock']->advance(340 * 86400);
check('Token: Hinweis 30 Tage vor dem Ablauf', str_contains(implode(' ', $tk->warnings()), 'läuft am'));
check('Token: Name und Schlüssel stehen nie im Protokoll', !str_contains((string) json_encode($db->all('SELECT * FROM audit_log')), 'Geheimname') && !str_contains((string) json_encode($db->all('SELECT * FROM audit_log')), substr($token, 13)));

// E1: Auffälligkeiten bleiben stehen, bis ausgeblendet oder widerrufen
$all = static fn (): string => implode(' ', $tk->warnings());
check('Token: Hinweise zu auffälligen Abrufen stehen auch nach Monaten', str_contains($all(), 'ungewöhnlich oft') && str_contains($all(), 'erneut abgerufen'));
$b = lk_login($A, 'lutz', TEST_PASSWORD, $sa['secret']);
$hid = (int) $db->value('SELECT id FROM backup_tokens');
$hp = $form();
$bis = preg_match('/name="bis" value="(\d+)"/', $hp->body, $m) === 1 ? $m[1] : '';
// alter Tab: nach dem Anzeigen kommt eine neue Auffälligkeit dazu
for ($i = 0; $i < 4; $i++) {
    $tk->notePackage((array) $db->one('SELECT * FROM backup_tokens'), '', $svc->audit);
}
$b->post('/admin/sicherung/schluessel/' . $hid . '/hinweis', ['_csrf' => TestBrowser::csrf($hp), 'bis' => $bis]);
check('Token: ein alter Tab blendet keine ungesehene Auffälligkeit aus', str_contains($all(), 'ungewöhnlich oft') && !str_contains($all(), 'erneut abgerufen'));
$hp = $form();
$bis = preg_match('/name="bis" value="(\d+)"/', $hp->body, $m) === 1 ? $m[1] : '';
$hr = $b->post('/admin/sicherung/schluessel/' . $hid . '/hinweis', ['_csrf' => TestBrowser::csrf($hp), 'bis' => $bis]);
check('Token: Ausblenden nimmt die Hinweise weg, der Schlüssel bleibt gültig, mit Protokoll', str_contains($hp->body, '/hinweis"') && $hr->status === 303
    && !str_contains($all(), 'ungewöhnlich oft') && !str_contains($all(), 'erneut abgerufen') && $events('backup_token_hint_hidden') === 2 && $api('ping', $token)->status === 200
    && !str_contains($form()->body, '/hinweis"'));
$A['clock']->advance(86400);
for ($i = 0; $i < 4; $i++) {
    $A['clock']->advance(901);
    $body($api('paket', $token));
}
check('Token: neue Auffälligkeit erscheint nach dem Ausblenden wieder', str_contains($all(), 'ungewöhnlich oft') && !str_contains($all(), 'erneut abgerufen'));
for ($i = 0; $i < 20; $i++) {
    $api('original/' . $id1, $token);
}
check('Token: auch Wiederabrufe melden sich wieder', str_contains($all(), 'erneut abgerufen'));
$db->run('UPDATE backup_tokens SET revoked_at = 1');
check('Token: Widerruf nimmt die Hinweise weg', !str_contains($all(), 'ungewöhnlich oft') && !str_contains($all(), 'erneut abgerufen'));
$db->run('UPDATE backup_tokens SET revoked_at = NULL');

// ------------------------------------------------------------ abgelaufen, Konto, Widerruf, Zurücksetzen
$b = lk_login($A, 'lutz', TEST_PASSWORD, $sa['secret']);
$short = $make('kurz', null, 90)['token'];
check('Token: neuer Schlüssel gilt', $api('ping', $short)->status === 200);
$A['clock']->advance(90 * 86400);
check('Token: abgelaufen, kein anderer gültig → 404', $tk->anyActive() === false && $api('ping', $short)->status === 404);
check('Token: Hinweis, dass der Schlüssel nicht mehr gilt', str_contains(implode(' ', $tk->warnings()), '„kurz“ gilt nicht mehr (abgelaufen)'));
$A['clock']->advance(1000);
$b = lk_login($A, 'lutz', TEST_PASSWORD, $sa['secret']);
$k1 = $make('eins')['token'];
check('Token: abgelaufen, ein anderer gültig → 401, kein Hinweis zum alten', $api('ping', $short)->status === 401 && !str_contains(implode(' ', $tk->warnings()), 'gilt nicht mehr'));
$make('zwei');
$make('drei');
check('Token: höchstens 3 gültige Schlüssel', $make('vier')['r']->status === 400 && (int) $db->value('SELECT COUNT(*) FROM backup_tokens WHERE revoked_at IS NULL AND expires_at > ?', [$A['clock']->now()]) === 3);
$kid = (int) $db->value('SELECT id FROM backup_tokens WHERE token_id = ?', [substr($k1, 4, 8)]);
$rv = $b->post('/admin/sicherung/schluessel/' . $kid . '/widerrufen', ['_csrf' => TestBrowser::csrf($form())]);
check('Token: Widerruf wirkt sofort, ohne Passwort, mit Protokoll', $rv->status === 303 && $api('ping', $k1)->status === 401 && $events('backup_token_revoked') === 1);
$k5 = $make('fuenf')['token'];
foreach (['UPDATE users SET disabled_at = 1', "UPDATE users SET role = 'editor'"] as $sql) {
    $db->run($sql);
    check('Token: Konto gesperrt oder nicht mehr Administrator → Schlüssel gilt nicht (' . $sql . ')', $api('ping', $k5)->status === 404);
    $db->run("UPDATE users SET disabled_at = NULL, role = 'admin'");
}
check('Token: danach wieder gültig', $api('ping', $k5)->status === 200);
$uid = (int) $db->value("SELECT id FROM users WHERE username = 'lutz'");
$db->run("INSERT INTO users(username, role, password_hash, created_at, webauthn_handle) VALUES('zweit', 'admin', 'x', 1, 'h-zweit')");
$svc->accounts->createReenroll($db->lastId(), $uid, '203.0.113.0/24');
check('Token: Zurücksetzen des Kontos widerruft dessen Schlüssel', (int) $db->value('SELECT COUNT(*) FROM backup_tokens WHERE revoked_at IS NULL') === 0);
$auto = static fn (): int => count(array_filter($tk->warnings(), static fn (string $w): bool => str_contains($w, 'automatisch widerrufen')));
check('Token: automatischer Widerruf steht im Hinweisband, von Hand widerrufener nicht', $auto() > 0 && !str_contains(implode(' ', $tk->warnings()), '„eins“ wurde automatisch'));

// Sperren widerruft endgültig
$db->run("UPDATE users SET totp_confirmed_at = 1 WHERE username IN ('lutz', 'zweit')"); // sonst gilt „zweit“ als letzter aktiver Administrator
$zid = (int) $db->value("SELECT id FROM users WHERE username = 'zweit'");
$zk = (new Tokens($db, $A['clock']))->create('zweit', 90, $zid, 'x-zweit')['token'];
check('Token: Schlüssel des zweiten Administrators gilt', $api('ping', $zk)->status === 200);
$revoked = $events('backup_token_revoked');
$svc->accounts->setDisabled($uid, $zid, true, '203.0.113.0/24');
$svc->accounts->setDisabled($uid, $zid, false, '203.0.113.0/24');
check('Token: Sperren widerruft die Schlüssel, Entsperren macht sie nicht wieder gültig', $db->value("SELECT revoked_at FROM backup_tokens WHERE name = 'zweit'") !== null
    && $events('backup_token_revoked') === $revoked + 1 && in_array($api('ping', $zk)->status, [401, 404], true) && $db->value('SELECT disabled_at FROM users WHERE id = ?', [$zid]) === null);

// Herabstufen widerruft endgültig
$dk = (new Tokens($db, $A['clock']))->create('herab', 90, $zid, 'x-herab')['token'];
check('Token: neuer Schlüssel nimmt den Hinweis auf automatischen Widerruf weg', $api('ping', $dk)->status === 200 && $auto() === 0);
$svc->accounts->setRole($uid, $zid, 'editor', '203.0.113.0/24');
$svc->accounts->setRole($uid, $zid, 'admin', '203.0.113.0/24');
check('Token: Herabstufen widerruft die Schlüssel, die Rolle zurück macht sie nicht wieder gültig', $api('ping', $dk)->status === 404 && $auto() === 1);
$did = (int) $db->value("SELECT id FROM backup_tokens WHERE name = 'herab'");
$db->run('UPDATE users SET totp_secret_enc = ? WHERE id = ?', [$svc->keys->encrypt($sa['secret'], 'users:totp:' . $uid), $uid]); // oben zurückgesetzt
$b = lk_login($A, 'lutz', TEST_PASSWORD, $sa['secret']);
$dp = $form();
// alter Tab: „Widerrufen“ oder „Hinweis ausblenden“ zu Abrufen darf den Widerrufs-Hinweis nicht wegnehmen
$b->post('/admin/sicherung/schluessel/' . $did . '/widerrufen', ['_csrf' => TestBrowser::csrf($dp)]);
$b->post('/admin/sicherung/schluessel/' . $did . '/hinweis', ['_csrf' => TestBrowser::csrf($dp), 'bis' => '999999']);
check('Token: alter Tab nimmt den Hinweis zum automatischen Widerruf nicht weg', $auto() > 0);
$b->post('/admin/sicherung/schluessel/' . $did . '/hinweis', ['_csrf' => TestBrowser::csrf($dp), 'widerruf' => '1']);
check('Token: Hinweis lässt sich ausblenden, der Schlüssel bleibt widerrufen', str_contains($dp->body, 'Hinweis ausblenden') && $auto() === 0 && $db->value('SELECT revoked_at FROM backup_tokens WHERE id = ?', [$did]) !== null);

// Notfall-Reset
$N = lk_make($s . '/n', ['LK_RESET_TOKEN' => TEST_RESET_TOKEN]);
lk_setup($N);
$ns = $N['app']->services();
$nk = (new Tokens($ns->db, $N['clock']))->create('notfall', 90, 1, 'x1')['token'];
$nb = new TestBrowser($N['app'], $N['config']);
$page = $nb->get('/admin/reset');
$nb->post('/admin/reset', ['_csrf' => TestBrowser::csrf($page), 'token' => TEST_RESET_TOKEN, 'username' => 'lutz']);
check('Token: Notfall-Reset widerruft die Schlüssel des Kontos', $nk !== null && $ns->db->value('SELECT revoked_at FROM backup_tokens') !== null);

// ------------------------------------------------------------ Wiederherstellung und Update-Rückweg
$W = lk_make($s . '/w', ['LK_RESTORE_DIR' => $s . '/w/public/restore']);
@mkdir($W['config']->restoreDir(), 0777, true);
exec('tar -xf ' . escapeshellarg($s . '/paket.tar') . ' -C ' . escapeshellarg($W['config']->restoreDir()));
$chk = new \PDO('sqlite:' . $W['config']->restoreDir() . '/lichtkammer.sqlite');
check('Token: die Sicherung enthält die Tabelle', (int) $chk->query('SELECT COUNT(*) FROM backup_tokens')->fetchColumn() === 1);
$chk = null;
$wb = new TestBrowser($W['app'], $W['config']);
$wr = $wb->post('/admin/setup/wiederherstellen', ['_csrf' => TestBrowser::csrf($wb->get('/admin/setup/wiederherstellen')), 'token' => TEST_SETUP_TOKEN]);
$wdb = (new \Lichtkammer\App($W['config'], $W['clock'], TEST_ARGON))->services()->db;
check('Token: die Wiederherstellung verwirft die Schlüssel', $wr->status === 200 && (int) $wdb->value('SELECT COUNT(*) FROM users') === 1 && (int) $wdb->value('SELECT COUNT(*) FROM backup_tokens') === 0);

// Abbruch nach dem Tausch (Migration scheitert): die eingespielte Datenbank darf keinen gültigen Schlüssel enthalten
$X = lk_make($s . '/x', ['LK_RESTORE_DIR' => $s . '/x/public/restore']);
$xs = $X['app']->services();
@mkdir($X['config']->restoreDir(), 0777, true);
exec('tar -xf ' . escapeshellarg($s . '/paket.tar') . ' -C ' . escapeshellarg($X['config']->restoreDir()));
$chk = new \PDO('sqlite:' . $X['config']->restoreDir() . '/lichtkammer.sqlite');
$chk->exec("UPDATE meta SET v = '11' WHERE k = 'schema_version'"); // Tabelle ist schon da: Migration 12 scheitert
$chk = null;
$thrown = false;
try {
    (new Restore($X['config']))->restoreDatabase($xs->db, $xs->keys, $X['clock']);
} catch (\Throwable) {
    $thrown = true;
}
$chk = new \PDO('sqlite:' . $X['config']->dataDir() . '/lichtkammer.sqlite');
check('Token: auch nach einem Abbruch beim Einspielen gilt kein alter Schlüssel', $thrown && (int) $chk->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1 && (int) $chk->query('SELECT COUNT(*) FROM backup_tokens')->fetchColumn() === 0);
$chk = null;

@mkdir($s . '/r', 0700, true);
$db->pdo->exec('VACUUM INTO ' . $db->pdo->quote($s . '/r/vorher.sqlite'));
// Prüfung 61 (D3, H-a): Sitzungen, vertraute Geräte und Schlüssel verschwinden schon aus der Kopie, vor dem Tausch
$pre = new \PDO('sqlite:' . $s . '/r/vorher.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$uid = (int) $pre->query('SELECT id FROM users LIMIT 1')->fetchColumn();
$pre->exec("INSERT INTO trusted_devices(id_hash, user_id, created_at, expires_at) VALUES('geraet', $uid, 1, 9999999999)");
$pre->exec("INSERT INTO sessions(id_hash, user_id, stage, csrf_token, created_at, last_seen_at) VALUES('sitzung', $uid, 'full', 'c', 1, 1)");
$pre->exec("INSERT INTO backup_tokens(name, token_id, secret_hash, once_hash, created_at, created_by, expires_at) VALUES('alt', 'aaaaaaaa', 'h', 'o-alt', 1, $uid, 9999999999)");
$pre = null;
$rest = static function (string $file): array {
    $p = new \PDO('sqlite:' . $file);
    $n = [];
    foreach (DbRestore::ACCESS_TABLES as $t) {
        $n[$t] = (int) $p->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    }
    return $n;
};
check('Token: Aufbau, die Sicherung von vor dem Update enthält Sitzung, vertrautes Gerät und Schlüssel', min($rest($s . '/r/vorher.sqlite')) >= 1);
copy($s . '/r/vorher.sqlite', $s . '/r/lichtkammer.sqlite');
DbRestore::restore($s . '/r', $s . '/r/vorher.sqlite', $A['clock']->now());
check('Token: der Update-Rückweg verwirft Schlüssel, Sitzungen und vertraute Geräte', $rest($s . '/r/lichtkammer.sqlite') === ['sessions' => 0, 'trusted_devices' => 0, 'backup_tokens' => 0]);
check('Token: Rückweg lässt keine Arbeitsdatei liegen, die Sicherung selbst bleibt unverändert', glob($s . '/r/lichtkammer.sqlite.neu-*') === [] && min($rest($s . '/r/vorher.sqlite')) >= 1);

// dasselbe mit einer Sicherung im WAL-Modus: nichts darf in einer Nebendatei hängen bleiben
@mkdir($s . '/w', 0700, true);
copy($s . '/r/vorher.sqlite', $s . '/w/vorher.sqlite');
$wal = new \PDO('sqlite:' . $s . '/w/vorher.sqlite');
$walMode = strtolower((string) $wal->query('PRAGMA journal_mode = WAL')->fetchColumn());
$wal = null;
copy($s . '/w/vorher.sqlite', $s . '/w/lichtkammer.sqlite');
DbRestore::restore($s . '/w', $s . '/w/vorher.sqlite', $A['clock']->now());
check('Token: Rückweg aus einer Sicherung im WAL-Modus verwirft die Zugänge ebenso', $walMode === 'wal' && array_sum($rest($s . '/w/lichtkammer.sqlite')) === 0 && glob($s . '/w/lichtkammer.sqlite.neu-*') === []);

// lassen sich die Zugänge nicht entfernen, wird nichts ersetzt (geschlossen scheitern)
@mkdir($s . '/z', 0700, true);
copy($s . '/r/vorher.sqlite', $s . '/z/vorher.sqlite');
$trg = new \PDO('sqlite:' . $s . '/z/vorher.sqlite');
$trg->exec("CREATE TRIGGER nicht_loeschen BEFORE DELETE ON backup_tokens BEGIN SELECT RAISE(ABORT, 'nein'); END");
$trg = null;
file_put_contents($s . '/z/lichtkammer.sqlite', (string) file_get_contents($s . '/data/lichtkammer.sqlite'));
$liveBefore = hash_file('sha256', $s . '/z/lichtkammer.sqlite');
$reason = '';
try {
    DbRestore::restore($s . '/z', $s . '/z/vorher.sqlite', $A['clock']->now());
} catch (\Lichtkammer\Update\UpdateFailed $e) {
    $reason = $e->reason . '/' . $e->detail;
}
check('Token: Rückweg scheitert geschlossen, wenn sich die Zugänge nicht entfernen lassen', $reason === 'db_rueckspielen/zugaenge' && hash_file('sha256', $s . '/z/lichtkammer.sqlite') === $liveBefore
    && glob($s . '/z/lichtkammer.sqlite.neu-*') === [] && glob($s . '/z/lichtkammer.sqlite.vor-*') === []);

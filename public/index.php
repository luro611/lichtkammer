<?php
declare(strict_types=1);

use Lichtkammer\App;
use Lichtkammer\Config;
use Lichtkammer\Request;
use Lichtkammer\Response;
use Lichtkammer\SecurityHeaders;
use Lichtkammer\View;

// Fehler beim Start (Konfiguration, Autoloader) nie anzeigen; in Entwicklung wird unten freigegeben.
ini_set('display_errors', '0');

// BEGIN update-guard (Entwurf 15, 10.10 A2): klein, ohne Abhängigkeiten, bleibt über Versionen gleich.
// Steht nach einem Update der neue Stand länger als 10 Minuten unbestätigt (oder fehlt app/ ganz), wird der alte Code
// zurückgeschaltet (nur Code, nie die Datenbank). Hinweisdatei .lk-update (Pfad des Update-Ordners) legt der Updater an.
if (!function_exists('lk_update_guard')) {
    /** @return string|null null = weiter wie gewohnt; 'neu_laden' = zurückgeschaltet oder Wartung, Besucher soll neu laden */
    function lk_update_guard(string $webroot, string $appDir, ?int $now = null): ?string
    {
        $ptr = $webroot . '/.lk-update';
        if (!is_file($ptr)) {
            return null;
        }
        $lines = explode("\n", (string) @file_get_contents($ptr)); // 1: Update-Ordner, 2: app-Ordner (fehlt app/, ist der Standardpfad falsch)
        $u = rtrim(trim($lines[0]), '/');
        if (isset($lines[1]) && trim($lines[1]) !== '' && trim($lines[1])[0] === '/') {
            $appDir = rtrim(trim($lines[1]), '/');
        }
        $p = json_decode((string) @file_get_contents($u . '/pending.json'), true);
        if ($u === '' || $u[0] !== '/' || !is_array($p) || !is_string($p['id'] ?? null) || preg_match('/^[0-9a-f]{16}$/D', $p['id']) !== 1 || !is_int($p['deadline'] ?? null)) {
            return null;
        }
        $id = $p['id'];
        $missing = !is_file($appDir . '/bootstrap.php');
        $late = ($now ?? time()) >= $p['deadline'] && ($p['db_compatible'] ?? false) === true;
        if (!$missing && !$late) {
            return null;
        }
        $alt = $u . '/alt-' . $id;
        if (!is_dir($alt . '/app')) {
            return $missing ? 'neu_laden' : null;
        }
        $lk = @fopen($u . '/.lock', 'c');
        if ($lk === false || !flock($lk, LOCK_EX | LOCK_NB)) {
            return $missing ? 'neu_laden' : null; // der Updater arbeitet gerade
        }
        $discard = $u . '/verworfen-' . $id . '-' . ($now ?? time());
        $moved = false;
        if (is_dir($appDir)) {
            $moved = @rename($appDir, $discard);
            if (!$moved) { // nichts angefasst: beim nächsten Aufruf noch einmal versuchen, nicht still als erledigt melden
                flock($lk, LOCK_UN);
                return $missing ? 'neu_laden' : null;
            }
        }
        if (!@rename($alt . '/app', $appDir)) {
            if ($moved) {
                @rename($discard, $appDir);
            }
            flock($lk, LOCK_UN);
            return $missing ? 'neu_laden' : null;
        }
        if (is_dir($alt . '/public')) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($alt . '/public', FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && !$f->isLink()) {
                    $to = $webroot . '/' . substr($f->getPathname(), strlen($alt . '/public') + 1);
                    $tmp = dirname($to) . '/.lk-guard-' . $id;
                    if (@copy($f->getPathname(), $tmp)) {
                        @rename($tmp, $to);
                    }
                    @unlink($tmp);
                }
            }
        }
        @unlink($u . '/pending.json');
        @unlink($ptr);
        @unlink($u . '/maintenance.json');
        $st = json_decode((string) @file_get_contents($u . '/state.json'), true);
        if (is_array($st) && ($st['id'] ?? null) === $id) {
            @file_put_contents($u . '/state.json', json_encode(['id' => $id, 'phase' => 'zurueckgestellt', 'at' => $now ?? time()]), LOCK_EX);
        }
        @file_put_contents($u . '/log.jsonl', json_encode(['t' => $now ?? time(), 'id' => $id, 'e' => 'selbstheilung']) . "\n", FILE_APPEND | LOCK_EX);
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        flock($lk, LOCK_UN);
        return 'neu_laden';
    }
}
// END update-guard
$guard = lk_update_guard(__DIR__, is_dir(__DIR__ . '/app') ? __DIR__ . '/app' : dirname(__DIR__) . '/app');
if ($guard !== null) {
    http_response_code(503);
    header('Retry-After: 5');
    header('Content-Type: text/plain; charset=utf-8');
    echo "Wartung. Bitte in einer Minute neu laden.\n";
    exit;
}

// all-inkl: app/ liegt neben index.php im Webroot (per .htaccess gesperrt).
// Docker/Entwicklung: app/ liegt neben public/.
$appDir = is_dir(__DIR__ . '/app') ? __DIR__ . '/app' : dirname(__DIR__) . '/app';
require $appDir . '/bootstrap.php';

$config = Config::load($appDir, __DIR__, getenv() ?: []);
$cookies = array_filter($_COOKIE, 'is_string');
$request = new Request($_SERVER, $config, $_POST, $cookies, null, $_FILES);
$view = new View($appDir . '/templates', $config);

ini_set('display_errors', $config->isDebug() ? '1' : '0');

try {
    $response = (new App($config))->handle($request);
} catch (\Throwable $t) {
    error_log('Lichtkammer: ' . $t::class . ': ' . $t->getMessage());
    $response = Response::html($view->render('error', [
        'title' => 'Fehler',
        'detail' => $config->isDebug() ? $t->getMessage() : null,
    ]), 500);
}

$response = $response->withDefaults(SecurityHeaders::for($request, $config));
$response->send($request->method() === 'HEAD');

<?php
declare(strict_types=1);

namespace Lichtkammer;

final class Request
{
    /**
     * @param array<string,mixed> $server
     * @param array<string,mixed> $post
     * @param array<string,string> $cookies
     */
    public function __construct(
        private readonly array $server,
        private readonly Config $config,
        private readonly array $post = [],
        private readonly array $cookies = [],
        private readonly ?string $body = null,
        /** @var array<string,mixed> $_FILES */
        private readonly array $files = [],
        /** Nur Tests: Dateien gelten als hochgeladen, auch wenn PHP sie nicht selbst angenommen hat. */
        private readonly bool $filesTrusted = false,
    ) {
    }

    /**
     * Eine hochgeladene Datei (Formularfeld): temporärer Pfad und Größe, oder null, wenn keine (gültige) Datei kam.
     * Es zählt nur, was PHP selbst angenommen hat (is_uploaded_file); der Dateiname des Absenders wird nie als Pfad benutzt.
     *
     * @return array{tmp:string,size:int,error:int}|null
     */
    public function uploadedFile(string $key): ?array
    {
        $f = $this->files[$key] ?? null;
        if (!is_array($f) || !is_string($f['tmp_name'] ?? null) || !is_int($f['error'] ?? null) || !is_int($f['size'] ?? null)) {
            return null; // auch Felder mit mehreren Dateien (Listen) gelten nicht
        }
        if ($f['error'] !== UPLOAD_ERR_OK) {
            return ['tmp' => '', 'size' => $f['size'], 'error' => $f['error']];
        }
        if ($f['tmp_name'] === '' || !($this->filesTrusted || is_uploaded_file($f['tmp_name']))) {
            return null;
        }
        return ['tmp' => $f['tmp_name'], 'size' => $f['size'], 'error' => 0];
    }

    /** Vom Absender gemeldeter Dateiname: nur als Anzeigename, nie als Pfad. */
    public function uploadedName(string $key): string
    {
        $v = $this->files[$key]['name'] ?? '';
        return is_string($v) ? $v : '';
    }

    public function method(): string
    {
        return strtoupper((string) ($this->server['REQUEST_METHOD'] ?? 'GET'));
    }

    /** Pfad ohne Query, immer mit führendem Schrägstrich, ohne doppelte Schrägstriche. */
    public function path(): string
    {
        $uri = (string) ($this->server['REQUEST_URI'] ?? '/');
        $path = rawurldecode(strtok($uri, '?#') ?: '/');
        $path = preg_replace('#/+#', '/', '/' . $path) ?? '/';
        return $path;
    }

    /** Query-Parameter (nur Strings). */
    public function query(string $key): string
    {
        $uri = (string) ($this->server['REQUEST_URI'] ?? '');
        $q = parse_url($uri, PHP_URL_QUERY);
        if (!is_string($q)) {
            return '';
        }
        parse_str($q, $out);
        return is_string($out[$key] ?? null) ? $out[$key] : '';
    }

    /** Formularwert als String (Arrays und fehlende Werte werden zu ''). */
    public function input(string $key): string
    {
        $v = $this->post[$key] ?? '';
        return is_string($v) ? $v : '';
    }

    /** Liste aus name[]-Feldern (nur Strings, höchstens 500). @return list<string> */
    public function inputList(string $key): array
    {
        $v = $this->post[$key] ?? [];
        if (!is_array($v)) {
            return [];
        }
        return array_slice(array_values(array_filter($v, 'is_string')), 0, 500);
    }

    /** Angekündigte Länge des Anfragekörpers in Byte (0, wenn unbekannt). */
    public function contentLength(): int
    {
        $v = $this->server['CONTENT_LENGTH'] ?? '';
        return is_string($v) && ctype_digit($v) ? (int) $v : 0;
    }

    /** Kopfzeile, z. B. header('X-CSRF-Token'). */
    public function header(string $name): string
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $v = $this->server[$key] ?? '';
        if ($v === '' && $key === 'HTTP_AUTHORIZATION') { // Apache mit PHP-FPM: kommt über RewriteRule [E=…] als REDIRECT_…
            $v = $this->server['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        }
        return is_string($v) ? $v : '';
    }

    /** Roher Anfragekörper (für Upload-Stücke); höchstens $max Byte. */
    public function body(int $max): string
    {
        if ($this->body !== null) {
            return substr($this->body, 0, $max + 1);
        }
        return (string) file_get_contents('php://input', false, null, 0, $max + 1);
    }

    /** Inhaltstyp ohne Zusätze (z. B. „application/json“), kleingeschrieben. */
    public function contentType(): string
    {
        $v = $this->server['CONTENT_TYPE'] ?? $this->server['HTTP_CONTENT_TYPE'] ?? '';
        return is_string($v) ? strtolower(trim(explode(';', $v)[0])) : '';
    }

    public function cookie(string $name): string
    {
        $v = $this->cookies[$name] ?? '';
        return is_string($v) ? $v : '';
    }

    /** Angefragter Host, klein geschrieben, ohne Port; leer, wenn ungültig. */
    public function host(): string
    {
        $h = strtolower(trim((string) ($this->server['HTTP_HOST'] ?? '')));
        $h = preg_replace('/:\d+$/', '', $h) ?? '';
        return preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $h) === 1 ? $h : '';
    }

    /** Pfad und Query der Anfrage, immer mit führendem Schrägstrich, ohne Steuerzeichen. */
    public function requestUri(): string
    {
        $uri = (string) ($this->server['REQUEST_URI'] ?? '/');
        $uri = preg_replace('/[\x00-\x20\x7f\\\\]/', '', $uri) ?? '/';
        return '/' . ltrim($uri, '/');
    }

    /** Maßgeblich ist nur REMOTE_ADDR (in Docker setzt mod_remoteip sie für vertraute Proxys). */
    public function remoteAddr(): string
    {
        return (string) ($this->server['REMOTE_ADDR'] ?? '');
    }

    public function userAgent(): string
    {
        return (string) ($this->server['HTTP_USER_AGENT'] ?? '');
    }

    public function isHttps(): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if ($this->config->trustProxy()) {
            // Mehrere Proxys hängen rechts an: der LETZTE Eintrag stammt vom eigenen Proxy, nicht vom Client.
            $parts = explode(',', (string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? ''));
            return strtolower(trim((string) end($parts))) === 'https';
        }
        return false;
    }
}

<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * .htaccess beim Update nicht blind ersetzen (Entwurf 15, 10.10 T3): Lichtkammer pflegt nur den Block zwischen
 * "# BEGIN Lichtkammer" und "# END Lichtkammer"; Zeilen davor und danach (Hoster, Betreiber) bleiben.
 * Fehlt die Markierung (alte Installation), wird nur ersetzt, wenn die Datei Byte für Byte einer bekannten
 * Lichtkammer-Fassung entspricht; sonst bleibt sie unberührt und das Update meldet es.
 */
final class HtaccessBlock
{
    public const BEGIN = '# BEGIN Lichtkammer';
    public const END = '# END Lichtkammer';

    /** SHA-256 der .htaccess-Fassungen aus dem Verlauf des Repositories (vor der Markierung). */
    public const KNOWN_SHA256 = [
        '0bbba019dc6c9468d635e5edfb80eee7ab63d44fa3956426ca2159b87079ce9f',
        '30852c4b2bb99f8fcf0d0dc563db00b540eb964819d6bf3c87c1f57e1e967699',
        '805c62cf2394c555f2c59a44f86093dd9533ab04782746fcf093c26683c1d0d4',
        '3739c3d83fd62eed4270f59ad4b3a1b78991e31026526c419a819cb19984e078',
        '700b46ec30bdd481b5542fde769b083dc72ddf13df9d4d9f6e4fe70192f684dc',
        '610ffd377294ab8e23a5a5e89f8ee4a255f6cdedde05203ca08c265f45bccfc5',
        'f52f007f2557d147e580d89a4ee6aa62b2a1c1176aa54760d8d0475435e9133e',
    ];

    /**
     * @return string|null neuer Inhalt; null = nicht anfassen (Grund über $why: 'gleich', 'fremd', 'neu_ohne_block')
     */
    public static function merge(?string $current, string $new, ?string &$why = null): ?string
    {
        $block = self::extract($new);
        if ($block === null) {
            $why = 'neu_ohne_block';
            return null;
        }
        if ($current === null || $current === '') {
            $why = null;
            return $new;
        }
        $cur = self::locate($current);
        if ($cur === false) {
            $why = 'fremd'; // kaputte Markierung (mehrfach, falsche Reihenfolge)
            return null;
        }
        if ($cur !== null) {
            $out = substr($current, 0, $cur[0]) . $block . substr($current, $cur[1]);
        } elseif (in_array(hash('sha256', $current), self::KNOWN_SHA256, true)) {
            $out = $new;
        } else {
            $why = 'fremd';
            return null;
        }
        if ($out === $current) {
            $why = 'gleich';
            return null;
        }
        $why = null;
        return $out;
    }

    /** Der Block samt Markierungszeilen (ohne das Zeilenende nach END) oder null. */
    public static function extract(string $s): ?string
    {
        $l = self::locate($s);
        return is_array($l) ? substr($s, $l[0], $l[1] - $l[0]) : null;
    }

    /** @return array{0:int,1:int}|null|false [Beginn, Ende] des Blocks; null = keiner; false = mehrdeutig */
    private static function locate(string $s): array|null|false
    {
        $nb = preg_match_all('/^' . preg_quote(self::BEGIN, '/') . '[ \t]*\r?$/m', $s, $b, PREG_OFFSET_CAPTURE);
        $ne = preg_match_all('/^' . preg_quote(self::END, '/') . '[ \t]*\r?$/m', $s, $e, PREG_OFFSET_CAPTURE);
        if ($nb === 0 && $ne === 0) {
            return null;
        }
        if ($nb !== 1 || $ne !== 1 || $e[0][0][1] < $b[0][0][1]) {
            return false;
        }
        return [$b[0][0][1], $e[0][0][1] + strlen($e[0][0][0])];
    }
}

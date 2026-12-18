<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Signatur über die genauen Bytes von MANIFEST.json, mit fester Vorsilbe (10.10 S2), ed25519 (libsodium).
 * Die Vorsilbe verhindert, dass dieselbe Signatur für etwas anderes gilt; die Wurzelsignatur hat eine eigene.
 */
final class Signature
{
    public const PREFIX_RELEASE = "lichtkammer-update-v1\0";
    public const PREFIX_ROOT = "lichtkammer-update-root-v1\0";
    public const SIG_BYTES = 64;

    public static function message(string $prefix, string $manifestBytes): string
    {
        return $prefix . $manifestBytes;
    }

    /** Signiert (nur für das Release-Werkzeug und Tests). $secret = 64-Byte-Geheimschlüssel von sodium. */
    public static function sign(string $prefix, string $manifestBytes, string $secret): string
    {
        return sodium_crypto_sign_detached(self::message($prefix, $manifestBytes), $secret);
    }

    /** @param string $publicB64 öffentlicher Schlüssel, Base64 (ungültig → false, nie eine Ausnahme) */
    public static function verify(string $prefix, string $manifestBytes, string $sig, string $publicB64): bool
    {
        if (strlen($sig) !== self::SIG_BYTES) {
            return false;
        }
        $pk = base64_decode($publicB64, true);
        if ($pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }
        return sodium_crypto_sign_verify_detached($sig, self::message($prefix, $manifestBytes), $pk);
    }

    /**
     * Prüft gegen eine feste Schlüsselliste und liefert die key_id des passenden Schlüssels (oder null).
     * @param array<string,string> $keys key_id => öffentlicher Schlüssel (Base64)
     */
    public static function verifyAny(string $prefix, string $manifestBytes, string $sig, array $keys): ?string
    {
        foreach ($keys as $id => $pub) {
            if (self::verify($prefix, $manifestBytes, $sig, $pub)) {
                return (string) $id;
            }
        }
        return null;
    }
}

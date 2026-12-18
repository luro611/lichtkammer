<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Feste Liste der öffentlichen Schlüssel für Update-Pakete (libsodium, ed25519, Base64 der 32 Byte).
 * Rotation: neue Schlüssel kommen in einer Version dazu, die noch mit dem alten signiert ist; ein Paket,
 * das diese Datei ändert, braucht zusätzlich die Signatur des Wurzelschlüssels (Entwurf 15, 10.10 S7).
 *
 * ACHTUNG: Die Einträge unten sind PLATZHALTER (Wegwerf-Schlüssel, deren privater Teil nie aufbewahrt wurde).
 * Vor dem ersten echten Update-Release erzeugt Lutz die echten Schlüssel (docs/betrieb/Update-Schluessel.md)
 * und trägt die öffentlichen Teile hier ein. Mit den Platzhaltern kann kein Paket gültig signiert werden.
 */
final class PublicKey
{
    /** Release-Schlüssel (liegt auf dem Mac von Lutz): key_id => öffentlicher Schlüssel (Base64). @return array<string,string> */
    public static function release(): array
    {
        return [
            'platzhalter-release' => 'PLATZHALTER_RELEASE',
        ];
    }

    /** Wurzelschlüssel (offline): key_id => öffentlicher Schlüssel (Base64). Nur nötig, wenn sich diese Liste ändert. @return array<string,string> */
    public static function root(): array
    {
        return [
            'platzhalter-wurzel' => 'PLATZHALTER_WURZEL',
        ];
    }
}

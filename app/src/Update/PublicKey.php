<?php
declare(strict_types=1);

namespace Lichtkammer\Update;

/**
 * Feste Liste der öffentlichen Schlüssel für Update-Pakete (libsodium, ed25519, Base64 der 32 Byte).
 * Rotation: neue Schlüssel kommen in einer Version dazu, die noch mit dem alten signiert ist; ein Paket,
 * das diese Datei ändert, braucht zusätzlich die Signatur des Wurzelschlüssels (Entwurf 15, 10.10 S7).
 *
 * Die privaten Teile liegen verschlüsselt bei Lutz, nie im Repository (docs/betrieb/Update-Schluessel.md).
 */
final class PublicKey
{
    /** Release-Schlüssel (liegt auf dem Mac von Lutz): key_id => öffentlicher Schlüssel (Base64). @return array<string,string> */
    public static function release(): array
    {
        return [
            'lk-release-1' => 'KFuoY5u/e9hYThxsUWuxz9bpZtZsHg7fUiWDvffEN40=',
        ];
    }

    /** Wurzelschlüssel (offline): key_id => öffentlicher Schlüssel (Base64). Nur nötig, wenn sich diese Liste ändert. @return array<string,string> */
    public static function root(): array
    {
        return [
            'lk-wurzel-1' => 'gCamkuL8jBvwflUId1hfuRC5Hx68S0xpSGiHNUDzsu0=',
        ];
    }
}

<?php
/**
 * One login for the owner's brands (owner, 7 Dec 2026): logged in to TM Admin, the "Starz by Salony" button opens the Starz admin
 * already logged in. TM signs a short note ("this is <owner email>, valid 60 seconds") with a private key that never leaves this
 * server (Ed25519). The other brand checks the signature with the PUBLIC key (auth.sso_key, safe to show anyone) and starts
 * its own session. No password is sent and the note stops working after a minute.
 */

declare(strict_types=1);

namespace App\Services;

use App\Api\ApiException;

final class BrandSso
{
    private const KEY = 'sso.ed25519';
    private const TTL = 60;
    /** Turn on only after the other brand has its sso.php (docs/STARZ_SSO_HANDOFF.md). Off = the button opens the normal admin address. */
    public const LIVE = ['starz' => true];
    private const PLAIN = ['starz' => 'https://www.starzbysalony.com/admin/dashboard.html'];
    /** brand => [audience written in the note, page that receives it] */
    public const BRANDS = [
        'starz' => ['starzbysalony.com', 'https://www.starzbysalony.com/backend/sso.php'],
    ];

    private static function pair(): string
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            throw new ApiException('This server cannot make the login note (PHP sodium is missing).', 500);
        }
        $kp = Orders::get(self::KEY, '');
        if ($kp === '') {
            $kp = base64_encode(sodium_crypto_sign_keypair());
            Orders::set(self::KEY, $kp);
        }
        return (string) base64_decode($kp, true);
    }

    /** The public key (base64) the other brand uses to check the note. Safe to share. */
    public static function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(self::pair()));
    }

    private static function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** Address that opens the other brand's admin logged in, for the owner who is logged in now. */
    public static function link(string $brand, array $user): string
    {
        if (!isset(self::BRANDS[$brand])) {
            throw new ApiException('Unknown brand.', 404);
        }
        [$aud, $url] = self::BRANDS[$brand];
        if (empty(self::LIVE[$brand])) {
            return self::PLAIN[$brand];
        }
        $now = time();
        $payload = self::b64u(json_encode([
            'iss' => 'tmperfumehouse.com', 'aud' => $aud, 'email' => strtolower((string) $user['email']),
            'name' => (string) ($user['name'] ?? ''), 'iat' => $now, 'exp' => $now + self::TTL, 'jti' => bin2hex(random_bytes(12)),
        ], JSON_UNESCAPED_SLASHES));
        $sig = self::b64u(sodium_crypto_sign_detached($payload, sodium_crypto_sign_secretkey(self::pair())));
        return $url . '?t=' . $payload . '.' . $sig;
    }
}

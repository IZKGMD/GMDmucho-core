<?php

declare(strict_types=1);

namespace MuchoCore\Account;

use MuchoCore\Core\Environment;

final class VerifiedCredentialCache
{
    private const TTL = 30;

    public static function verify(string $credential, string $storedHash): bool
    {
        if ($storedHash === '') {
            return false;
        }
        $key = null;
        $proof = null;
        try {
            $secret = self::secret();
            if ($secret !== null) {
                // A credential change rotates the cache key automatically.
                $key = self::prefix() . hash_hmac('sha256', $storedHash, $secret);
                $proof = hash_hmac('sha256', $key . "\0" . $credential, $secret, true);
                $cached = apcu_fetch($key);
                if (is_string($cached) && hash_equals($cached, $proof)) {
                    return true;
                }
            }
        } catch (\Throwable $error) {
            // APCu is optional. Verify against the stored hash on failure.
            $key = null;
        }

        if (!password_verify($credential, $storedHash)) {
            return false;
        }
        if ($key !== null) {
            try {
                apcu_store($key, $proof, self::TTL);
            } catch (\Throwable $error) {
                // A failed cache write cannot invalidate a verified login.
            }
        }
        return true;
    }

    private static function secret(): ?string
    {
        if (
            Environment::get('MUCHO_AUTH_CACHE', '0') !== '1'
            || !function_exists('apcu_enabled')
            || !apcu_enabled()
        ) {
            return null;
        }

        $key = self::prefix() . 'key';
        $secret = apcu_fetch($key);
        if (!is_string($secret)) {
            apcu_add($key, random_bytes(32));
            $secret = apcu_fetch($key);
        }

        return is_string($secret) && strlen($secret) === 32 ? $secret : null;
    }

    private static function prefix(): string
    {
        return 'muchocore:credential:v1:' . dirname(__DIR__, 2) . ':';
    }
}

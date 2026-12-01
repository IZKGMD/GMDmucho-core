<?php

declare(strict_types=1);

namespace MuchoCore\Account;

/** Geometry Dash credential derivation, independent of persistence or login flow. */
final class Gjp2Credential
{
    const CURRENT_SALT = 'mI29fmAnxgTs';
    const LEGACY_SALT = 'mPtFakeGJKeyPair';

    public static function derive(string $password): string
    {
        return sha1($password . self::CURRENT_SALT);
    }

    /** Imported accounts can still carry the historical MuchoCore salt. */
    public static function matchesPassword(string $password, string $storedHash): bool
    {
        if ($password === '' || $storedHash === '') {
            return false;
        }

        return password_verify(self::derive($password), $storedHash)
            || password_verify(sha1($password . self::LEGACY_SALT), $storedHash);
    }

    /** Bcrypt cannot represent password bytes beyond its 72-byte limit. */
    public static function canHashNewPassword(string $password): bool
    {
        return $password !== '' && strlen($password) <= 72 && strpos($password, "\0") === false;
    }
}

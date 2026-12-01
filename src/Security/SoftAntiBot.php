<?php

declare(strict_types=1);

namespace MuchoCore\Security;

final class SoftAntiBot
{
    private const MIN_FORM_AGE = 1.0;
    private const MAX_FORM_AGE = 1800.0;
    private const MAX_PENDING = 4;

    /** Create an invisible, single-use token scoped to a form. */
    public static function issue(string $scope): array
    {
        $now = microtime(true);
        $states = self::pending($scope, $now);
        $token = bin2hex(random_bytes(16));
        $states[] = ['token'=>$token, 'started_at'=>$now];
        self::save($scope, array_slice($states, -self::MAX_PENDING));
        return ['token'=>$token];
    }

    public static function verify(string $scope, string $token, string $honeypot): bool
    {
        if (trim($honeypot) !== '' || !self::validToken($token)) {
            return false;
        }
        $now = microtime(true);
        $states = self::pending($scope, $now);
        $matched = false;
        $accepted = false;
        foreach ($states as $index => $state) {
            if (!hash_equals($state['token'], $token)) {
                continue;
            }
            // Consume every matching entry even if submitted too early.
            unset($states[$index]);
            if (!$matched) {
                $accepted = $now - $state['started_at'] >= self::MIN_FORM_AGE;
                $matched = true;
            }
        }
        self::save($scope, array_values($states));
        return $accepted;
    }

    private static function validToken($token): bool
    {
        return is_string($token) && strlen($token) === 32
            && preg_match('/^[a-f0-9]{32}$/D', $token) === 1;
    }

    /** Retain only well-formed, unexpired tokens for this scope. */
    private static function pending(string $scope, float $now): array
    {
        $root = $_SESSION['mucho_antibot'] ?? [];
        $states = is_array($root) ? ($root[$scope] ?? []) : [];
        $valid = [];
        if (!is_array($states)) {
            return $valid;
        }
        foreach ($states as $state) {
            if (!is_array($state) || !self::validToken($state['token'] ?? null)) {
                continue;
            }
            $started = $state['started_at'] ?? null;
            if ((!is_int($started) && !is_float($started)) || !is_finite((float)$started)
                || $started <= 0 || $started > $now || $now - $started > self::MAX_FORM_AGE) {
                continue;
            }
            $valid[] = ['token'=>$state['token'], 'started_at'=>$started];
        }
        return array_slice($valid, -self::MAX_PENDING);
    }

    private static function save(string $scope, array $states): void
    {
        if ($states === []) {
            if (isset($_SESSION['mucho_antibot']) && is_array($_SESSION['mucho_antibot'])) {
                unset($_SESSION['mucho_antibot'][$scope]);
            }
            return;
        }
        if (!isset($_SESSION['mucho_antibot']) || !is_array($_SESSION['mucho_antibot'])) {
            $_SESSION['mucho_antibot'] = [];
        }
        $_SESSION['mucho_antibot'][$scope] = $states;
    }
}

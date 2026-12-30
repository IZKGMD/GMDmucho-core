<?php

declare(strict_types=1);

namespace MuchoCore\Account;

use MuchoCore\Admin\AdminSmtp;
use MuchoCore\Security\RateLimiter;

final readonly class RecoveryService
{
    private const TOKEN_TTL_SECONDS = 1800;

    public function __construct(
        private RecoveryRepository $repository,
        private RateLimiter $rateLimiter = new RateLimiter()
    ) {
    }

    public function requestReset(
        string $identity,
        string $ip,
        string $baseUrl
    ): void {
        $identity = trim($identity);

        if ($identity === '' || strlen($identity) > 254) {
            return;
        }

        if (!$this->rateLimiter->allowStrict(
            'recovery-ip|' . $ip,
            5,
            900
        )) {
            return;
        }

        $normalized = strtolower($identity);

        if (!$this->rateLimiter->allowStrict(
            'recovery-identity|' . hash('sha256', $normalized),
            3,
            900
        )) {
            return;
        }

        $account = $this->repository->findAccountByIdentity($identity);

        if (
            $account === null ||
            (int)($account['is_active'] ?? 0) !== 1 ||
            (int)($account['is_banned'] ?? 0) === 1
        ) {
            return;
        }

        $email = trim((string)($account['email'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $this->repository->createToken(
            (int)$account['account_id'],
            $tokenHash,
            self::TOKEN_TTL_SECONDS,
            hash('sha256', $ip)
        );

        $link = rtrim($baseUrl, '/')
            . '/api/api/accounts/lostusername.php?token='
            . rawurlencode($token);

        $this->sendMail(
            $email,
            (string)$account['username'],
            $link
        );

        $this->repository->audit(
            (int)$account['account_id'],
            'account.recovery.requested',
            $ip
        );
    }

    public function tokenIsValid(string $token): bool
    {
        $token = trim($token);

        if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
            return false;
        }

        return $this->repository->tokenIsValid(
            hash('sha256', strtolower($token))
        );
    }

    public function resetPassword(
        string $token,
        string $password,
        string $confirmation,
        string $ip
    ): bool {
        $token = trim($token);

        if (
            !preg_match('/^[a-f0-9]{64}$/i', $token) ||
            strlen($password) < 8 ||
            !Gjp2Credential::canHashNewPassword($password) ||
            !hash_equals($password, $confirmation)
        ) {
            return false;
        }

        if (!$this->rateLimiter->allowStrict(
            'recovery-reset-ip|' . $ip,
            10,
            900
        )) {
            return false;
        }

        $passwordHash = password_hash(
            $password,
            PASSWORD_DEFAULT
        );

        $gjp2 = Gjp2Credential::derive($password);

        $gjp2Hash = password_hash(
            $gjp2,
            PASSWORD_DEFAULT
        );

        $accountId = $this->repository->resetPassword(
            hash('sha256', strtolower($token)),
            $passwordHash,
            $gjp2Hash
        );

        if ($accountId === null) {
            return false;
        }

        $this->repository->audit(
            $accountId,
            'account.recovery.completed',
            $ip
        );

        return true;
    }

    public function resetPasswordWithCode(
        string $username,
        string $code,
        string $password,
        string $confirmation,
        string $ip
    ): bool {
        $username = trim($username);
        $code = strtoupper(trim($code));
        if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/D', $username)
            || !preg_match('/^[A-F0-9]{32}$/D', $code)
            || strlen($password) < 8
            || !Gjp2Credential::canHashNewPassword($password)
            || !hash_equals($password, $confirmation)) {
            return false;
        }
        if (!$this->rateLimiter->allowStrict('recovery-code-ip|' . $ip, 10, 900)
            || !$this->rateLimiter->allowStrict('recovery-code-user|' . hash('sha256', strtolower($username)), 5, 900)) {
            return false;
        }

        return $this->repository->resetPasswordWithCode(
            $username,
            hash('sha256', $code),
            password_hash($password, PASSWORD_DEFAULT),
            password_hash(Gjp2Credential::derive($password), PASSWORD_DEFAULT),
            $ip
        );
    }

    private function sendMail(
        string $email,
        string $username,
        string $link
    ): void {
        $safeUsername = preg_replace('/[\\r\n\\x00-\\x1F\\x7F]/', '', $username) ?? '';
        $sent = AdminSmtp::send(
            $email,
            'MuchoCore account recovery',
            "Hello, {$safeUsername}!\n\n"
                . "To recover your MuchoCore account, open this link:\n"
                . $link . "\n\n"
                . "This link is valid for 30 minutes and can only be used once.\n"
                . "If you did not request this recovery email, you can safely ignore it.\n"
        );

        if (!$sent) {
            error_log('[MuchoCore Recovery] SMTP delivery failed.');
        }
    }
}
}

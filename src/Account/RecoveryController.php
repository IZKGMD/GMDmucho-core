<?php

declare(strict_types=1);

namespace MuchoCore\Account;

use MuchoCore\Admin\AdminSmtp;
use MuchoCore\Branding\BrandingService;
use MuchoCore\Database\Database;
use MuchoCore\Core\Environment;
use MuchoCore\Security\RateLimiter;
use MuchoCore\Security\Turnstile;

final class RecoveryController
{
    private RecoveryService $service;
    private array $branding;

    public function __construct()
    {
        $db = (new Database())->connection();

        $this->branding = (new BrandingService($db))->get();

        $this->service = new RecoveryService(
            new RecoveryRepository($db),
            new RateLimiter(Environment::get('MUCHO_ACCOUNT_RATE_DIR'))
        );
    }

    public function handle(): void
    {
        $this->securityHeaders();
        $this->session();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->handlePost();
            return;
        }

        $token = $this->token();

        if ($token !== '') {
            $this->renderReset(
                $token,
                $this->service->tokenIsValid($token)
            );
            return;
        }

        $this->renderRequest();
    }

    private function handlePost(): void
    {
        if (!hash_equals(
            $this->csrfToken(),
            $this->postString('csrf')
        )) {
            $this->renderMessage(
                'This page has expired.',
                'Refresh the page and try again.'
            );
            return;
        }

        $action = $this->postString('action');

        if ($action === 'request') {
            if (Turnstile::enabled()) {
                $token = $this->postString('cf-turnstile-response');
                $expectedHostname = parse_url(
                    (string)(getenv('MUCHO_ACCOUNT_URL') ?: ''),
                    PHP_URL_HOST
                );

                if (!Turnstile::verify(
                    $token,
                    'recovery',
                    is_string($expectedHostname) ? $expectedHostname : null
                )) {
                    $this->renderRequest('Complete the security check and try again.');
                    return;
                }
            }

            $identity = $this->postString('identity');

            $this->service->requestReset(
                $identity,
                $this->clientIp(),
                $this->baseUrl()
            );

            $this->renderMessage(
                'Check your email',
                'If an eligible account matches, a recovery link has been sent to its email address.'
            );
            return;
        }

        if ($action === 'reset') {
            $token = $this->postString('token');
            $password = $this->postString('password');
            $confirmation = $this->postString('password_confirmation');

            if (!$this->service->resetPassword(
                $token,
                $password,
                $confirmation,
                $this->clientIp()
            )) {
                $valid = $this->service->tokenIsValid($token);
                $this->renderReset(
                    $token,
                    $valid,
                    $valid ? 'Check that your passwords match and meet the length limit, or try again later.'
                        : 'This link is invalid or has expired.'
                );
                return;
            }

            $this->renderMessage(
                'Password changed',
                'Your new password has been saved. Return to Geometry Dash and sign in.'
            );
            return;
        }

        if ($action === 'backup_code') {
            $ok = $this->service->resetPasswordWithCode(
                $this->postString('username'),
                $this->postString('recovery_code'),
                $this->postString('password'),
                $this->postString('password_confirmation'),
                $this->clientIp()
            );
            if (!$ok) {
                $this->renderRequest('That recovery code is invalid, already used, or the new password does not meet the requirements.');
                return;
            }
            $this->renderMessage(
                'Password changed',
                'Your new password has been saved. Return to Geometry Dash and sign in.'
            );
            return;
        }

        $this->renderMessage(
            'Invalid request',
            'Go back and open the recovery page again.'
        );
    }

    private function renderRequest(
        string $error = ''
    ): void {
        $turnstile = '';

        if (Turnstile::enabled()) {
            $turnstile =
                '<div class="turnstile-box" style="margin:12px 0;min-height:66px">' .
                '<div class="cf-turnstile" data-sitekey="' .
                $this->e(Turnstile::siteKey()) .
                '" data-theme="auto" data-action="recovery"></div>' .
                '</div>';
        }

        $emailRecoveryForm = AdminSmtp::configured()
            ? '<form method="post" autocomplete="off">'
                . '<input type="hidden" name="csrf" value="' . $this->e($this->csrfToken()) . '">'
                . '<input type="hidden" name="action" value="request">'
                . '<label for="identity">Username or email</label>'
                . '<input id="identity" name="identity" type="text" maxlength="254" placeholder="For example: Player123" autocomplete="username" required>'
                . $turnstile
                . '<button type="submit">Send recovery link</button></form>'
            : '<div class="hint">Email delivery is not configured. Use a backup recovery code below.</div>';

        $content = '
            <div class="eyebrow">ACCOUNT RECOVERY</div>
            <h1>Account recovery</h1>
            <p class="lead">
                Recover with a verified email link or a one-time backup code.
            </p>
            ' . $this->flash($error, 'error') . '
            ' . $emailRecoveryForm . '
            <div class="hint">
                Email recovery links can be used once and expire after 30 minutes.
            </div>
            <hr>
            <h2>Use a backup code</h2>
            <p class="hint">Enter one of the recovery codes you saved from Account Management.</p>
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf" value="' . $this->e($this->csrfToken()) . '">
                <input type="hidden" name="action" value="backup_code">
                <label for="backup_username">Username</label>
                <input id="backup_username" name="username" maxlength="20" autocomplete="username" required>
                <label for="recovery_code">One-time recovery code</label>
                <input id="recovery_code" name="recovery_code" maxlength="32" pattern="[A-Fa-f0-9]{32}" autocomplete="off" required>
                <label for="backup_password">New password</label>
                <input id="backup_password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                <label for="backup_password_confirmation">Confirm new password</label>
                <input id="backup_password_confirmation" name="password_confirmation" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                <button type="submit">Reset with backup code</button>
            </form>
        ';

        $this->page($content);
    }

    private function renderReset(
        string $token,
        bool $valid,
        string $error = ''
    ): void {
        if (!$valid) {
            $content = '
                <div class="eyebrow">ACCOUNT RECOVERY</div>
                <h1>Invalid link</h1>
                <p class="lead">
                    This link may have already been used or expired.
                </p>
                <a class="button secondary" href="/api/api/accounts/lostusername.php">
                    Request a new link
                </a>
            ';

            $this->page($content);
            return;
        }

        $content = '
            <div class="eyebrow">ACCOUNT RECOVERY</div>
            <h1>New password</h1>
            <p class="lead">
                Choose a new password for your account.
            </p>
            ' . $this->flash($error, 'error') . '
            <form method="post" autocomplete="off">
                <input type="hidden" name="csrf" value="' . $this->e($this->csrfToken()) . '">
                <input type="hidden" name="action" value="reset">
                <input type="hidden" name="token" value="' . $this->e($token) . '">

                <label for="password">New password</label>
                <input
                    id="password"
                    name="password"
                    type="password"
                    minlength="8"
                    maxlength="72"
                    autocomplete="new-password"
                    required
                >

                <label for="password_confirmation">Confirm password</label>
                <input
                    id="password_confirmation"
                    name="password_confirmation"
                    type="password"
                    minlength="8"
                    maxlength="72"
                    autocomplete="new-password"
                    required
                >

                <button type="submit">Save new password</button>
            </form>

            <div class="hint">
                Passwords must contain at least 8 characters.
            </div>
        ';

        $this->page($content);
    }

    private function renderMessage(
        string $title,
        string $message
    ): void {
        $content = '
            <div class="eyebrow">MUCHOCORE</div>
            <h1>' . $this->e($title) . '</h1>
            <p class="lead">' . $this->e($message) . '</p>
            <a class="button secondary" href="/api/api/accounts/lostusername.php">
                Back to account recovery
            </a>
        ';

        $this->page($content);
    }

    private function page(string $content): void
    {


        $serverCredit = '';
        if (
            !empty($this->branding['server_by_name']) &&
            !empty($this->branding['social_url'])
        ) {
            $serverCredit =
                ' · Server by <a href="' .
                $this->e((string)$this->branding['social_url']) .
                '" target="_blank" rel="noopener noreferrer">' .
                $this->e((string)$this->branding['server_by_name']) .
                '</a>';
        }

        echo '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<link rel="icon" href="/assets/muchocore-favicon-v4.png" type="image/png" sizes="64x64">
<title>MuchoCore — account recovery</title>
<link rel="stylesheet" href="/recovery/recovery.css">
<link rel="stylesheet" href="/muchocore-theme.css?v=3">
<link rel="stylesheet" href="/assets/product-ui.css?v=2">
<script src="/muchocore-theme.js?v=4" defer></script>
' . (Turnstile::enabled()
    ? '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'
    : '') . '
</head>
<body class="mc-workspace">
<div class="aurora aurora-a"></div>
<div class="aurora aurora-b"></div>

<main class="shell">
    <section class="card">
        <div class="brand"><img class="mc-brand-mark" src="/assets/muchocore-icon.png?v=3" alt="" width="44" height="44" decoding="async"><span>MuchoCore</span></div>
        ' . $content . '
    </section>

    <footer>
        <span>Account Recovery' .
            $serverCredit .
            ' · Powered by MuchoCore 🛡️</span>
        <a href="https://github.com/IZKGMD/GMDmucho-core" target="_blank" rel="noopener noreferrer">GitHub</a>
    </footer>
</main>
</body>
</html>';
    }

    private function flash(
        string $text,
        string $type
    ): string {
        if ($text === '') {
            return '';
        }

        return '<div class="flash ' .
            $this->e($type) .
            '">' .
            $this->e($text) .
            '</div>';
    }

    private function token(): string
    {
        $token = $_GET['token'] ?? '';
        if (!is_string($token)) return '';

        return preg_match(
            '/^[a-f0-9]{64}$/i',
            $token
        ) === 1 ? $token : '';
    }

    private function postString(string $key): string
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    private function csrfToken(): string
    {
        if (
            empty($_SESSION['recovery_csrf']) ||
            !is_string($_SESSION['recovery_csrf'])
        ) {
            $_SESSION['recovery_csrf'] =
                bin2hex(random_bytes(32));
        }

        return $_SESSION['recovery_csrf'];
    }

    private function session(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $https =
            (($_SERVER['HTTPS'] ?? '') === 'on') ||
            (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set(
            'session.cookie_secure',
            $https ? '1' : '0'
        );
        ini_set(
            'session.cookie_samesite',
            'Lax'
        );

        session_name('MUCHO_RECOVERY');
        session_start();
    }

    private function clientIp(): string
    {
        return \MuchoCore\Http\ClientIp::resolve($_SERVER);
    }

    private function baseUrl(): string
    {
        $configured = trim(
            (string)(
                $_ENV['MUCHO_PUBLIC_URL']
                ?? getenv('MUCHO_PUBLIC_URL')
                ?? ''
            )
        );

        if ($configured === '') {
            $configured = trim(
                (string)(
                    $_ENV['MUCHO_ACCOUNT_URL']
                    ?? getenv('MUCHO_ACCOUNT_URL')
                    ?? ''
                )
            );
        }

        /*
         * Never derive password-reset links from HTTP_HOST. The Host header is
         * client-controlled and could otherwise turn a reset request into a
         * token-leaking link on an attacker-controlled domain.
         */
        if (
            $configured !== '' &&
            preg_match(
                '~^https://[A-Za-z0-9.-]+(?::\\d+)?$~',
                $configured
            ) === 1
        ) {
            return rtrim($configured, '/');
        }

        return 'https://localhost';
    }

    private function securityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        header(
            'Content-Security-Policy: '
            . "default-src 'self'; "
            . "style-src 'self'; "
            . "script-src 'self' https://challenges.cloudflare.com; "
            . "frame-src https://challenges.cloudflare.com; "
            . "connect-src 'self' https://challenges.cloudflare.com; "
            . "base-uri 'none'; "
            . "form-action 'self'; "
            . "frame-ancestors 'none'"
        );
    }

    private function e(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES |
            ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}

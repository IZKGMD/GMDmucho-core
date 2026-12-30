<?php
declare(strict_types=1);

use MuchoCore\Admin\AdminEmailRecovery;
use MuchoCore\Admin\FirstRunSetup;
use MuchoCore\Core\Environment;
use MuchoCore\Http\ClientIp;


/** The administrator interface is English-only, including first-run recovery. */
function muchoAdminFirstRunLanguage(array $query, array $cookies): string
{
    return 'en';
}

/** First-run copy remains deterministic regardless of browser locale. */
function muchoAdminFirstRunCopy(string $language): array
{
    $english = [
        'awaiting' => 'Finish administrator setup',
        'completed' => 'Initial setup has already been completed. Use the server console to recover access.',
        'not_installed' => 'Server installation is not complete. Run the MuchoCore installer first.',
        'requires_https' => 'Administrator registration is available only over HTTPS.',
        'expired' => 'This page has expired. Refresh it and try again.',
        'rate_limited' => 'Too many attempts. Please try again later.',
        'username_invalid' => 'Username: 1–32 characters, using Latin letters, digits, _ or -.',
        'email_invalid' => 'Enter a valid email address so you can verify it and recover administrator access.',
        'password_invalid' => 'Password must contain 12–256 characters without control characters.',
        'password_mismatch' => 'Passwords do not match.',
        'secret_invalid' => 'This activation link is invalid. Generate a new owner link on the server.',
        'activation_required' => 'Open the private setup link, or finish owner setup in your VPS terminal with sudo mucho admin create.',
        'activate_wait' => 'Verifying your installation link…',
        'heading' => 'Create first administrator',
        'unavailable' => 'Setup unavailable',
        'title' => 'MuchoCore — First-time setup',
        'language' => 'Language',
        'introduction' => 'Welcome to the control panel. Choose the GDPS owner username and password. This registration page will be locked after setup.',
        'username' => 'Administrator username',
        'password' => 'New password',
        'confirm' => 'Confirm password',
        'submit' => 'Create owner account',
        'footer_prefix' => 'After setup:',
        'footer_link' => 'sign in to admin',
    ];

    return $english;
}

/**
 * First-run administrator onboarding, reached only when admin_users is empty.
 * A one-time browser activation link authorizes the session before owner creation.
 * An anonymous first visitor cannot register an owner.
 */
function muchoAdminFirstRun(PDO $db, string $rootDir, bool $https, bool $alreadyCompleted): never
{
    $language = muchoAdminFirstRunLanguage($_GET, $_COOKIE);
    $copy = muchoAdminFirstRunCopy($language);

    if (adminIsPlain()) {
        adminPlainStartOutput();
    }

    header('Cache-Control: no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: text/html; charset=utf-8');

    $escape = static fn(string $value): string => htmlspecialchars(
        $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'
    );

    $path = (string)(Environment::get(
        'MUCHO_ADMIN_BOOTSTRAP',
        $rootDir . '/storage/admin-bootstrap.php'
    ) ?? $rootDir . '/storage/admin-bootstrap.php');

    // The secret is never rendered in the browser, sent in a URL or logged.
    $config = is_readable($path) ? require $path : null;
    $hash = is_array($config) && is_string($config['password_hash'] ?? null)
        ? $config['password_hash'] : '';
    $validBootstrap = $hash !== '' && (password_get_info($hash)['algo'] ?? null) !== null;
    $hostname = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $local = in_array($hostname, ['localhost', '127.0.0.1', 'localhost:8080', 'localhost:8081'], true);
    $allowed = !$alreadyCompleted && $validBootstrap && ($https || $local);
    $authorized = $allowed && (int)($_SESSION['mucho_first_owner_authorized_until'] ?? 0) >= time();
    $notice = '';

    if ($alreadyCompleted) {
        http_response_code(423);
        $notice = $copy['completed'];
    } elseif (!$validBootstrap) {
        http_response_code(503);
        $notice = $copy['not_installed'];
    } elseif (!$https && !$local) {
        http_response_code(403);
        $notice = $copy['requires_https'];
    }

    $csrf = (string)($_SESSION['mucho_first_owner_csrf'] ?? '');
    if ($csrf === '') {
        $csrf = bin2hex(random_bytes(32));
        $_SESSION['mucho_first_owner_csrf'] = $csrf;
    }

    $error = '';
    $username = trim((string)($config['username'] ?? 'admin'));

    if ($allowed && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $providedCsrf = (string)($_POST['csrf'] ?? '');
        if (!hash_equals($csrf, $providedCsrf)) {
            http_response_code(403);
            $error = $copy['expired'];
        } else {
            $action = (string)($_POST['action'] ?? '');
            $ratePath = sys_get_temp_dir() . '/muchocore-first-owner-' .
                hash('sha256', ClientIp::resolve($_SERVER));
            $state = ['start' => time(), 'tries' => 0];
            if (is_file($ratePath)) {
                $stored = json_decode((string)@file_get_contents($ratePath), true);
                if (is_array($stored)) {
                    $state = $stored;
                }
            }
            if (time() - (int)($state['start'] ?? 0) > 900) {
                $state = ['start' => time(), 'tries' => 0];
            }

            if ($action === 'activate') {
                $setupKey = (string)($_POST['setup_key'] ?? '');
                if ((int)$state['tries'] >= 8) {
                    http_response_code(429);
                    $error = $copy['rate_limited'];
                } elseif ($setupKey === '' || !password_verify($setupKey, $hash)) {
                    $state['tries'] = (int)$state['tries'] + 1;
                    @file_put_contents($ratePath, json_encode($state), LOCK_EX);
                    $error = $copy['secret_invalid'];
                } else {
                    @unlink($ratePath);
                    session_regenerate_id(true);
                    $_SESSION['mucho_first_owner_authorized_until'] = time() + 900;
                    $_SESSION['mucho_first_owner_csrf'] = bin2hex(random_bytes(32));
                    header('Location: /admin/?lang='.$language, true, 303);
                    exit;
                }
            } elseif (!$authorized) {
                http_response_code(403);
                $error = $copy['activation_required'];
            } else {
                $username = trim((string)($_POST['username'] ?? ''));
                $email = trim((string)($_POST['email'] ?? ''));
                $password = (string)($_POST['password'] ?? '');
                $confirm = (string)($_POST['password_confirm'] ?? '');

                if (AdminEmailRecovery::normalEmail($email) === null) {
                    $error = $copy['email_invalid'];
                } elseif (!preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,31}$/D', $username)) {
                    $error = $copy['username_invalid'];
                } elseif (strlen($password) < 12 || strlen($password) > 256 ||
                          preg_match('/[\x00-\x1F\x7F]/', $password)) {
                    $error = $copy['password_invalid'];
                } elseif ($password !== $confirm) {
                    $error = $copy['password_mismatch'];
                } else {
                    $created = FirstRunSetup::createOwner($db, $username, $password);
                    if ($created !== null) {
                        try {
                            AdminEmailRecovery::ensureSchema($db);
                            AdminEmailRecovery::requestVerification(
                                $db, (int)$created['id'], $email, ClientIp::resolve($_SERVER)
                            );
                        } catch (\Throwable $mailError) {
                            error_log('[MuchoCore FirstRun] Email verification could not be queued.');
                        }
                        unset(
                            $_SESSION['mucho_first_owner_authorized_until'],
                            $_SESSION['mucho_first_owner_csrf']
                        );
                        establishAdminSession($created);
                        header('Location: /admin/', true, 303);
                        exit;
                    }

                    header('Location: /admin/', true, 303);
                    exit;
                }
            }
        }
    }

    if ($allowed && !$authorized) {
        $notice = $copy['activation_required'];
    }

    $heading = $allowed
        ? ($authorized ? $copy['heading'] : ($copy['awaiting'] ?? $copy['heading']))
        : $copy['unavailable'];
    ?>
<!doctype html>
<html lang="<?= $escape($language) ?>">
<head>
<link rel="icon" href="/assets/muchocore-favicon-v4.png" type="image/png" sizes="64x64">
<link rel="apple-touch-icon" href="/assets/muchocore-icon.png?v=3">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= $escape($copy['title']) ?></title>
<style>
:root{color-scheme:dark;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;accent-color:#a99aff}
*{box-sizing:border-box}
html{min-height:100%;background:#090c14}
body{position:relative;isolation:isolate;min-height:100vh;margin:0;padding:24px;display:grid;place-items:center;overflow-x:hidden;background:linear-gradient(125deg,#090c14 0%,#17152f 24%,#102535 49%,#211635 74%,#090c14 100%);background-size:320% 320%;animation:backgroundFlow 22s ease-in-out infinite;color:#edf2ff}
main{position:relative;width:min(480px,100%);padding:clamp(22px,6vw,32px);border:1px solid #53618b88;border-radius:22px;background:linear-gradient(145deg,#141b2bef,#101624ef 55%,#17172bef);box-shadow:0 24px 70px #0007,0 0 42px #8177ff18;animation:cardEnter .65s cubic-bezier(.2,.8,.2,1) both}
mark{display:inline-flex;align-items:center;gap:8px;min-height:32px;padding:7px 12px;border-radius:9px;background:#252d52;color:#d4dcff;font-size:11px;font-weight:850;letter-spacing:.11em;animation:badgeGlow 4s ease-in-out infinite}
h1{margin:16px 0 9px;font-size:26px;line-height:1.2;letter-spacing:-.02em}
p{color:#aebbd2;line-height:1.55;font-size:14px}
label{display:block;margin:19px 0 7px;color:#cbd6e9;font-size:13px;font-weight:650;cursor:text}
input:not([type=hidden]){display:block;width:100%;min-height:50px;margin:0;padding:12px 14px;border:1px solid #465574;border-radius:12px;background:#080d17;color:#fff;font:inherit;font-size:15px;line-height:1.35;box-shadow:inset 0 1px 3px #0005;transition:border-color .2s ease,box-shadow .2s ease,background-color .2s ease;pointer-events:auto}
input:not([type=hidden]):hover{border-color:#7885b0;background:#0b1120}
input:not([type=hidden]):focus-visible{outline:3px solid #9c91ff;outline-offset:2px;border-color:#aaa0ff;box-shadow:0 0 0 5px #8b8bff24}
button{display:block;width:100%;min-height:52px;margin-top:22px;padding:13px 16px;border:1px solid #b5aaff44;border-radius:12px;background:linear-gradient(110deg,#7468f3,#9a76ff,#6c8cff);background-size:180% 100%;color:#fff;font:inherit;font-size:15px;font-weight:750;cursor:pointer;touch-action:manipulation;box-shadow:0 8px 20px #7468f344;transition:transform .18s ease,box-shadow .18s ease,filter .18s ease,background-position .35s ease}
button:hover{transform:translateY(-2px);background-position:100% 0;box-shadow:0 12px 26px #7468f355;filter:brightness(1.08)}
button:active{transform:translateY(0) scale(.99);box-shadow:0 4px 12px #7468f344}
button:focus-visible{outline:3px solid #d5ceff;outline-offset:3px}
.alert{padding:12px 14px;border-radius:10px;background:#321b25;border:1px solid #704257;color:#ffd1da}
details{margin-top:16px;padding:0 13px 13px;border:1px solid #384663;border-radius:12px;background:#0c1320aa}
details summary{display:flex;align-items:center;min-height:48px;margin:0 -13px;padding:10px 13px;border-radius:12px;color:#dce4ff;font-size:14px;font-weight:700;cursor:pointer;touch-action:manipulation;transition:background .2s ease,color .2s ease}
details summary:hover{background:#ffffff0b;color:#fff}
details[open] summary{border-bottom:1px solid #ffffff12}
code{padding:2px 5px;border-radius:5px;background:#242a40;color:#d5ceff}
small{color:#8e9bb2;font-size:12px;line-height:1.5}
footer{margin-top:23px;padding-top:16px;border-top:1px solid #293348;color:#8490a6;font-size:12px}
a{color:#c3caff;text-decoration-thickness:1px;text-underline-offset:3px}
a:hover{color:#fff}
@keyframes backgroundFlow{0%,100%{background-position:0% 50%}50%{background-position:100% 48%}}
@keyframes cardEnter{from{opacity:0;transform:translateY(12px) scale(.985)}to{opacity:1;transform:translateY(0) scale(1)}}
@keyframes badgeGlow{0%,100%{box-shadow:0 0 0 #9c91ff00}50%{box-shadow:0 0 22px #9c91ff20}}
@media(prefers-reduced-motion:reduce){*,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;scroll-behavior:auto!important;transition-duration:.01ms!important}}
@media(max-width:520px){body{padding:16px}main{border-radius:18px}h1{font-size:24px}}
</style>
<link rel="stylesheet" href="/admin/silk.css?v=3">
</head>
<body class="mc-setup">
<div class="mc-sky" aria-hidden="true"></div>
<main>
<div class="mc-landscape" aria-hidden="true"></div>
<mark><img class="mc-brand-mark" src="/assets/muchocore-icon.png?v=3" alt="" width="32" height="32" decoding="async"><span>MUCHOCORE / FIRST RUN</span></mark>
<h1><?= $escape($heading) ?></h1>
<input type="hidden" id="mucho-first-run-csrf" name="csrf" value="<?= $escape($csrf) ?>">
<?php if ($notice !== ''): ?>
<p class="alert" role="alert"><?= $escape($notice) ?></p>
<?php if ($error !== ''): ?><p class="alert" role="alert"><?= $escape($error) ?></p><?php endif; ?>
<?php if ($allowed && !$authorized): ?>
<details style="margin-top:16px">
<summary>Activate with the private link key</summary>
<p>Copy the text after <code>#setup=</code> from your private setup link and paste it here.</p>
<form method="post" action="/admin/?lang=<?= $escape($language) ?>" autocomplete="off">
<input type="hidden" name="action" value="activate">
<input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
<label for="setup_key">Private setup key</label>
<input id="setup_key" name="setup_key" type="password" minlength="10" maxlength="512" required>
<button type="submit">Activate setup link</button>
</form>
</details>
<?php endif; ?>
<?php else: ?>
<p><?= $escape($copy['introduction']) ?></p>
<?php if ($error !== ''): ?><p class="alert" role="alert"><?= $escape($error) ?></p><?php endif; ?>
<form method="post" action="/admin/?lang=<?= $escape($language) ?>" autocomplete="off">
<input type="hidden" name="csrf" value="<?= $escape($csrf) ?>">
<label for="email">Email address</label>
<input id="email" name="email" type="email" maxlength="254" value="<?= $escape($email ?? (string)($_POST['email'] ?? '')) ?>" autocomplete="email" inputmode="email" required>
<label for="username"><?= $escape($copy['username']) ?></label>
<input id="username" name="username" maxlength="32" pattern="[A-Za-z_][A-Za-z0-9_-]{0,31}" value="<?= $escape($username) ?>" autocomplete="username" required>
<label for="password"><?= $escape($copy['password']) ?></label>
<input id="password" name="password" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
<label for="password_confirm"><?= $escape($copy['confirm']) ?></label>
<input id="password_confirm" name="password_confirm" type="password" minlength="12" maxlength="256" autocomplete="new-password" required>
<button type="submit"><?= $escape($copy['submit']) ?></button>
</form>
<?php endif; ?>
<footer><?= $escape($copy['footer_prefix']) ?> <a href="/admin/"><?= $escape($copy['footer_link']) ?></a> · MuchoCore</footer>
</main>
<script>
(function () {
    const params = new URLSearchParams(window.location.hash.slice(1));
    const secret = params.get('setup');
    if (secret === null) return;
    window.history.replaceState(null, '', window.location.pathname + window.location.search);
    if (secret.length < 10 || secret.length > 512) return;

    const form = document.createElement('form');
    form.method = 'post';
    form.action = window.location.pathname + window.location.search;
    const values = {
        action: 'activate',
        csrf: document.getElementById('mucho-first-run-csrf').value,
        setup_key: secret
    };
    for (const [name, value] of Object.entries(values)) {
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.appendChild(input);
    }
    document.body.appendChild(form);
    form.submit();
})();
</script>
</body>
</html>
<?php
    exit;
}

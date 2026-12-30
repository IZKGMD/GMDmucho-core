<?php

declare(strict_types=1);

use MuchoCore\Admin\AdminFileRecovery;

require_once __DIR__ . '/admin-file-recovery.php';

/** The two panel entry points supply their own session, 2FA and throttling. */
function muchoAdminFileRecoveryPage(
    PDO $db, bool $shared, int $adminId, bool $https, string $csrf,
    string $entry, string $asset, callable $allow, callable $checkFactor
) {
    $mode = $_GET['file_recovery'] ?? '';
    if (!$https || !in_array($mode, ['setup', 'reset'], true)) {
        http_response_code(403);
        exit('Open the recovery page over HTTPS.');
    }
    $setup = $mode === 'setup';
    if ($setup && $adminId < 1) {
        header('Location: ' . $entry, true, 303);
        exit;
    }

    $nonce = base64_encode(random_bytes(18));
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'nonce-$nonce'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 8192
            || !is_string($_POST['csrf'] ?? null) || !hash_equals($csrf, $_POST['csrf'])) {
            http_response_code(403);
            exit('{"ok":false}');
        }
        $post = static function (string $field): string {
            return is_string($_POST[$field] ?? null) ? $_POST[$field] : '';
        };
        $service = new AdminFileRecovery($db, $shared);
        $ok = false;
        try {
            if ($allow($mode, $adminId)) {
                if ($setup) {
                    $hash = $post('token_hash');
                    $password = $post('current_password');
                    if (AdminFileRecovery::validHash($hash) && $password !== '' && strlen($password) <= 72
                        && $checkFactor($adminId, $password, $post('otp'))) {
                        // Shared hosting installs this table on its first authenticated issuance.
                        if ($shared && !tableExists($db, 'admin_file_recovery')) {
                            $db->exec("CREATE TABLE IF NOT EXISTS admin_file_recovery (
                                runtime VARCHAR(8) NOT NULL,
                                admin_id BIGINT UNSIGNED NOT NULL,
                                token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                                PRIMARY KEY (runtime, admin_id),
                                UNIQUE KEY uq_admin_file_recovery_token (runtime, token_hash)
                            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                        }
                        $ok = $service->issue($adminId, $password, $hash);
                    }
                } else {
                    $ok = $service->reset($post('secret'), $post('password'), $post('confirmation'));
                    if ($ok) {
                        $_SESSION = [];
                        session_regenerate_id(true);
                    }
                }
            }
        } catch (Throwable $error) {
            error_log('[MuchoCore Admin] Recovery file request failed.');
        }
        if (!$ok) {
            http_response_code(400);
        }
        echo $ok ? '{"ok":true}' : '{"ok":false}';
        exit;
    }

    header('Content-Type: text/html; charset=utf-8');
    $title = $setup ? 'Create a recovery file' : 'Recover with a file';
    $action = $entry . '?file_recovery=' . $mode;
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?= h($title) ?> · MuchoCore</title>
<style nonce="<?= h($nonce) ?>">
body{margin:0;padding:24px;background:#10151d;color:#edf2f8;font:16px/1.5 system-ui,sans-serif}
main{max-width:30rem;margin:5vh auto;padding:24px;border:1px solid #46556a;background:#1b2432}
h1{margin-top:0;font-size:1.55rem}label{display:block;margin-top:14px}input{box-sizing:border-box;width:100%;padding:9px;font:inherit}
button{margin-top:18px;padding:9px 14px;font:inherit}a{color:#a9d0ff}button:disabled{opacity:.6}
body{background:radial-gradient(ellipse at 75% 15%,#423080,transparent 58%),radial-gradient(ellipse at 10% 90%,#153a52,transparent 55%),#0b0c18;min-height:100vh;box-sizing:border-box}
main{background:#17182b;border:1px solid #494566;border-radius:22px;box-shadow:0 24px 80px #08071866}
main:before{content:"MuchoCore";display:block;color:#b7a4ff;letter-spacing:.14em;text-transform:uppercase;font-size:12px;font-weight:700;margin-bottom:12px}
h1{letter-spacing:-.04em}p{color:#c8c8dd}
input{background:#101223;color:#f3f5ff;border:1px solid #494566;padding:11px 14px;border-radius:12px}
button{background:linear-gradient(110deg,#b99eff,#96caff,#7beedb);font-weight:700;border:0;border-radius:12px;color:#151531;cursor:pointer}
:focus-visible{outline:2px solid #b7a4ff;outline-offset:3px}
@media(prefers-reduced-motion:no-preference){main{animation:appear .38s ease-out} @keyframes appear{from{transform:translateY(12px);opacity:.2}}}
</style>
<script src="<?= h($asset) ?>" defer></script>
</head>
<body><main>
<h1><?= h($title) ?></h1>
<?php if ($setup): ?>
<p>Choose a separate passphrase. The browser encrypts the file on this device. Creating a new file invalidates the previous one.</p>
<?php else: ?>
<p>Choose your MuchoCore recovery file and its passphrase, then set a new password. Your two-factor authentication stays active.</p>
<?php if ($shared): ?><p>For a linked GD account, the game password changes too.</p><?php endif; ?>
<?php endif; ?>
<form id="admin-file-recovery" data-mode="<?= h($mode) ?>" action="<?= h($action) ?>" method="post">
<input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<?php if ($setup): ?>
<label>Current administrator password <input type="password" name="current_password" autocomplete="current-password" required></label>
<label>Authenticator or 2FA recovery code, if enabled <input name="otp" autocomplete="one-time-code" maxlength="64"></label>
<?php else: ?>
<label>Recovery file <input type="file" id="recovery-file" accept=".key" required></label>
<label>New password <input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<label>Confirm new password <input type="password" name="confirmation" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<?php endif; ?>
<label>File passphrase <input type="password" id="file-passphrase" autocomplete="<?= $setup ? 'new-password' : 'off' ?>" maxlength="256" required></label>
<?php if ($setup): ?>
<label>Confirm file passphrase <input type="password" id="file-confirmation" autocomplete="new-password" maxlength="256" required></label>
<?php endif; ?>
<button type="submit" disabled><?= $setup ? 'Create and download' : 'Reset password' ?></button>
</form>
<p id="recovery-status" role="status"></p>
<p><a id="recovery-download" hidden download="muchocore-recovery.key">Download the recovery file again</a></p>
<p><a href="<?= h($entry . ($setup ? '?page=admins' : '')) ?>"><?= $setup ? 'Return to administrator settings' : 'Return to sign in' ?></a></p>
<noscript><p>Enable JavaScript to encrypt or read the recovery file on this device.</p></noscript>
</main></body></html>
    <?php
    exit;
}

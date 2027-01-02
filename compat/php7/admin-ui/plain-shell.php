<?php declare(strict_types=1); ?>
<!doctype html>
<html lang="en">
<head>
<link rel="icon" href="/assets/muchocore-favicon-v4.png" type="image/png" sizes="64x64">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=h($pages[$page])?> — <?=h($branding['server_name'])?> Plain Admin</title>
<script src="/admin/admin-simple.js?v=4" defer></script>
<?php if ($page==='admins'): ?><script src="/admin/assets/qrcode.min.js?v=20260925" id="muchoQrRenderer"></script><?php endif ?>
</head>
<body>
<header>
<?php adminBrand($branding['server_name']); ?>
<p><?=h(admin()['username'])?> (<?=h(admin()['role'])?>)</p>
<?php adminInterfaceSwitch($_GET); ?>
<p><a href="#main">Skip to content</a></p>
<?php require __DIR__.'/navigation.php'; ?>
<?php if (canAdminPage('players') || canAdminPage('levels')): ?>
<form method="get" role="search" action="/admin/plain/">
    <p>
        <label for="plain-search">Quick search</label>
        <input id="plain-search" type="search" name="q" placeholder="Name or ID" required>
        <?php foreach (['players','levels'] as $target): ?>
            <?php if (canAdminPage($target)): ?>
                <button name="page" value="<?=h($target)?>"><?=h($pages[$target])?></button>
            <?php endif; ?>
        <?php endforeach; ?>
    </p>
</form>
<?php endif; ?>
<hr>
</header>
<main id="main">
<h1><?=h($pages[$page])?></h1>
<?php if($flash): ?><p role="status"><?=h($flash['text'])?></p><?php endif ?>

<?php
declare(strict_types=1);

require_once __DIR__.'/AdminUi.php';

$primary=adminPrimaryPages();
$extra=array_values(array_filter(
    array_diff(array_keys($pages),$primary),
    'canAdminPage'
));
$menuIcon=static function(string $key): string {
    if (adminIsPlain()) return '';
    $paths = [
        'dashboard' => 'M3 3h7v10H3z M14 3h7v6h-7z M3 17h7v4H3z M14 13h7v8h-7z',
        'players' => 'M15 21v-2a6 5 0 0 0-12 0v2 M13 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0 M17 4q6 3 0 6 M18 14q4 1 4 6',
        'levels' => 'M2 7l10-5 10 5-10 5z M2 12l10 5 10-5 M2 17l10 5 10-5',
        'news' => 'M4 4h13v15q0 2 2 2H5q-2 0-2-2V4z M17 9h4v10q0 2-2 2 M7 9h6 M7 13h6 M7 17h3',
        'rating' => 'M12 2l3 7 7 .5-5.3 5 1.5 7-6.2-3.8-6.2 3.8 1.5-7L2 9.5 9 9z',
        'songs' => 'M9 17V5l12-3v14 M9 17a3.5 3 0 1 1-7 0 3.5 3 0 1 1 7 0 M21 16a3.5 3 0 1 1-7 0 3.5 3 0 1 1 7 0',
        'admins' => 'M12 2l9 4v6q-1 6-9 10-8-4-9-10V6z M9 12l2 2 5-5',
        'settings' => 'M3 6h5m5 0h8M3 18h10m5 0h3M8 3h5v6H8zM13 15h5v6h-5z',
        'plugins' => 'M3 3h7v7H3z M14 14h7v7h-7z M3 14h7v7H3z M17.5 3v7M14 6.5h7',
        'database' => 'M3 6a9 4 0 1 0 18 0 9 4 0 1 0-18 0v12a9 4 0 0 0 18 0V6M3 12a9 4 0 0 0 18 0',
        'clients' => 'M3 3h18v13H3zM12 16v5m-5 0h10',
        'analytics' => 'M4 21V12M10 21V4M16 21V9M22 21V2',
        'monitoring' => 'M2 12h5l3-9 4 18 3-9h5',
        'messages' => 'M3 4h18v16H3zM3 5l9 8 9-8',
        'comments' => 'M3 3h18v15H9l-6 4zM7 8h10M7 13h7',
        'backups' => 'M3 10a9 9 0 1 1 1 7 M3 4v6h6M12 7v6l4 2',
        'system' => 'M3 3h18v7H3zM3 14h18v7H3zM7 6.5h1M7 17.5h1',
        'audit' => 'M10 3H4v18h16V3h-6M9 2h6v4H9zM8 11h8M8 16h6',
        'logout' => 'M10 3H4v18h6M9 12h13m-5-5 5 5-5 5',
        'tools' => 'M5 5h14v14H5z M9 12h6M12 9v6',
        'moderation' => 'M12 2l9 4v6q-1 6-9 10-8-4-9-10V6z M9 12l2 2 5-5',
        'roles' => 'M12 2l9 4v6q-1 6-9 10-8-4-9-10V6z M9 12l2 2 5-5',
        'clans' => 'M15 21v-2a6 5 0 0 0-12 0v2 M13 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0 M17 4q6 3 0 6 M18 14q4 1 4 6',
        'social' => 'M3 3h18v15H9l-6 4zM7 8h10M7 13h7',
        'dbbackups' => 'M3 6a9 4 0 1 0 18 0 9 4 0 1 0-18 0v12a9 4 0 0 0 18 0V6M3 12a9 4 0 0 0 18 0',
        'clientpatcher' => 'M3 3h18v13H3zM12 16v5m-5 0h10',
        'release' => 'M3 10a9 9 0 1 1 1 7 M3 4v6h6M12 7v6l4 2',
        'contentpacks' => 'M2 7l10-5 10 5-10 5z M2 12l10 5 10-5 M2 17l10 5 10-5',
        'intelligence' => 'M4 21V12M10 21V4M16 21V9M22 21V2',
        'advanced' => 'M3 6h5m5 0h8M3 18h10m5 0h3M8 3h5v6H8zM13 15h5v6h-5z',
        'migration' => 'M3 6a9 4 0 1 0 18 0 9 4 0 1 0-18 0v12a9 4 0 0 0 18 0V6M3 12a9 4 0 0 0 18 0',
        'endpoints' => 'M2 12h5l3-9 4 18 3-9h5',
        'muchoprofiles' => 'M15 21v-2a6 5 0 0 0-12 0v2 M13 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0 M17 4q6 3 0 6 M18 14q4 1 4 6',
    ];
    return '<svg class="gd-icon mc-line-icon" viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="'.($paths[$key] ?? $paths['tools']).'"/></svg>';
};
$navLink=static function(string $key) use ($page,$pages,$menuIcon): void {
    if (!canAdminPage($key)) return;
    echo '<li><a href="/admin/?page='.h($key).'" title="'.h($pages[$key]).'" aria-current="'.($page===$key?'page':'false').'" class="'.($page===$key?'on':'').'">';
    echo $menuIcon($key).'<span>'.h($pages[$key]).'</span></a></li>';
};

// Never display inaccessible pages or even the heading of an empty group.
// Keep future pages reachable under Other tools without editing this file.
$groups=[];
$listed=[];
foreach (adminExtraGroups() as $label=>$keys) {
    $visible=array_values(array_intersect($keys,$extra));
    if (!$visible) continue;
    $groups[$label]=$visible;
    array_push($listed,...$visible);
}
$other=array_values(array_diff($extra,$listed));
if ($other) $groups['Other tools']=$other;
?>
<nav class="admin-nav" aria-label="Main">
<?php if(!adminIsPlain()): ?><span class="mc-nav-caption">Workspace</span><?php endif; ?>
<?php if (adminIsPlain()): ?>
<p>
<?php $first = true; ?>
<?php foreach ($primary as $key): ?>
    <?php if (!canAdminPage($key)) continue; ?>
    <?php if (!$first): ?> · <?php endif; ?>
    <?php if ($page === $key): ?>
        <strong aria-current="page"><?=h($pages[$key])?></strong>
    <?php else: ?>
        <a href="/admin/?page=<?=h($key)?>"><?=h($pages[$key])?></a>
    <?php endif; ?>
    <?php $first = false; ?>
<?php endforeach; ?>
    <?= $first ? '' : ' · ' ?><a href="/admin/?logout=1">Logout</a>
</p>
<?php else: ?>
<ul><?php foreach($primary as $key) $navLink($key); ?></ul>
<?php endif; ?>
<?php if($groups): ?>
<details class="admin-nav-extra" <?=in_array($page,$extra,true)?'open':''?>>
<summary>More tools</summary>
<?php foreach ($groups as $label=>$keys): ?>
<details class="admin-nav-group" <?=in_array($page,$keys,true)?'open':''?>>
<summary><?=h($label)?> <span class="admin-nav-group-count" aria-hidden="true"><?=count($keys)?></span></summary>
<ul><?php foreach($keys as $key) $navLink($key); ?></ul>
</details>
<?php endforeach ?>
</details>
<?php endif ?>
<?php if (!adminIsPlain()): ?>
<a class="logout" href="/admin/?logout=1"><?=$menuIcon('logout')?><span>Logout</span></a>
<?php endif; ?>
</nav>

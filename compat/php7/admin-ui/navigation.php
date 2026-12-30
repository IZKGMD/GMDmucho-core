<?php
declare(strict_types=1);

require_once __DIR__.'/bridge.php';

$navLink=static function(string $key) use ($page,$pages) {
    if (!canAdminPage($key)) return;
    $icon=in_array($key,['dashboard','players','levels','rating','songs','news','settings','plugins','admins'],true) ? $key : 'plugins';
    if ($key==='clients' || $key==='clientpatcher') $icon='downloads';
    echo '<li><a href="'.h(adminInterfaceUrl(adminIsPlain(),['page'=>$key])).'" title="'.h($pages[$key]).'" aria-current="'.($page===$key?'page':'false').'" class="'.($page===$key?'on':'').'">';
    echo (adminIsPlain()?'':adminGdIcon($icon)).'<span>'.h($pages[$key]).'</span></a></li>';
};

$groups=[];
$listed=[];
foreach (adminNavigationGroups() as $label=>$keys) {
    $visible=array_values(array_filter(array_intersect($keys,array_keys($pages)), 'canAdminPage'));
    if (!$visible) continue;
    $groups[$label]=$visible;
    array_push($listed,...$visible);
}
$other=array_values(array_filter(array_diff(array_keys($pages),$listed),'canAdminPage'));
if ($other) $groups['Other tools']=$other;
?>
<nav class="admin-nav mc-section-nav" aria-label="Main">
<?php if (!adminIsPlain()): ?>
<div class="mc-nav-filter" hidden>
    <input type="search" aria-label="Find an admin tool" placeholder="Find a tool" autocomplete="off" data-admin-nav-filter>
    <p data-admin-nav-empty hidden role="status">No matching tools</p>
</div>
<?php endif; ?>
<?php foreach ($groups as $label=>$keys): ?>
<section class="mc-nav-section" aria-label="<?=h($label)?>">
    <h2 class="mc-nav-heading"><?=h($label)?></h2>
    <ul><?php foreach($keys as $key) $navLink($key); ?></ul>
</section>
<?php endforeach; ?>
<a class="logout" href="/admin/?logout=1"><?=adminIsPlain()?'':adminGdIcon('admins')?><span>Logout</span></a>
</nav>

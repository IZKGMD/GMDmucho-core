<body class="mc-admin" data-page="<?=h($page)?>" style='--brand-initial:"<?=h($brandInitial)?>";'>

<div class="mc-sky" aria-hidden="true"></div>
<a class="mc-skip" href="#main">Skip to content</a>

<div class="mobile-overlay" id="mobileOverlay"></div>

<div class="shell">

<aside id="adminNavigation" aria-label="Admin navigation">

<div class="brandrow">
<?php adminBrand($branding['server_name']); ?>
<button
 type="button"
 class="sidebar-toggle"
 id="sidebarToggle"
 aria-expanded="true"
 aria-controls="adminNavigation"
 title="Collapse menu"
>☰</button>
</div>

<section class="mc-instance" aria-label="Active server">
  <span>ACTIVE INSTANCE</span>
  <strong><?=h($branding['server_name'])?></strong>
  <a href="/dashboard" target="_blank" rel="noopener noreferrer">Player portal <span aria-hidden="true">↗</span></a>
</section>

<?php require __DIR__.'/navigation.php'; ?>
</aside>

<main id="main" tabindex="-1">

<div class="head">

<button
 type="button"
 class="mobile-menu-btn"
 id="mobileMenuButton"
 aria-label="Open menu"
 aria-expanded="false"
 aria-controls="adminNavigation"
>☰</button>

<?php
$adminPageDescriptions = [
 'dashboard'=>'Server activity and moderation at a glance',
 'players'=>'Search accounts and manage player profiles',
 'levels'=>'Review level metadata and publication status',
 'moderation'=>'Review pending requests and reported content',
 'rating'=>'Classify and publish level ratings',
 'songs'=>'Review, upload and manage community music',
 'news'=>'Publish and maintain in-game announcements',
 'plugins'=>'Installed extensions and plugin diagnostics',
 'settings'=>'Server configuration and branding',
 'system'=>'Infrastructure, status and maintenance',
 'backups'=>'Create and review server backups',
 'dbbackups'=>'Database snapshots and restoration',
 'admins'=>'Administrator access and account recovery',
 'roles'=>'Administrator permissions and roles',
 'audit'=>'Review privileged actions',
 'analytics'=>'Explore server activity and trends',
 'advanced'=>'Advanced server tools',
 'monitoring'=>'Service monitoring and diagnostics',
 'database'=>'Inspect database records',
 'endpoints'=>'API endpoints and protocol checks',
 'social'=>'Manage social features and relationships',
 'messages'=>'Inspect messages and reports',
 'comments'=>'Moderate comments',
 'clans'=>'Manage player clans',
 'contentpacks'=>'Manage downloadable content',
 'muchoprofiles'=>'Manage extended player profiles',
 'migration'=>'Migration and import tools',
 'intelligence'=>'Server insights and diagnostics',
 'release'=>'Release and update information',
 'clientpatcher'=>'Patch a game client for your server',
 'clients'=>'Manage client downloads',
];
?>
<div class="head-title">
<span class="mc-section-caption">MUCHOCORE ADMIN</span>
<h1><?=h($pages[$page])?></h1>
<small class="mc-page-description"><?=h($adminPageDescriptions[$page] ?? 'Manage this server workspace')?></small>
</div>

<?php if (canAdminPage('players') || canAdminPage('levels')): ?>
<form class="global-search" method="get" id="globalSearch">
<select name="page" aria-label="Search type">
<?php foreach (['players'=>'Players','levels'=>'Levels'] as $searchPage=>$searchLabel): ?>
<?php if (canAdminPage($searchPage)): ?><option value="<?=h($searchPage)?>" <?=$page===$searchPage?'selected':''?>><?=h($searchLabel)?></option><?php endif; ?>
<?php endforeach; ?>
</select>

<input
 id="globalSearchInput"
 name="q"
 value="<?=h(adminListState($_GET)['q'])?>"
 placeholder="Quick search…"
 autocomplete="off"
>

<button type="submit">Search</button>
</form>
<?php endif; ?>


<div class="mc-header-actions">

<details class="mc-view-menu"><summary aria-label="Interface options">View <span aria-hidden="true">⌄</span></summary><div class="mc-view-popover"><?php adminInterfaceSwitch($_GET); ?><button type="button" class="mc-tour-replay" data-admin-tour-replay hidden>Replay introduction</button></div></details>
<button type="button" class="command-launcher" id="commandLauncher" aria-haspopup="dialog" aria-label="Quick navigation" title="Quick navigation (Ctrl+K)"><svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="3" y="3" width="5" height="5" rx="1"/><rect x="12" y="3" width="5" height="5" rx="1"/><rect x="3" y="12" width="5" height="5" rx="1"/><rect x="12" y="12" width="5" height="5" rx="1"/></svg><span class="sr-only">Quick navigation</span><kbd>Ctrl K</kbd></button>
<div class="mc-theme-slot"></div>
<div class="user-pill">
<div class="avatar">
<?=h(strtoupper(substr(admin()['username'],0,1)))?>
</div>

<div class="user-text">
<b><?=h(admin()['username'])?></b><br>
<small><?=h(admin()['role'])?></small>
</div>
</div>
</div>

</div>

<?php if($flash): ?>
<div class="flash <?=h($flash['type'])?>" role="<?=in_array($flash['type'],['err','error'],true)?'alert':'status'?>">
<?=h($flash['text'])?>
</div>
<?php endif ?>

<?php
declare(strict_types=1);

/** Shared identity and navigation for styled and CSS-free administration. */
function adminBrand(string $name): void
{
    // Inline semantic wrappers also align the mark and server name in the
    // intentionally CSS-free admin interface; styled mode uses flex layout.
    echo '<span class="admin-brand"><span class="admin-brand-mark">';
    echo '<img class="admin-brand-icon mc-brand-mark" src="/assets/muchocore-icon.png?v=3" width="48" height="48" alt="MuchoCore" decoding="async">';
    echo '</span><span class="admin-brand-copy"><strong class="mucho-brand-name">'.h($name).'</strong><br><small>GDPS Administration</small></span></span>';
}

function adminPrimaryPages(): array
{
    return ['dashboard','players','levels','rating','clans','songs','news','clients','settings'];
}

/** Group secondary tools by actual operator workflow, not database order.
 * Used by both styled and CSS-free administration.
 *
 * @return array<string, list<string>>
 */
function adminExtraGroups(): array
{
    return [
        'Community' => ['muchoprofiles', 'comments', 'messages', 'social'],
        'Content & moderation' => ['contentpacks', 'moderation', 'demonlist'],
        'Clients & extensions' => ['clientfeatures', 'clientpatcher', 'plugins', 'updates'],
        'Operations & security' => [
            'analytics', 'monitoring', 'intelligence', 'securitycenter',
            'dbbackups', 'migration', 'advanced', 'database', 'endpoints',
            'backups', 'system',
        ],
        'Administration' => ['admins', 'roles', 'audit'],
    ];
}

function adminNavigationGroups(): array
{
    return [
        'Overview' => ['dashboard', 'analytics'],
        'Players & community' => ['players', 'clans', 'muchoprofiles', 'universe', 'comments', 'messages', 'social'],
        'Levels & moderation' => ['levels', 'rating', 'moderation', 'demonlist', 'contentpacks', 'news'],
        'Audio' => ['songs'],
        'Clients & extensions' => ['clients', 'clientpatcher', 'clientfeatures', 'plugins', 'updates'],
        'Server & security' => ['settings', 'system', 'securitycenter', 'monitoring', 'intelligence', 'advanced', 'endpoints'],
        'Data & backups' => ['database', 'dbbackups', 'backups', 'migration'],
        'Administration' => ['admins', 'roles', 'audit'],
    ];
}

function adminInterfaceUrl(bool $plain, array $query): string
{
    $safe=[];
    foreach (['page','q','filter','p','id','table','table_q','tab','edit'] as $key) {
        if (isset($query[$key]) && is_scalar($query[$key])) $safe[$key]=(string)$query[$key];
    }
    return ($plain?'/admin/plain/':'/admin/').($safe?'?'.http_build_query($safe):'');
}

function adminInterfaceSwitch(array $query=[]): void
{
    echo '<nav class="admin-interface-switch" aria-label="Admin interface"><span>Interface: </span>';
    foreach ([false=>'Styled admin',true=>'Plain admin (no CSS)'] as $plain=>$label) {
        echo '<a href="'.h(adminInterfaceUrl((bool)$plain,$query)).'"'.(!$plain?' data-styled-admin':'').
            (adminIsPlain()===(bool)$plain?' aria-current="true"':'').'>'.h($label).'</a>';
        if (!$plain) echo '<span class="admin-interface-separator" aria-hidden="true"> · </span>';
    }
    echo '</nav>';
}

function adminFooter(array $branding): void
{
    echo '<footer class="admin-footer"><p>'.h($branding['server_name']);
    if (!empty($branding['server_by_name']) && !empty($branding['social_url'])) {
        echo ' · Server by <a href="'.h($branding['social_url']).'" target="_blank" rel="noopener noreferrer">'.h($branding['server_by_name']).'</a>';
    }
    echo '</p><p>MuchoCore &amp; MuchoProtect · Original project © '.date('Y').' IZK · <a href="/legal/terms/#en">Terms of Use</a> · <a href="https://github.com/IZKGMD/GMDmucho-core" target="_blank" rel="noopener noreferrer">GitHub</a></p></footer>';
}

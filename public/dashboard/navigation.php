<?php
declare(strict_types=1);

function playerNavigation(string $active): string
{
    $links = [
        'discover' => ['/dashboard', 'Discover'],
        'players' => ['/dashboard#players', 'Players'],
        'clans' => ['/dashboard/clans.php', 'Clans'],
        'demonlist' => ['/demonlist.php', 'Demonlist'],
        'music' => ['/dashboard#music', 'Music'],
        'downloads' => ['/clients.php', 'Downloads'],
    ];
    $html = '<nav class="mc-player-navigation" aria-label="Player portal">';
    foreach ($links as $key => $link) {
        list($url, $label) = $link;
        $html .= '<a href="' . $url . '" data-portal-section="' . $key . '"' .
            ($active === $key ? ' aria-current="page"' : '') . '>' . $label . '</a>';
    }
    return $html . '</nav>';
}

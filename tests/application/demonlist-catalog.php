<?php
declare(strict_types=1);

require dirname(__DIR__,2) . '/src/Demonlist/DemonlistService.php';
require dirname(__DIR__,2) . '/src/Demonlist/DemonlistCatalog.php';

use MuchoCore\Demonlist\DemonlistCatalog;
use MuchoCore\Demonlist\DemonlistService;

foreach ([1=>['main',150],75=>['main',76],76=>['extended',75],150=>['extended',1],151=>['legacy',0],500=>['legacy',0]] as $rank=>$expected) {
    if ([DemonlistCatalog::category($rank),DemonlistCatalog::points($rank)] !== $expected) {
        throw new RuntimeException('Unexpected score or category at rank ' . $rank);
    }
}
foreach (['https://youtu.be/AbCdEf12345'=>'AbCdEf12345','https://youtube.com/watch?v=AbCdEf12345'=>'AbCdEf12345','https://youtube.com.example.org/watch?v=AbCdEf12345'=>null,'http://youtu.be/AbCdEf12345'=>null] as $url=>$expected) {
    if (DemonlistService::videoId($url) !== $expected) {
        throw new RuntimeException('Unexpected proof validation result.');
    }
}
try {
    DemonlistCatalog::category(0);
    throw new RuntimeException('Invalid position was accepted.');
} catch (InvalidArgumentException $expected) {
}
echo "Demonlist catalog checks passed\n";

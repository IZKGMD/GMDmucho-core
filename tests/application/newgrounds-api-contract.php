<?php
declare(strict_types=1);
require __DIR__.'/../../src/Music/NewgroundsSource.php';
require __DIR__.'/../../src/Music/NewgroundsApi.php';
use MuchoCore\Music\NewgroundsApi;
function check(bool $ok,string $label):void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$calls=0;
$api=new NewgroundsApi(static function(int $id) use (&$calls):array {
    ++$calls;
    if($id===42)return [200,['version'=>1,'track'=>['id'=>7,'title'=>'Synthetic fixture','artist'=>'Test','source'=>['provider'=>'newgrounds','id'=>42]]]];
    if($id===43)return [200,['version'=>1,'track'=>['id'=>8,'source'=>null]]];
    return [404,['error'=>'track_unavailable']];
});
check($api->handle('health',[])[0]===200,'health');
foreach(['0','-1','2147483648','https://example.com/audio/listen/42',['42']] as $bad)
    check($api->handle('resolve',['id'=>$bad])[0]===400,'invalid id');
check($calls===0,'no provider call for invalid input or health');
[$status,$body]=$api->handle('resolve',['id'=>'42']);
check($status===200&&$body['track']['id']===7&&$body['track']['source']['id']===42,'NG and local IDs independent');
check($api->handle('resolve',['id'=>'https://www.newgrounds.com/audio/listen/42'])[0]===200,'canonical URL');
check($api->handle('resolve',['id'=>'43'])[0]===503,'reject wrong source');
check($api->handle('resolve',['id'=>'44'])[1]['reason']==='not_in_approved_catalog','missing track');
check($api->handle('unknown',[])[0]===404,'unknown operation');

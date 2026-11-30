<?php
declare(strict_types=1);
require __DIR__.'/../../src/Music/NewgroundsSource.php';
require __DIR__.'/../../src/Music/NewgroundsApi.php';
require __DIR__.'/../../src/Music/NewgroundsProvider.php';
use MuchoCore\Music\NewgroundsApi;
use MuchoCore\Music\NewgroundsProvider;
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

$provider=new NewgroundsProvider(static fn(int $id):array=>[200,['id'=>$id,'title'=>'Synthetic metadata','artist'=>'Fixture','metadata_allowed'=>true]]);
$external=new NewgroundsApi(static fn(int $id):array=>[404,[]],$provider);
check($external->handle('health',[])[1]['external_provider']==='configured','provider configured');
check($external->handle('metadata',['id'=>'42'])[1]['metadata']['playable']===false,'external metadata not playable');
check($external->handle('resolve',['id'=>'42'])[1]['reason']==='metadata_only','no false playable response');
$denied=new NewgroundsProvider(static fn(int $id):array=>[403,null]);
check($denied->lookup(42)[1]['reason']==='provider_denied','upstream denied');
$wrong=new NewgroundsProvider(static fn(int $id):array=>[200,['id'=>43,'title'=>'Wrong','artist'=>'Fixture','metadata_allowed'=>true]]);
check($wrong->lookup(42)[0]===503,'wrong upstream ID rejected');
$unlicensed=new NewgroundsProvider(static fn(int $id):array=>[200,['id'=>$id,'title'=>'Fixture','artist'=>'Fixture']]);
check($unlicensed->lookup(42)[0]===503,'metadata permission required');

require __DIR__.'/../../src/Music/NewgroundsMetadataIndex.php';
$index=new \MuchoCore\Music\NewgroundsMetadataIndex(__DIR__.'/../../resources/newgrounds');
$indexed=new NewgroundsApi(static fn(int $id):array=>[404,[]],null,$index);
[$code,$response]=$indexed->handle('metadata',['id'=>'576668']);
check($code===200&&$response['metadata']['id']===576668&&$response['metadata']['title']==='The Art of Silence'&&$response['metadata']['artist']==='wr1t3r','verified real public metadata');
check($indexed->handle('resolve',['id'=>'576668'])[1]['reason']==='metadata_only','real metadata is not an approved audio file');
check($indexed->handle('metadata',['id'=>'2147483647'])[0]===404,'unknown ID not fabricated');

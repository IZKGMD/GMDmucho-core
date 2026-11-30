<?php
declare(strict_types=1);
require __DIR__.'/../src/AudioPortal.php';
require __DIR__.'/../src/DirectApi.php';
use Mucho\NewgroundsDirect\{AudioPortal,DirectApi};
function check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException($name);echo "PASS $name\n";}
$id=42;
$html='<html><head><link rel="canonical" href="https://www.newgrounds.com/audio/listen/42"><meta property="og:title" content="A {song}"></head><body>'
 .'<script>var unrelated={"params":{"name":"Other","artist":"Other"}};var player={"params":{"artist":"Test%20Artist","name":"A%20%7Bsong%7D","id":42,"nested":{"note":"brace } and quote \" in string"},"filename":"https://example.test/hidden.mp3"}};</script></body></html>';
$track=AudioPortal::parse($id,$html);
check($track!==null&&$track['title']==='A {song}'&&$track['artist']==='Test Artist','nested JSON and encoded strings');
check($track['playable']===false&&!$track['public_download_link_present']&&!isset($track['url']),'player metadata does not authorize game download');
check(AudioPortal::parse(43,$html)===null,'page identity enforced');
check(AudioPortal::parse(42,str_replace('"id":42','"id":43',$html))===null,'embedded ID enforced');
check(AudioPortal::parse(42,str_replace('</body>','<a href="/audio/download/42">Download</a></body>',$html))['public_download_link_present'],'explicit public action detected');
check(!AudioPortal::parse(42,str_replace('</body>','<a hidden href="/audio/download/42">Download</a></body>',$html))['public_download_link_present'],'hidden download action ignored');
check(AudioPortal::id('https://www.newgrounds.com/audio/listen/42')===42,'canonical URL accepted');
foreach(['0','-1','2147483648','https://example.test/audio/listen/42', ['42']] as $bad)check(AudioPortal::id($bad)===null,'invalid ID rejected');
foreach([403,429,404,302,500] as $code){
    $p=new AudioPortal(static fn(int $i):array=>[$code,$html]);
    [$status,$body]=$p->lookup(42);
    check($status!==200&&!isset($body['metadata']),'upstream '.$code.' never yields metadata');
}
$p=new AudioPortal(static fn(int $i):array=>[200,'<html>challenge</html>']);
check($p->lookup(42)[0]===502,'non-audio HTML rejected');
$dir=sys_get_temp_dir().'/mucho-ng-test-'.bin2hex(random_bytes(8));
$calls=0;
try{
    $p=new AudioPortal(static function(int $i)use(&$calls,$html):array{++$calls;return [200,$html];});
    $api=new DirectApi($p,$dir);
    check($api->handle(['op'=>'health'])[0]===200&&$calls===0,'health is local');
    check($api->handle(['id'=>'42'])[0]===200&&$calls===1,'first lookup invokes transport');
    check($api->handle(['id'=>'42'])[0]===200&&$calls===1,'cached response');
    check($api->handle(['id'=>'43'])[0]===429&&$calls===1,'global pacing');
    unlink($dir.'/next-request');
    $p=new AudioPortal(static function(int $i)use(&$calls):array{++$calls;return [403,''];});
    $api=new DirectApi($p,$dir);
    check($api->handle(['id'=>'43'])[0]===503&&$calls===2,'denied response propagated');
    check($api->handle(['id'=>'44'])[0]===429&&$calls===2,'denial circuit cooldown');
}finally{
    foreach(glob($dir.'/*')?:[] as $file)unlink($file);
    if(is_dir($dir))rmdir($dir);
}

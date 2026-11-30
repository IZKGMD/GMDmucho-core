<?php
declare(strict_types=1);
foreach (['NewgroundsSource','GdSongMetadata','Gdps19SongMetadata','NewgroundsProvider','NewgroundsAutoImport','NewgroundsApi'] as $c)
    require __DIR__.'/../../src/Music/'.$c.'.php';
require __DIR__.'/../../patchers/android/legacy-custom-songs/server/legacy-songs/library.php';
require __DIR__.'/../../src/Music/MusicLibrary.php';
use MuchoCore\Music\{GdSongMetadata,NewgroundsAutoImport,NewgroundsApi,NewgroundsProvider,MusicLibrary};
use MuchoCoreLegacySongs\NetworkCatalog;
function verify(bool $v,string $s):void {if(!$v)throw new RuntimeException($s);echo "PASS $s\n";}
$id=42;
[$status,$data]=GdSongMetadata::parse($id,'1~|~42~|~2~|~Fixture~|~4~|~Artist~|~10~|~https://example.test/a.mp3');
verify($status===200&&$data['title']==='Fixture'&&!isset($data['audio']),'GD wire metadata, no inferred media grant');
verify(GdSongMetadata::parse(42,'-2')[0]===404,'GD denied song');
verify(GdSongMetadata::parse(43,'1~|~42~|~2~|~Fixture~|~4~|~Artist')[0]===503,'mismatched GD ID');
verify(GdSongMetadata::parse(42,'1~|~42~|~1~|~42~|~2~|~Fixture~|~4~|~Artist')[0]===503,'duplicate wire keys');
$root=sys_get_temp_dir().'/mucho-ng-'.bin2hex(random_bytes(8));
mkdir($root,0700);mkdir($root.'/music');mkdir($root.'/private');
try {
    $db=new PDO('sqlite::memory:');$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE songs(id INTEGER PRIMARY KEY,name TEXT,author_id INTEGER,author_name TEXT,size REAL,download_url TEXT,is_verified INTEGER,newgrounds_id INTEGER)');
    // Transport fixture; MIME inspector injected for deterministic test. No public MP3 is used.
    $audio='local synthetic transport fixture';
    $record=['id'=>$id,'title'=>'Fixture','artist'=>'Fixture Artist','metadata_allowed'=>true,
        'audio'=>['file'=>'42.mp3','bytes'=>strlen($audio),'sha256'=>hash('sha256',$audio),
        'redistribution_allowed'=>true,'license'=>'test-only original fixture']];
    $requests=0;
    $open=static function(string $url)use($audio,&$requests){++$requests;if($url!=='https://authorized.example/media/42.mp3')throw new RuntimeException('unexpected URL');$s=fopen('php://temp','w+b');fwrite($s,$audio);rewind($s);return $s;};
    $importer=new NewgroundsAutoImport($db,$root.'/music',$root.'/private','https://authorized.example/media','https://mucho.example',$open,static fn($f)=>true);
    $bad=$record;$bad['audio']['redistribution_allowed']=false;
    verify(!$importer->import(42,$bad)&&$requests===0,'deny unlicensed asset before network');
    $bad=$record;$bad['audio']['file']='../42.mp3';
    verify(NewgroundsAutoImport::grant(42,$bad)===null,'deny path escape');
    $bad=$record;$bad['audio']['sha256']=str_repeat('0',64);
    verify(!$importer->import(42,$bad)&&count(glob($root.'/music/*'))===0,'checksum mismatch leaves no asset');
    unlink($root.'/private/last-import');
    $provider=new NewgroundsProvider(static fn(int $i):array=>$i===42?[200,$record]:[404,null]);
    $resolver=static fn(int $i):array=>(new MusicLibrary($db,new NetworkCatalog($db,['/music/'=>$root.'/music'])))->handle('newgrounds',['id'=>(string)$i]);
    $api=new NewgroundsApi($resolver,$provider,null,$importer);
    [$status,$body]=$api->handle('resolve',['id'=>'42']);
    verify($status===200&&$body['track']['source']['id']===42&&$body['track']['sha256']===$record['audio']['sha256'],'automatic import then compatible playable track');
    $before=$requests;verify($api->handle('resolve',['id'=>'42'])[0]===200&&$requests===$before,'cached local track no repeated network');
    $db->exec('UPDATE songs SET is_verified=0');
    verify(!$importer->import(42,$record)&&$requests===$before,'moderation cannot be overridden');
    verify($api->handle('resolve',['id'=>'43'])[0]===404,'unknown ID rejected');
} finally {
    foreach(glob($root.'/music/*') as $p)unlink($p);
    foreach(glob($root.'/private/*') as $p)unlink($p);
    rmdir($root.'/music');rmdir($root.'/private');rmdir($root);
}

$sample=['success'=>true,'data'=>['id'=>42,'title'=>'Fixture','artist_name'=>'Artist','ingame_song_source'=>0,'artist_approved'=>true]];
[$st,$meta]=\MuchoCore\Music\Gdps19SongMetadata::parse(42,json_encode($sample));
verify($st===200&&$meta['artist']==='Artist'&&!isset($meta['audio']),'1.9 GDPS web metadata');
verify(\MuchoCore\Music\Gdps19SongMetadata::parse(43,json_encode($sample))[0]===404,'1.9 GDPS mismatched ID');
$sample['data']['artist_approved']=false;
verify(\MuchoCore\Music\Gdps19SongMetadata::parse(42,json_encode($sample))[0]===404,'1.9 GDPS artist not approved');
verify(\MuchoCore\Music\Gdps19SongMetadata::parse(42,'{"success":false,"error":{"type":"not_found"}}')[0]===404,'1.9 GDPS missing song');

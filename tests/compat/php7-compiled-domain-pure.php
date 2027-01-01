<?php
/** Execute actual original classes after lowering; also runs on PHP 7.0. */
declare(strict_types=1);
$root=dirname(__DIR__,2);require $root.'/compat/php7/domain.php';
function domainCheck($ok,$why){if(!$ok)throw new RuntimeException($why);}
$sources=json_decode(file_get_contents($root.'/compat/php7/core/sources.json'),true);
// PHP 8-only message diagnostics and native Android APK variant support
// remain deliberately outside the pinned PHP 7 compiled snapshot while PHP 8
// is the sole development priority. Pin the exact source hashes: any further
// changes fail this guard until the snapshot is explicitly recompiled.
// PHP 7 retains its previous, verified single-build Android patcher.
$php8OnlyDiagnosticHashes=array(
    // PHP 8 endpoint review. These exact revisions are pending the PHP 7 port.
    'src/Compatibility/DiscoveryController.php'=>'10edd5aabecad5adcb68cdd60251674814cb7a52656f6f7335b83ddbffc29063',
    'src/LevelList/LevelListRepository.php'=>'4dee38efcc2598f37fc7cdf4d1ee30a680c1ad8ce9d6d5887f57ec7560267370',
    'src/LevelList/LevelListService.php'=>'aa81001b03ebbc6df3db1825b58faca828d64c7cb7068799ff65d622729d3327',
    'src/Social/RelationshipController.php'=>'39d4ad9311e012d6ebc7588bd1ae71e2e07b2e2291bd12f2fc5a67517e8892a1',
    'src/Social/RelationshipRepository.php'=>'a71d060d881d0b3c146799921b51e7fd174bb1d73d36c99bf34d8935d7b79ffc',
    'src/Social/RelationshipService.php'=>'3cc77f9b12097556adc5cde1e12d667f5c244d8f207efa3c6d97edaad58bba79',
    'tests/application/gd2209-gameplay-schema-integration.php'=>'f7a3415d24ea4cfe41fee1fa7df626c714c0d78c5164e8073896df41ad507e84',
    // PHP 8 webhook SSRF hardening; PHP 7 compiled runtime remains unchanged.
    'src/Integration/WebhookDispatcher.php'=>'c330659d2243e22f2f75a1dee1cf5f1cc1d97d91dfe4d3f73a06bfbe3a51b6f5',
    // PHP 8 admin copy is English-only; the native PHP 7 compiled snapshot remains frozen.
    'public/admin/advanced-module.php'=>'1fff523ddae413cbc47e4eb5a11b9ac8a7cc3f29b8578b405e97c49916a23eb0',
    // PHP 8-first native profile reporting. The PHP 7 generated snapshot is
    // intentionally held constant until the separate PHP 7 port is scheduled.
    // Pin exact PHP 8 source content: future edits still fail this guard.
    'tests/application/gd2209-case-actions-integration.php'=>'c771e76d0b7ed2b25e756869539d283dd75e38f851b481fb1eee1e74154d5fd9',
    'tests/application/gd2209-report-queue-integration.php'=>'820f7c2109b399a5f4816c4289c797100d249fecaef3692845317fae142a6dae',
    'src/Moderation/Gd2209CaseService.php'=>'c57e1836b7edaf31d60e66d8daea92cf78948ba24d6bb5061560ad026a991aad',
    'src/Moderation/ReportQueueRepository.php'=>'af4189c92ad58fbe80529cff48424ea374a184136993ab7f4a4659b302a96901',
    'src/Moderation/ReportQueueService.php'=>'699f44e17d3c4b5c64a17e0e10525ade9460e3cb2d04347fe7b330416bac747c',
    // Verified client bundles and legacy Cocos2d builds use the PHP 8 installer.
    'public/clients.php'=>'9f697de34c0fe32f0d3d3dac43288f0066e7ac5d4841543697d1ef824d40bc8e',
    'src/Client/DeploymentClientPack.php'=>'a72b18e7e4424413a8a3411df3c35a2f42b9de8a166c0b1708c3c19631ab5b3e',
    'src/Plugin/PluginManager.php'=>'89fd73c95f5476e4e3f56ee0c22c91941e7937e05cfbc5a2a6ae91e8d4eca0cf',
    'src/Client/AndroidGd2209Binary.php'=>'8c0dcb95a744fba6dbb7a59222c3ae12cc25f6ff7ad35ee83ed85c9b9ea601f7',
    'src/Client/AndroidClientPatcher.php'=>'d7a7d4b922a4274a992c31d126dc21b399d0182c6a3f16da3461763b37a0be34',
    'src/Social/MessageController.php'=>'6fff0c7f71a89ffabbde05d682ed05d7e4d647087764e21e2c17eccb0a055db6',
    'src/Social/MessageService.php'=>'e1fc8eab74f70576fd63493de923d93cf20bac15ba0ccc015fdf129ea7276ea6',
    // Newgrounds and YouTube source attribution are PHP 8-only dashboard features.
    // Keep the older shared dashboard pinned until its actual port is tested.
    'public/dashboard/index.php'=>'74180be8794903b7715d6b6a2acad659507040e64abb3c52655f4e1661b4f3b9',
    // PHP 8 request bootstrap and authentication optimizations.
    'src/Account/AccountAuthenticator.php'=>'244ff480c0a2c4a8ce0aa0f54e2b36a67aad5c10d89680b23ce48ddf5ca56eeb',
    // PHP 8 assembles its controllers through typed factories.
    'src/Core/Application.php'=>'f0aa24e0e75db4a8c997a86830585d5dac9a70e8dd0eb17895c2331f06a3200e',
    'src/Core/FastDiscoveryRoutes.php'=>'800f05e91a4c72bde595c7fb45bb1a46420a71b6b1c59ff0c88919bc5b04948d',
    'src/Level/LevelTransferRepository.php'=>'717e2704281d4eaa46246e9f682883c6dbe1ce30741f5983fc1a2a4ce6c9a193',
    'src/Level/LevelTransferService.php'=>'7ebd2ae68cfc4883ae8136f81da16a58de8581610ad6b0f94855d39479b1436c',
    'src/Routing/Router.php'=>'d67bce97a1168d7682f2a9010b05f2a4ef4c0e54f170a2204817f6e011e85751',
    'src/Level/LevelDownloadTracker.php'=>'81a0a1314d86793d76961e4a4cf4b90b0f9ffe7b9a79f0951a63fb13ddd0e290',
    // Native Windows 2.209.1 acceptance fixes in PHP 8.
    'src/Client/Gd2209Binary.php'=>'f149799654efc57fe47df9c6f8bf811602343ca187dd3b20fec1f7c5e12bcb85',
    'src/Comment/CommentHistoryService.php'=>'9ce75afea162dc7500eaac3dfd1c8a8da4f4df466185983a268b619a69e62e73',
    'src/Interaction/CommentRepository.php'=>'dddbcdd3897691037af6016a0c6eded45b855f50fb40db83e7e4902e62734f44',
    'src/Interaction/RewardsService.php'=>'9c924049d86732c2d94c0e341f88ba2ef077d88d15b0b15884b48897dc62de34',
    'src/Protocol/Gd2209ThreadWire.php'=>'ee7277d71dc5524937f8dd272af4c42af53ac1737135a58c0fa6e1f4cbbf831c',
    'src/Protocol/GdCommentEncoder.php'=>'0687a6e6be2335301b62c9b80b5762e226e48796776cb3f29c2d1d10965b032a',
    'src/Protocol/ProtocolText.php'=>'3f23cd6158b6dcc6116e871c6490948dc4a67aac66a5969e6ed0daa685a05a06',
    'src/Score/PlatformerScoreController.php'=>'1f739b4930cf2130f1e2d5f14fb0a91afef28ce43757af935bf515e2f1c15268',
    'src/Social/ThreadService.php'=>'6c02aaedea8d04aaa02d78c2d3eff8be4bd39de3b12df8c0fe675cbc798d30ac',
    'tests/application/gd2209-thread-integration.php'=>'b838f85ee261ec00ae5df35898fad8a3c40a0b4bfddcfaf7338d017bd2b8fa32',
    // Public level catalog and its HTTP budget are PHP 8 API v2 features.
    // PHP 8 level-search mode corrections and completed rotation archives.
    // The pinned PHP 7 search behavior is unchanged until its separate port.
    'src/Level/LevelRepository.php'=>'226aea8f9077b1f80feed7f6c8dbce6843c742dc9f04d0452e29e011bfe2783f',
    'src/Level/LevelService.php'=>'fdc149a5adae3e178fe625ec3ec9fa8ab85b8ac9cee3e9b301d914f54e33d2af',
    'src/Protocol/GdLevelListEncoder.php'=>'bb082439b73e2c076ed49e2437405a1ebcea38beeca6af5ee03a15cadab13de8',
    'src/Security/MuchoProtect.php'=>'5404d2fb13087e7c94425c3744775dd0c1d8893e8968313b2a4507937f60d2ca',
);
// A newly added migration must be compiled and tracked before any runtime
// uses the original migration inventory. No PHP 8-only exception for schema.
foreach (glob($root.'/database/migrations/*.php') as $migration) {
    $relative = 'database/migrations/'.basename($migration);
    domainCheck(isset($sources[$relative]), 'Original migration not tracked: '.$relative);
    domainCheck(is_file($root.'/compat/php7/core/'.$relative), 'Compiled migration missing: '.$relative);
    domainCheck(hash_equals($sources[$relative], hash_file('sha256', $migration)), 'Original migration changed: '.$relative);
}
$count=0;
foreach($sources as $path=>$hash){
    $actual=hash_file('sha256',$root.'/'.$path);
    $tracked=hash_equals($hash,$actual);
    $php8Only=isset($php8OnlyDiagnosticHashes[$path])
        && hash_equals($php8OnlyDiagnosticHashes[$path],$actual);
    domainCheck($tracked||$php8Only,'Original source changed: '.$path);
    if(strpos($path,'src/')!==0)continue;
    $class='MuchoCore\\'.str_replace('/','\\',substr($path,4,-4));
    domainCheck(class_exists($class)||interface_exists($class)||trait_exists($class),'Compiled class absent: '.$class);$count++;
}
$request=new \MuchoCore\Http\Request('POST','/test',array(),array('gameVersion'=>'22','binaryVersion'=>'51','gjp2'=>'fixture','id'=>'7'),array());
domainCheck($request->postInt('id')===7 && $request->gdCredential()==='fixture','promoted constructor or named argument lowering');
domainCheck(\MuchoCore\Http\Response::json(array('ok'=>true))->body==='{"ok":true}','JSON response');
$router=new \MuchoCore\Routing\Router();$router->add('POST','/fixture',function($request){return \MuchoCore\Http\Response::text('compiled-router');});
domainCheck($router->dispatch(new \MuchoCore\Http\Request('POST','/fixture',array(),array(),array()))->body==='compiled-router','PHP7 Closure callable route dispatch');
domainCheck(\MuchoCore\Protocol\Gd2209ThreadWire::messages(array(array('id'=>1,'sender_account_id'=>7,'body'=>'hello','created_at'=>'2026-10-23 00:00:00')))!=='none','first-class method callable');
domainCheck(\MuchoCore\Protocol\Gd2209ThreadWire::relativeTime(100,3700)==='1 hour','list destructuring');
domainCheck(\MuchoCore\Compatibility\ClientVersion::fromValues(22,51)->usesGjp2(),'match expression');
domainCheck(mucho7_json_decode('{"x":1}',true,512,JSON_THROW_ON_ERROR)===array('x'=>1),'JSON decode');
try{mucho7_json_decode('{broken',true,512,JSON_THROW_ON_ERROR);throw new LogicException('Invalid JSON accepted');}catch(JsonException $error){}
try{mucho7_json_encode(array('bad'=>"\xff"),JSON_THROW_ON_ERROR);throw new LogicException('Invalid UTF-8 accepted');}catch(JsonException $error){}
domainCheck(mucho7_json_encode(array('bad'=>"\xff"),JSON_INVALID_UTF8_SUBSTITUTE)==='{"bad":"\\ufffd"}','UTF-8 substitution');
domainCheck(\MuchoCore\Account\Gjp2Credential::derive('modern-gjp2-password')==='1a1f6a7cbec30838efba53807ddbaa098b41018d','shared GJP2 vector');
domainCheck(\MuchoCore\Account\Gjp2Credential::canHashNewPassword(str_repeat('a',72)) && !\MuchoCore\Account\Gjp2Credential::canHashNewPassword(str_repeat('a',73)),'compiled password byte limit');
// PHP 7.0 treats void as a class name rather than a no-value return type.
// Lint alone cannot detect that failure: check the compiled helper directly.
$accountWriteHelper = new ReflectionMethod('MuchoCore\\Account\\AccountRepository', 'checkedExecute');
domainCheck(!$accountWriteHelper->hasReturnType(), 'compiled account statement helper must not retain a PHP 7.1 void return type');
echo 'PHP7_COMPILED_ORIGINAL_CLASSES_OK '.$count."\n";

<?php
declare(strict_types=1);
require __DIR__.'/../../compat/php7/universe.php';
$db=new PDO('sqlite::memory:',null,null,array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION));
$db->exec('CREATE TABLE levels(level_id INTEGER, name TEXT, game_version INTEGER, length INTEGER, stars INTEGER, is_deleted INTEGER, is_unlisted INTEGER, unlisted2 INTEGER)');
$db->exec("INSERT INTO levels VALUES(1,'Public',22,3,7,0,0,0),(2,'Deleted',22,3,7,1,0,0),(3,'Unlisted',22,3,7,0,1,0),(4,'Friends',22,3,7,0,0,1)");
$result=mucho7_universe_export($db,array('role'=>'owner'),1700000000);
if($result!==array('issued_at'=>1700000000,'levels'=>array(array('id'=>1,'name'=>'Public','game_version'=>22,'length'=>3,'stars'=>7))))throw new RuntimeException('Universe export must only include public level metadata.');
try{mucho7_universe_export($db,array('role'=>'moderator'),1700000000);throw new LogicException('Unauthorized export');}catch(RuntimeException $e){}
echo "MUCHO7_UNIVERSE_EXPORT_OK\n";

<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$compiled = in_array('--compiled', $argv, true);
if ($compiled) {
    require $root.'/compat/php7/domain.php';
} else {
    require $root.'/vendor/autoload.php';
}
function commentSchemaCheck($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException('Comment schema snapshot: '.$message);
    }
    echo 'PASS '.$message.PHP_EOL;
}
$host = getenv('TEST_DB_HOST');
$port = getenv('TEST_DB_PORT') ?: '3306';
$password = getenv('TEST_DB_ROOT_PASSWORD');
if ($host !== '127.0.0.1' || !ctype_digit($port) || !is_string($password) || $password === '') {
    throw new RuntimeException('Requires isolated loopback MariaDB.');
}
$dsn = 'mysql:host=127.0.0.1;port='.(int)$port.';charset=utf8mb4';
$options = array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false);
$server = new PDO($dsn,'root',$password,$options);
$database = 'mc_comment_schema_'.bin2hex(random_bytes(6));
$server->exec('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
register_shutdown_function(static function () use ($server,$database) {
    $server->exec('DROP DATABASE IF EXISTS '.$database);
});
$db = new PDO($dsn.';dbname='.$database,'root',$password,$options);

$db->exec("CREATE TABLE accounts (
    account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    username VARCHAR(24) NOT NULL
) ENGINE=InnoDB");
$db->exec("CREATE TABLE profiles (
    account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    cube INT NOT NULL DEFAULT 1,
    color1 INT NOT NULL DEFAULT 0,
    color2 INT NOT NULL DEFAULT 3,
    icon_type INT NOT NULL DEFAULT 0,
    special INT NOT NULL DEFAULT 0,
    glow INT NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$db->exec("CREATE TABLE levels (
    level_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    is_deleted TINYINT NOT NULL DEFAULT 0,
    is_unlisted TINYINT NOT NULL DEFAULT 0,
    unlisted2 TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$db->exec("CREATE TABLE comments (
    id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    level_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    content TEXT NOT NULL,
    likes INT NOT NULL DEFAULT 0,
    is_spam TINYINT NOT NULL DEFAULT 0,
    percent INT NOT NULL DEFAULT 0
) ENGINE=InnoDB");
$db->exec("INSERT INTO accounts(account_id,username) VALUES (1,'Commenter')");
$db->exec("INSERT INTO profiles(account_id,user_id,cube,color1,color2,icon_type,special) VALUES (1,101,12,2,4,3,1)");
$db->exec("INSERT INTO levels(level_id,is_deleted,is_unlisted,unlisted2) VALUES
    (1,0,0,0),(2,1,0,0),(3,0,1,0),(4,0,0,1)");
$insert = $db->prepare('INSERT INTO comments(id,level_id,account_id,created_at,content,likes,is_spam,percent) VALUES (?,?,?,?,?,?,?,?)');
foreach (array(
    array(1,1,1,'2026-12-01 12:00:00','visible',5,0,100),
    array(2,2,1,'2026-12-01 12:01:00','deleted-level',4,0,100),
    array(3,3,1,'2026-12-01 12:02:00','unlisted-level',3,0,100),
    array(4,4,1,'2026-12-01 12:03:00','unlisted2-level',2,0,100)
) as $row) {
    $insert->execute($row);
}

$schema = new MuchoCore\V71\SchemaInspector($db);
$snapshot = $schema->inspect(array('comments','accounts','profiles','levels','missing_table'));
commentSchemaCheck(isset($snapshot['comments']['id']) && isset($snapshot['profiles']['user_id'])
    && isset($snapshot['levels']['unlisted2']), 'one snapshot returns requested table columns');
commentSchemaCheck(!isset($snapshot['missing_table']), 'missing tables are omitted from the snapshot');
commentSchemaCheck($schema->tableExists('comments') && $schema->columnExists('accounts','username')
    && !$schema->columnExists('accounts','missing_column'), 'legacy inspector helpers remain compatible');

$repository = new MuchoCore\Comment\CommentHistoryRepository($db);
$identity = $compiled ? 1 : 101;
$result = $repository->byUserId($identity,0,10,false);
commentSchemaCheck($result['total']===1 && $result['visible']===1 && count($result['rows'])===1,
    'comment history excludes deleted and unlisted levels');
commentSchemaCheck($result['rows'][0]['userName']==='Commenter' && (int)$result['rows'][0]['levelID']===1,
    'comment history keeps username and level metadata');
if (!$compiled) {
    $byAccount = $repository->byAccountId(1,0,10,false);
    commentSchemaCheck($byAccount['total']===1 && $byAccount['visible']===1,
        'account-based comment history keeps the same public visibility');
    commentSchemaCheck((int)$byAccount['rows'][0]['userID']===101,
        'account history returns the public profile userID');
}


$schemaSourceRoot = $compiled ? $root.'/compat/php7/core/src/' : $root.'/src/';
foreach (array(
    'Artist/TopArtistRepository.php',
    'LevelList/LevelListRepository.php',
    'V71/AuthService.php'
) as $relativePath) {
    $source = (string)file_get_contents($schemaSourceRoot.$relativePath);
    commentSchemaCheck(strpos($source,'->inspect(')!==false
        && strpos($source,'->tableExists(')===false
        && strpos($source,'->columnExists(')===false,
        'schema consumers use a single metadata snapshot: '.$relativePath);
}
echo json_encode(array(
    'runtime'=>PHP_VERSION,
    'compiled'=>$compiled,
    'checks'=>$compiled?8:10,
    'result'=>'MUCHOCORE_COMMENT_SCHEMA_SNAPSHOT_OK'
), JSON_PRETTY_PRINT).PHP_EOL;

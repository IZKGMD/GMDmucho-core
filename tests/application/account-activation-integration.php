<?php
declare(strict_types=1);

require dirname(__DIR__,2) . (in_array('--compiled',$argv,true) ? '/compat/php7/domain.php' : '/vendor/autoload.php');

use MuchoCore\Account\AccountActivationController;
use MuchoCore\Account\AccountActivationService;
use MuchoCore\Http\Request;

if (getenv('TEST_DB_HOST') !== '127.0.0.1' || !getenv('TEST_DB_ROOT_PASSWORD')) {
    throw new RuntimeException('Activation integration requires isolated MariaDB.');
}
$dsn = 'mysql:host=127.0.0.1;port=' . (getenv('TEST_DB_PORT') ?: '3306');
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];
$password = (string)getenv('TEST_DB_ROOT_PASSWORD');
$server = new PDO($dsn, 'root', $password, $options);
$name = 'mc_activation_' . bin2hex(random_bytes(5));
$check = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo 'PASS ' . $label . PHP_EOL;
};
try {
    $server->exec('CREATE DATABASE ' . $name);
    $db = new PDO($dsn.';dbname='.$name, 'root', $password, $options);
    $db->exec("CREATE TABLE accounts (
        account_id BIGINT UNSIGNED PRIMARY KEY, email VARCHAR(254) NOT NULL,
        password_hash VARCHAR(255) NOT NULL, is_active TINYINT NOT NULL DEFAULT 0,
        is_banned TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB");
    $db->exec("INSERT INTO accounts VALUES
        (1,'one@example.test','hash1',0,0),(2,'two@example.test','hash2',0,0),
        (3,'three@example.test','hash3',0,1),(4,'four@example.test','hash4',1,0)");
    $path = in_array('--compiled',$argv,true) ? '/compat/php7/core' : '';
    $migration = require dirname(__DIR__,2).$path.'/database/migrations/20261231_002_account_activation.php';
    $migration($db);
    $service = new AccountActivationService($db);
    $controller = new AccountActivationController($service);
    $call = static function (array $query, array $post, string $method='POST') use ($controller) {
        return $controller->handle(new Request($method,'/accounts/activate.php',$query,$post,[]));
    };
    $status = static function (int $id) use ($db): int {
        $q = $db->prepare('SELECT is_active FROM accounts WHERE account_id=?');
        $q->execute([$id]);
        return (int)$q->fetchColumn();
    };
    $check($call(['mail'=>'one@example.test'],[],'GET')->body==='-1' && $status(1)===0,'bare email cannot activate');
    $first = $service->issue(1);
    $second = $service->issue(1);
    $check($first['email']==='one@example.test' && $first['token']!==$second['token'],'issue rotates and addresses owner');
    $check($db->query('SELECT token_hash FROM mucho_account_activation WHERE account_id=1')->fetchColumn()===hash('sha256',$second['token']),'stored token is a digest');
    $check($call([],['token'=>$first['token']])->body==='-1','old token rejected');
    $preview=$call(['token'=>$second['token']],[],'GET');
    $check(strpos($preview->body,'method="post"')!==false && $status(1)===0,'email preview does not activate');
    $check($call([],['token'=>[$second['token']]])->body==='-1','array token rejected');
    $check($call([],['token'=>$second['token']])->body==='Account was successfully activated!' && $status(1)===1,'valid token activates own account');
    $check($status(2)===0 && $call([],['token'=>$second['token']])->body==='-1','token is single-use and account-bound');
    $third=$service->issue(2);
    $db->exec('UPDATE mucho_account_activation SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND) WHERE account_id=2');
    $check(!$service->consume($third['token']) && $status(2)===0,'expired token denied');
    $third=$service->issue(2);
    $db->exec("UPDATE accounts SET email='changed@example.test' WHERE account_id=2");
    $check(!$service->consume($third['token']) && $status(2)===0,'email change invalidates token');
    $third=$service->issue(2);
    $db->exec('UPDATE accounts SET is_banned=1 WHERE account_id=2');
    $check(!$service->consume($third['token']) && $status(2)===0,'banned account cannot be activated');
    foreach ([3,4] as $id) {
        $failed=false;
        try {$service->issue($id);} catch (RuntimeException $error) {$failed=true;}
        $check($failed,'banned or already active account cannot receive activation token');
    }
    echo "MUCHOCORE_ACCOUNT_ACTIVATION_OK\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS '.$name);
}

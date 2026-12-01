<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$compiled = in_array('--compiled', $argv, true);
if ($compiled) {
    require $root.'/compat/php7/domain.php';
} else {
    require $root.'/vendor/autoload.php';
}

function notificationListCheck($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException('GD 2.209 notification list: '.$message);
    }
    echo 'PASS '.$message.PHP_EOL;
}

$db = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION));
$db->exec("CREATE TABLE accounts (
    account_id INTEGER PRIMARY KEY,
    username TEXT NOT NULL,
    password_hash TEXT NOT NULL,
    gjp2_hash TEXT NOT NULL,
    is_active INTEGER NOT NULL DEFAULT 1,
    is_banned INTEGER NOT NULL DEFAULT 0
)");
$db->exec("CREATE TABLE profiles (
    account_id INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL
)");
$db->exec("INSERT INTO profiles(account_id,user_id) VALUES (1,11),(2,12)");
$db->exec("CREATE TABLE mucho_notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id INTEGER NOT NULL,
    actor_account_id INTEGER NOT NULL,
    notification_type TEXT NOT NULL,
    source_id INTEGER NOT NULL DEFAULT 0,
    is_read INTEGER NOT NULL DEFAULT 0,
    reward_claimed INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
)");
$hash = password_hash('fixture-password', PASSWORD_BCRYPT, array('cost'=>4));
$insertAccount = $db->prepare('INSERT INTO accounts(account_id,username,password_hash,gjp2_hash) VALUES (?,?,?,?)');
$insertAccount->execute(array(1,'Actor',$hash,''));
$insertAccount->execute(array(2,'Receiver',$hash,''));
$insert = $db->prepare('INSERT INTO mucho_notifications(account_id,actor_account_id,notification_type,source_id,created_at) VALUES (?,?,?,?,?)');
for ($i=0;$i<21;$i++) {
    $insert->execute(array(2,1,'follow',$i,'2026-12-01 12:00:00'));
}
$insert->execute(array(2,1,'message',999,'2026-12-01 12:00:00'));

$service = new MuchoCore\Social\NotificationService(
    $db,
    new MuchoCore\Account\AccountAuthenticator($db)
);
$first = $service->list(2,'fixture-password',0);
$parts = explode('#',$first);
notificationListCheck(count($parts)===2 && $parts[1]==='21:0:20',
    'first page reports the full matching count');
notificationListCheck(count(explode('|',$parts[0]))===20,
    'first page contains exactly twenty follow events');
$second = $service->list(2,'fixture-password',1);
$parts = explode('#',$second);
notificationListCheck(count($parts)===2 && $parts[1]==='21:20:20',
    'second page preserves total and offset');
notificationListCheck(count(explode('|',$parts[0]))===1,
    'second page contains the remaining event');
notificationListCheck($service->list(2,'fixture-password',2)==='-2',
    'empty page preserves the legacy -2 response');
$negative = explode('#',$service->list(2,'fixture-password',-1));
notificationListCheck(count($negative)===2 && $negative[1]==='21:0:20',
    'negative page is clamped to the first page');
notificationListCheck($service->list(1,'fixture-password',0)==='-2',
    'notifications remain scoped to the authenticated receiver');
try {
    $service->list(2,'wrong-password',0);
    throw new RuntimeException('invalid credential was accepted');
} catch (RuntimeException $error) {
    if ($error->getMessage()==='invalid credential was accepted') {
        throw $error;
    }
}
notificationListCheck((int)$db->query("SELECT COUNT(*) FROM mucho_notifications WHERE notification_type='message'")->fetchColumn()===1,
    'unsupported notification types remain excluded from the count');

echo json_encode(array(
    'runtime'=>PHP_VERSION,
    'compiled'=>$compiled,
    'checks'=>9,
    'result'=>'MUCHOCORE_NOTIFICATION_LIST_OK'
), JSON_PRETTY_PRINT).PHP_EOL;

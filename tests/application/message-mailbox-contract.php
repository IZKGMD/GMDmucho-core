<?php

declare(strict_types=1);

// Run the same mailbox contract against the PHP 8 and compiled PHP 7 classes.
$root = dirname(__DIR__, 2);
$legacy = in_array('--php7', $argv, true);
$source = $root . ($legacy ? '/compat/php7/core/src/' : '/src/');
spl_autoload_register(static function (string $class) use ($source): void {
    if (strpos($class, 'MuchoCore\\') === 0) {
        $file = $source . str_replace('\\', '/', substr($class, 10)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
function mucho7_domain_read_only(): bool
{
    return !empty($GLOBALS['mailbox_read_only']);
}

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Http\Request;
use MuchoCore\Protocol\GdMessageEncoder;
use MuchoCore\Social\MessageController;
use MuchoCore\Social\MessageRepository;
use MuchoCore\Social\MessageService;
use MuchoCore\Social\RelationshipRepository;

function checkMailbox(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE accounts (account_id INTEGER PRIMARY KEY, username TEXT, password_hash TEXT,
    gjp2_hash TEXT, is_active INTEGER DEFAULT 1, is_banned INTEGER DEFAULT 0)');
$db->exec('CREATE TABLE profiles (account_id INTEGER PRIMARY KEY, user_id INTEGER)');
$db->exec('CREATE TABLE mucho_clans (clan_id INTEGER, tag TEXT)');
$db->exec('CREATE TABLE mucho_clan_members (clan_id INTEGER, account_id INTEGER)');
$db->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY, account_id INTEGER, to_account_id INTEGER,
    subject TEXT, body TEXT, content_format INTEGER DEFAULT 0, is_read INTEGER DEFAULT 0,
    is_sender_deleted INTEGER DEFAULT 0, is_receiver_deleted INTEGER DEFAULT 0,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$hash = password_hash('fixture-password', PASSWORD_BCRYPT, ['cost' => 4]);
foreach ([1 => 'Alpha', 2 => 'Beta', 3 => 'Gamma'] as $id => $name) {
    $db->prepare('INSERT INTO accounts(account_id,username,password_hash,gjp2_hash) VALUES(?,?,?,?)')
        ->execute([$id, $name, $hash, '']);
}
$db->exec('INSERT INTO profiles VALUES(1,11)');
$repo = new MessageRepository($db);
$encoder = new GdMessageEncoder();
$service = new MessageService($repo, new AccountAuthenticator($db), $encoder, new RelationshipRepository($db));
$controller = new MessageController($service);
$subject = 'Тема #|: 😀';
$body = 'Текст #|: 😀';
$sw = $encoder->encodeSubject($subject);
$bw = $encoder->encodeBody($body);
$insert = $db->prepare('INSERT INTO messages(id,account_id,to_account_id,subject,body,content_format) VALUES(?,?,?,?,?,?)');
$insert->execute([1, 1, 2, $subject, $body, 1]);
$insert->execute([2, 2, 1, $sw, $bw, 0]);
$insert->execute([3, 2, 3, $subject, $body, 1]);
$call = static function (array $extra) use ($controller): string {
    return $controller->deleteMessage(new Request('POST', '/deleteGJMessages20.php', [], array_replace([
        'accountID'=>'1', 'gjp'=>'fixture-password', 'gameVersion'=>'21',
    ], $extra), []))->body;
};
$flags = static function () use ($db): array {
    return array_map(static function (array $row): array {
        return array_map('intval', $row);
    }, $db->query('SELECT is_sender_deleted,is_receiver_deleted FROM messages ORDER BY id')->fetchAll(PDO::FETCH_NUM));
};
$reset = static function () use ($db): void {
    $db->exec('UPDATE messages SET is_sender_deleted=0,is_receiver_deleted=0,is_read=0');
};
$empty = [[0,0],[0,0],[0,0]];

checkMailbox((int)$repo->list(1, true, 0)[0]['to_user_id'] === 2
    && (int)$repo->list(1, false, 0)[0]['user_id'] === 2, 'missing peer profile does not hide messages');
checkMailbox($repo->count(1, true) === 1 && $repo->count(1, false) === 1, 'mailbox counts agree with list');
checkMailbox(strpos($service->getMessages(1, 'fixture-password', 0, true), ':4:' . $sw . ':8:') !== false,
    'normalized outbox subject is wire encoded');
checkMailbox(strpos($service->readMessage(1, 'fixture-password', 1), ':5:' . $bw . ':7:') !== false,
    'normalized body is wire encoded');
checkMailbox((int)$db->query('SELECT is_read FROM messages WHERE id=1')->fetchColumn() === 0,
    'outbox read does not acknowledge recipient inbox');
checkMailbox(strpos($service->readMessage(1, 'fixture-password', 2), ':5:' . $bw . ':7:') !== false,
    'legacy body is not double encoded');
checkMailbox((int)$db->query('SELECT is_read FROM messages WHERE id=2')->fetchColumn() === 1,
    'inbox read acknowledges message');
if ($legacy) {
    $reset();
    $GLOBALS['mailbox_read_only'] = true;
    checkMailbox($repo->read(2, 1) !== null && (int)$db->query('SELECT is_read FROM messages WHERE id=2')->fetchColumn() === 0,
        'shared read-only mode does not acknowledge messages');
    $GLOBALS['mailbox_read_only'] = false;
}
$reset();
foreach ([['messages'=>''], ['messages'=>'1,0'], ['messages'=>'1,-2'], ['messages'=>'1,2x'],
    ['messages'=>'1,2,'], ['messages'=>'1, 2'], ['messages'=>'1,' . PHP_INT_MAX . '0'],
    ['messages'=>['1']], ['messages'=>implode(',', range(1, 11))], ['messages'=>'1','isSender'=>'2'],
    ['messages'=>'1','gjp'=>'wrong']] as $i => $request) {
    checkMailbox($call($request) === '-1' && $flags() === $empty, 'invalid batch leaves storage unchanged ' . $i);
}
checkMailbox($call(['messages'=>'1,2,3,3']) === '1' && $flags() === [[1,0],[0,1],[0,0]],
    'directionless batch hides only actor copies and deduplicates IDs');
checkMailbox($repo->read(1, 1) === null && $repo->read(2, 1) === null, 'deleted actor copies cannot be read');
checkMailbox($repo->read(1, 2) !== null && $repo->read(2, 2) !== null && $repo->read(3, 3) !== null,
    'peers and unrelated message remain readable');
checkMailbox($repo->count(1, true) === 0 && $repo->count(1, false) === 0, 'deleted copies are excluded from counts');
checkMailbox($call(['messages'=>'1,2,3']) === '-1', 'repeated batch has no new mutation');
$reset();
checkMailbox($call(['messages'=>'1,2,3','isSender'=>'0']) === '1' && $flags() === [[0,0],[0,1],[0,0]],
    'explicit inbox direction does not hide outbox');
$reset();
checkMailbox($call(['messages'=>'1,2,3','isSender'=>'1']) === '1' && $flags() === [[1,0],[0,0],[0,0]],
    'explicit outbox direction does not hide inbox');
$reset();
checkMailbox($call(['messageID'=>'1','isSender'=>'1']) === '1' && $flags() === [[1,0],[0,0],[0,0]],
    'single message delete preserves established behavior');
echo "MUCHOCORE_MESSAGE_MAILBOX_OK\n";

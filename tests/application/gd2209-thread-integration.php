<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Social\ThreadService;
use MuchoCore\Social\RelationshipRepository;
use MuchoCore\Social\Gd2209NativeThreadOperations;
use MuchoCore\Social\Gd2209ThreadActionService;
use MuchoCore\Social\ThreadController;
use MuchoCore\Protocol\GdRelationshipEncoder;
use MuchoCore\Http\Request;

$host = getenv('TEST_DB_HOST');
$password = getenv('TEST_DB_ROOT_PASSWORD');
$port = getenv('TEST_DB_PORT') ?: '3306';
if ($host !== '127.0.0.1' || !is_string($password) || $password === '') {
    throw new RuntimeException('Refusing GD 2.209 thread tests outside isolated CI MariaDB.');
}
$connect = static fn(?string $db): PDO => new PDO(
    'mysql:host=' . $host . ';port=' . $port . ($db ? ';dbname=' . $db : '') . ';charset=utf8mb4',
    'root', $password,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
);
$check = static function (bool $ok, string $why): void {
    if (!$ok) {
        throw new RuntimeException('2.209 thread test: ' . $why);
    }
};
$name = 'mc_threads_it_' . bin2hex(random_bytes(5));
$server = $connect(null);
try {
    $server->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4');
    $db = $connect($name);
    $db->exec('CREATE TABLE accounts (
        account_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        username VARCHAR(20) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        gjp2_hash VARCHAR(255) NOT NULL,
        is_active TINYINT NOT NULL DEFAULT 1,
        is_banned TINYINT NOT NULL DEFAULT 0,
        messages_state TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE profiles (
        user_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL UNIQUE,
        cube INT NOT NULL DEFAULT 1,
        color1 INT NOT NULL DEFAULT 0,
        color2 INT NOT NULL DEFAULT 3,
        special INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB');
    $db->exec('CREATE TABLE blocks (
        account_id BIGINT UNSIGNED NOT NULL,
        blocked_account_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY(account_id, blocked_account_id)
    ) ENGINE=InnoDB');
    $migration = require dirname(__DIR__, 2) . '/database/migrations/20261016_005_gd2209_threads.php';
    foreach ($migration as $sql) {
        $db->exec($sql);
    }
    foreach (require dirname(__DIR__, 2) .
        '/database/migrations/20261018_004_gd2209_native_threads.php' as $sql) {
        $db->exec($sql);
    }
    $threadIndexMigration = require dirname(__DIR__, 2) . '/database/migrations/20261201_001_thread_sender_created_index.php';
    $threadIndexMigration($db);
    $threadIndexMigration($db);
    $indexes = $db->query("SHOW INDEX FROM mucho_thread_messages WHERE Key_name='idx_thread_sender_created'")
        ->fetchAll(PDO::FETCH_ASSOC);
    $columns = [];
    foreach ($indexes as $index) {
        $columns[(int)$index['Seq_in_index']] = $index['Column_name'];
    }
    ksort($columns);
    $check(array_values($columns) === ['sender_account_id','created_at'],
        'sender-time index exists in correct column order after migration replay');
    foreach ([1=>'Owner',2=>'Member',3=>'Stranger'] as $id=>$username) {
        $stmt = $db->prepare(
            'INSERT INTO accounts(account_id,username,password_hash,gjp2_hash)
             VALUES (:id,:username,:password,:gjp)'
        );
        $stmt->execute([
            'id'=>$id, 'username'=>$username,
            'password'=>password_hash('pass-'.$id, PASSWORD_DEFAULT),
            'gjp'=>password_hash('gjp-'.$id, PASSWORD_DEFAULT),
        ]);
        $db->prepare('INSERT INTO profiles(account_id) VALUES (:id)')
            ->execute(['id'=>$id]);
    }

    $service = new ThreadService($db, new AccountAuthenticator($db));
    $check($service->create(1,'pass-1','') === 0, 'empty title must be rejected');
    $thread = $service->create(1,'pass-1','GDPS Team');
    $check($thread > 0, 'thread should be created');
    $check(count($service->threads(1,'pass-1',0)) === 1, 'owner sees thread');
    $check(count($service->threads(2,'pass-2',0)) === 0, 'nonmembers cannot list thread');
    $check(count($service->members(1,'pass-1',$thread)) === 1, 'creator is first member');
    $check(count($service->members(2,'pass-2',$thread)) === 0, 'member list private');

    $http = new ThreadController(
        $service, new GdRelationshipEncoder(),
        new Gd2209NativeThreadOperations(
            $db, new AccountAuthenticator($db), new RelationshipRepository($db)
        ),
        new Gd2209ThreadActionService($db, new AccountAuthenticator($db))
    );
    $req = static fn(int $account,string $password,string $path,array $extra=[]): Request =>
        new Request('POST','/database/'.$path.'.php',[],array_merge([
            'accountID'=>(string)$account, 'gjp2'=>$password,
            'gameVersion'=>'22','binaryVersion'=>'51',
            'threadID'=>(string)$thread,
        ],$extra),[]);
    $check($http->getMembers($req(2,'pass-2','getGJThreadMembers'))->body === '-1',
        'outsider cannot enumerate the native roster');
    $check($http->getMessages($req(2,'pass-2','getGJThreadMessages'))->body === '-1',
        'outsider cannot receive a falsely successful seven-part thread');

    $check(!$service->send(2,'pass-2',$thread,'Hack'), 'nonmember cannot send');
    $check($service->messages(2,'pass-2',$thread,0) === [], 'nonmember cannot read');
    $check(!$service->modify(2,'pass-2',$thread,'rename','Hijacked'), 'non-owner cannot rename');
    $check(!$service->invite(2,'pass-2',$thread,3), 'non-owner cannot invite');
    $check($service->invite(1,'pass-1',$thread,2), 'owner invites member');
    $check($service->invite(1,'pass-1',$thread,2), 'repeat invite is idempotent');
    $check(
        (int)$db->query('SELECT COUNT(*) FROM mucho_thread_invites')->fetchColumn() === 1,
        'duplicate invitation is not inserted'
    );
    $invitations = $service->invites(2,'pass-2');
    $check(count($invitations) === 1, 'recipient receives invite');

    $wireInvites = $http->getInvites(
        $req(2,'pass-2','getGJThreadInvites')
    )->body;
    $wireValues = explode(':',$wireInvites);
    $check(count($wireValues) === 19 &&
        $wireValues[0] === (string)$thread &&
        $wireValues[2] === base64_encode('Owner'),
        'native pending invites use 19 positional fields, including actual inviter');

    $memberPreview = $http->getMembers(
        $req(2,'pass-2','getGJThreadMembers')
    )->body;
    $previewSegments = explode('#',$memberPreview);
    $check(count($previewSegments) === 3 &&
        count(explode(':',$previewSegments[2])) === 17,
        'invited player may see roster and complete 17-slot invitation user');

    $check($service->invites(3,'pass-3') === [], 'other users cannot read invitation');
    $invite = (int)$invitations[0]['id'];
    $check(
        !$service->respondInvite(3,'pass-3',$invite,true),
        'third-party invite acceptance denied'
    );
    $check($http->update($req(2,'pass-2','updateGJThread',[
        'mode'=>'8'
    ]))->body === '1', 'native mode 8 accepts invitation using thread ID');
    $check(!$service->respondInvite(2,'pass-2',$invite,true), 'cannot double-accept');
    $check(count($service->members(2,'pass-2',$thread)) === 2, 'joined member visible');
    $check($service->send(2,'pass-2',$thread,'Hello there!'), 'joined member sends');
    $check(count($service->messages(1,'pass-1',$thread,0)) === 1, 'owner reads messages');
    $check(count($service->messages(2,'pass-2',$thread,0)) === 1, 'member reads messages');
    $check(count($service->search(2,'pass-2',$thread,'Hello',0)) === 1,
        'member searches own thread');
    $check($service->search(3,'pass-3',$thread,'Hello',0) === [],
        'outsider cannot search messages');
    $check($service->search(2,'pass-2',$thread,'there%xx',0) === [],
        'search wildcard must not disclose unrelated messages');

    $snapshot = $service->nativeSnapshot(1,'pass-1',$thread);
    $check(count($snapshot['messages']) === 1 && count($snapshot['members']) === 2,
        'only active members receive full native snapshot');
    $wire = $http->getMessages($req(1,'pass-1','getGJThreadMessages'))->body;
    $parts = explode('#',$wire);
    $check(count($parts) === 7 && str_contains($parts[0], base64_encode('Hello there!')),
        'real native thread reply has seven sections with positional messages');
    $check($parts[5] === '0' && $parts[6] === '3,1,10,50',
        'native thread trailing segments');

    $list = $http->getThreads($req(1,'pass-1','getGJThreads'))->body;
    $listParts = explode('#',$list);
    $check(count($listParts) === 2 && $listParts[1] === '1:0:10:0:60'
        && count(explode(':',$listParts[0])) === 26,
        'native thread list uses fixed positional record and page envelope');

    $sent = $http->send($req(2,'pass-2','sendGJThreadMessage',[
        'body'=>rtrim(strtr(base64_encode('Client ping'),'+/','-_'),'=')
    ]))->body;
    $check(preg_match('/^'.preg_quote((string)$thread,'/').':[1-9][0-9]*$/D',$sent) === 1,
        'native send responds with persisted threadID:messageID');
    $sentId = (int)explode(':',$sent)[1];
    $check((int)$db->query('SELECT COUNT(*) FROM mucho_thread_messages
        WHERE id='.$sentId.' AND body="Client ping"')->fetchColumn() === 1,
        'native Base64 body must be decoded before storing actual message');
    $check($http->send($req(2,'pass-2','sendGJThreadMessage',[
        'body'=>'**not-valid**'
    ]))->body === '-1', 'malformed Base64 content rejected');

    $aroundWire = $http->getMessages($req(1,'pass-1','getGJThreadMessages',[
        'aroundID'=>(string)$sentId
    ]))->body;
    $check(str_contains(explode('#',$aroundWire)[0],base64_encode('Client ping')),
        'native aroundID window includes selected persisted message');
    $olderWire = $http->getMessages($req(1,'pass-1','getGJThreadMessages',[
        'beforeID'=>(string)$sentId
    ]))->body;
    $check(str_contains(explode('#',$olderWire)[0],base64_encode('Hello there!')) &&
        !str_contains(explode('#',$olderWire)[0],base64_encode('Client ping')),
        'beforeID excludes newer message but includes older one');
    $newerWire = $http->getMessages($req(1,'pass-1','getGJThreadMessages',[
        'afterID'=>(string)($sentId-1)
    ]))->body;
    $check(str_contains(explode('#',$newerWire)[0],base64_encode('Client ping')),
        'afterID includes only the requested newer messages');
    $invalidCursor = $http->getMessages($req(1,'pass-1','getGJThreadMessages',[
        'aroundID'=>(string)$sentId, 'beforeID'=>(string)$sentId
    ]))->body;
    $check($invalidCursor === '-1', 'ambiguous multiple cursors refused');

    $searchWire = $http->search($req(1,'pass-1','searchGJThreadMessages',[
        'query'=>base64_encode('Client')
    ]))->body;
    $check(str_ends_with($searchWire,'#0') &&
        str_contains($searchWire,base64_encode('Client ping')),
        'native search uses decoded query and real remaining page count');
    $check($http->search($req(3,'pass-3','searchGJThreadMessages',[
        'query'=>base64_encode('Client')
    ]))->body === '-1', 'outsider cannot search private native messages');

    $check($http->update($req(1,'pass-1','updateGJThread',[
        'mode'=>'2','value'=>base64_encode('Native rename')
    ]))->body === '1', 'native numeric rename is accepted');
    $check($service->threads(1,'pass-1',0)[0]['title'] === 'Native rename',
        'native mode 2 decodes Base64 before persisting title');
    $check($http->update($req(2,'pass-2','updateGJThread',[
        'mode'=>'12','value'=>base64_encode((string)$sentId)
    ]))->body === '1', 'only sender can delete their own thread message');
    $check((int)$db->query('SELECT COUNT(*) FROM mucho_thread_messages
        WHERE id='.$sentId)->fetchColumn() === 0, 'mode 12 deletion persisted');
    $check($http->update($req(2,'pass-2','updateGJThread',[
        'mode'=>'6','value'=>base64_encode('1')
    ]))->body === '-1', 'unimplemented kick mode fails closed');



    $check($service->modify(1,'pass-1',$thread,'rename','Renamed'), 'owner renames');
    $check(
        $service->threads(1,'pass-1',0)[0]['title'] === 'Renamed',
        'rename persisted'
    );
    $db->exec('INSERT INTO blocks(account_id,blocked_account_id) VALUES (3,1)');
    $check(!$service->invite(1,'pass-1',$thread,3), 'blocked user cannot be invited');
    $db->exec('DELETE FROM blocks');
    $check($service->invite(1,'pass-1',$thread,3), 'owner can invite third user');
    $otherInvite = (int)$service->invites(3,'pass-3')[0]['id'];
    $check($service->respondInvite(3,'pass-3',$otherInvite,false), 'recipient declines');
    $check($service->members(3,'pass-3',$thread) === [], 'declined recipient remains out');
    $check($service->leave(2,'pass-2',$thread), 'member can leave');
    $check(!$service->leave(1,'pass-1',$thread), 'owner cannot orphan thread by leaving');
    $check(!$service->send(2,'pass-2',$thread,'After leaving'), 'left member cannot send');
    $check($service->modify(1,'pass-1',$thread,'close'), 'owner closes thread');
    $check(!$service->send(1,'pass-1',$thread,'Closed'), 'closed thread rejects messages');
    $check(!$service->invite(1,'pass-1',$thread,3), 'closed thread rejects invites');

    foreach ([
        static fn() => $service->threads(1,'pass-2',0),
        static fn() => $service->create(1,'pass-2','No'),
        static fn() => $service->invite(1,'pass-2',$thread,3),
        static fn() => $service->messages(1,'pass-2',$thread,0),
        static fn() => $service->send(1,'pass-2',$thread,'No'),
    ] as $attack) {
        try {
            $attack();
            throw new RuntimeException('Invalid credential was not rejected');
        } catch (RuntimeException $e) {
            $check($e->getMessage() === 'Unauthorized.', 'account credentials enforced');
        }
    }

    // Starting native DM and group chats must create real messages and
    // auto-enter DM recipient, while preserving group invite consent.
    $dmCreate = $http->send($req(1,'pass-1','sendGJThreadMessage',[
        'threadID'=>'0','isDM'=>'1','toAccountID'=>'2',
        'body'=>base64_encode('Private hello')
    ]))->body;
    $check(preg_match('/^[1-9][0-9]*:[1-9][0-9]*:0$/D',$dmCreate) === 1,
        'new DM wire response is threadID:messageID:0');
    $dm = (int)explode(':',$dmCreate)[0];
    $check(count($service->messages(2,'pass-2',$dm,0)) === 1,
        'DM recipient can read message as member without invitation');
    $dmCreate2 = $http->send($req(2,'pass-2','sendGJThreadMessage',[
        'threadID'=>'0','isDM'=>'1','toAccountID'=>'1',
        'body'=>base64_encode('Reply')
    ]))->body;
    $check((int)explode(':',$dmCreate2)[0] === $dm,
        'same unordered DM pair shares one database conversation');
    $onlyDms = $http->getThreads($req(1,'pass-1','getGJThreads',[
        'filter'=>'1'
    ]))->body;
    $dmParts = explode('#',$onlyDms);
    $check($dmParts[1] === '1:0:10:0:60' &&
        explode(':',$dmParts[0])[12] === '1',
        'native DM filter and type flag are real');

    $filteredDm = $http->getThreads($req(1,'pass-1','getGJThreads',[
        'filter'=>'1','user'=>'2'
    ]))->body;
    $check(str_ends_with($filteredDm,'#1:0:10:0:60'),
        'native user filter only returns own threads containing that account');
    $unrelated = $http->getThreads($req(1,'pass-1','getGJThreads',[
        'filter'=>'1','user'=>'3'
    ]))->body;
    $check($unrelated === '#0:0:10:0:60',
        'native user filtering does not return unrelated private DMs');
    $invalidFiltered = $http->getThreads($req(1,'pass-1','getGJThreads',[
        'user'=>'2,not-a-number'
    ]))->body;
    $check($invalidFiltered === '-1', 'malformed member filter denied');


    $groupCreate = $http->send($req(1,'pass-1','sendGJThreadMessage',[
        'threadID'=>'0','isDM'=>'0','toAccountID'=>'0',
        'body'=>base64_encode('Hello group'),
        'subject'=>base64_encode('New GD 2.209 group'),
        'description'=>base64_encode('Private test group'),
        'emote'=>base64_encode('globe'),
        'targets'=>base64_encode('3')
    ]))->body;
    $check(preg_match('/^[1-9][0-9]*:[1-9][0-9]*:1:0$/D',$groupCreate)===1,
        'new group response has real invite count and tail zero');
    $newGroup = (int)explode(':',$groupCreate)[0];
    $check($service->messages(3,'pass-3',$newGroup,0) === [],
        'group invitee cannot read messages before accepting invitation');
    $check(count($service->invites(3,'pass-3')) === 1,
        'new native group issued one pending invitation');


    $mode = static fn(int $who,string $pw,int $tid,int $action,string $raw='') =>
        $http->update($req($who,$pw,'updateGJThread',[
            'threadID'=>(string)$tid,
            'mode'=>(string)$action,
            'value'=>$raw === '' ? '' : base64_encode($raw)
        ]))->body;

    $check($mode(1,'pass-1',$newGroup,14,'New description') === '1',
        'owner changes persisted group description');
    $check($mode(1,'pass-1',$newGroup,16,'globe') === '1',
        'owner changes persisted group icon');
    $check($mode(1,'pass-1',$newGroup,13,'0') === '1',
        'owner can enable member invites');
    $check($mode(1,'pass-1',$newGroup,4,'2') === '1',
        'native group mode 4 atomically invites member 2');
    // At 32 occupied member+pending slots, a repeated pending invite
    // must not consume a second slot or be rejected. A NEW peer is denied.
    $legacyAccount = $db->prepare(
        "INSERT INTO accounts(account_id,username,password_hash,gjp2_hash)
         VALUES (:id,:username,'unused','unused')"
    );
    $pendingFill = $db->prepare(
        "INSERT INTO mucho_thread_invites
         (thread_id,inviter_account_id,invitee_account_id,status)
         VALUES (:thread,1,:invitee,'pending')"
    );
    for ($slot = 4; $slot <= 33; ++$slot) {
        $legacyAccount->execute([
            'id'=>$slot, 'username'=>'Slot' . $slot
        ]);
        if ($slot < 33) {
            $pendingFill->execute(['thread'=>$newGroup,'invitee'=>$slot]);
        }
    }
    $check($mode(1,'pass-1',$newGroup,4,'3') === '1' &&
        $mode(1,'pass-1',$newGroup,4,'2') === '1',
        're-inviting pending users at full group capacity is idempotent');
    $check($mode(1,'pass-1',$newGroup,4,'33') === '-1',
        'brand-new invite is denied at full group capacity');
    $filled = $db->prepare(
        "SELECT COUNT(*) FROM mucho_thread_invites
         WHERE thread_id=:thread AND status='pending'"
    );
    $filled->execute(['thread'=>$newGroup]);
    $check((int)$filled->fetchColumn() === 31,
        'failed full-group invite did not add an extra pending user');
    $db->exec('DELETE FROM mucho_thread_invites WHERE thread_id=' .
        $newGroup . ' AND invitee_account_id BETWEEN 4 AND 33');
    $db->exec('DELETE FROM accounts WHERE account_id BETWEEN 4 AND 33');

    $overflow = str_repeat('9', 32);
    $check($mode(1,'pass-1',$newGroup,4,$overflow) === '-1',
        'overflowed native invitation ID fails closed');
    $overflowRejected = false;
    try {
        Gd2209NativeThreadOperations::targetIds($overflow);
    } catch (RuntimeException) {
        $overflowRejected = true;
    }
    $check($overflowRejected,
        'new-thread target parser rejects IDs outside host integer range');

    $check($mode(2,'pass-2',$newGroup,8) === '1',
        'native mode 8 accepts invitation to new group');
    $check($mode(1,'pass-1',$newGroup,7,'2') === '1',
        'owner can transfer group ownership to active member');
    $check($mode(1,'pass-1',$newGroup,6,'2') === '-1',
        'former owner may not kick new owner');
    $check($mode(2,'pass-2',$newGroup,7,'1') === '1',
        'new owner can hand ownership back');
    $check($mode(1,'pass-1',$newGroup,6,'2') === '1',
        'restored owner can kick a non-owner member');
    $check($http->getMessages($req(2,'pass-2','getGJThreadMessages',[
        'threadID'=>(string)$newGroup
    ]))->body === '-1', 'kicked member cannot read group history');
    $check($mode(2,'pass-2',$newGroup,18) === '1',
        'kicked player can dismiss own former-thread record');
    $check($mode(1,'pass-1',$newGroup,11,'3') === '1',
        'owner can revoke an outstanding invite');
    $check($service->invites(3,'pass-3') === [],
        'revoked invited user no longer sees this group');
    $check($mode(1,'pass-1',$dm,10,'1') === '1',
        'member can mute DM for themselves');
    $check($mode(1,'pass-1',$dm,15,'1') === '1',
        'member can pin DM for themselves');
    $check($mode(1,'pass-1',0,3,(string)$dm) === '1',
        'threadID 0 mark-read mode acknowledges a real member thread');
    $check($mode(1,'pass-1',$dm,1) === '1',
        'clear-history only changes the requesting member view');
    $cleared = $http->getMessages($req(1,'pass-1','getGJThreadMessages',[
        'threadID'=>(string)$dm
    ]))->body;
    $check(str_starts_with($cleared,'none#'), 'cleared member does not see old DMs');
    $otherHistory = $http->getMessages($req(2,'pass-2','getGJThreadMessages',[
        'threadID'=>(string)$dm
    ]))->body;
    $check(str_contains($otherHistory,base64_encode('Private hello')),
        'clearing own history cannot delete the peer conversation');
    $check($mode(1,'pass-1',$newGroup,6,'1') === '-1',
        'cannot kick oneself');
    $check($mode(1,'pass-1',$newGroup,16,"bad\nicon") === '-1',
        'invalid group metadata refused');
    // Exercise the native pagination hint with more than 50 messages.
    // Inserts are fixtures, not normal post requests (which are rate limited).
    $fixture = $db->prepare(
        'INSERT INTO mucho_thread_messages(thread_id,sender_account_id,body)
         VALUES (:thread,:actor,:body)'
    );
    for ($i = 0; $i < 52; $i++) {
        $fixture->execute([
            'thread'=>$newGroup, 'actor'=>1, 'body'=>'archive-'.$i
        ]);
    }
    $pageWire = $http->getMessages($req(1,'pass-1','getGJThreadMessages',[
        'threadID'=>(string)$newGroup
    ]))->body;
    $pageSegments = explode('#', $pageWire);
    $pageMetadata = explode(':', $pageSegments[4]);
    $check(count($pageSegments) === 7 &&
        count(explode('|', $pageSegments[0])) === 50 &&
        $pageMetadata[0] === (string)$newGroup &&
        $pageMetadata[2] === '1' &&
        $pageMetadata[8] === base64_encode('New GD 2.209 group') &&
        $pageMetadata[5] === '1',
        'native group snapshot uses actual id/title/members and Show Earlier=1');
    $visibleRows = explode('|', $pageSegments[0]);
    $oldest = (int)explode(':', $visibleRows[0])[0];
    $newest = (int)explode(':', end($visibleRows))[0];
    $check($oldest < $newest, 'native snapshot lists messages in chronological order');
    $earlierWire = $http->getMessages($req(1,'pass-1','getGJThreadMessages',[
        'threadID'=>(string)$newGroup, 'beforeID'=>(string)$oldest
    ]))->body;
    $earlierSegments = explode('#', $earlierWire);
    $earlierMetadata = explode(':', $earlierSegments[4]);
    $check($earlierMetadata[5] === '0' &&
        str_contains($earlierSegments[0], base64_encode('Hello group')),
        'native Show Earlier becomes zero on the actual oldest page');

    // Cross-endpoint history privacy: legacy read/search must honor the
    // member-specific clear marker already applied by native mode=1.
    $check($service->messages(1,'pass-1',$dm,0) === [] &&
        $service->search(1,'pass-1',$dm,'Private',0) === [],
        'legacy message read/search cannot resurrect locally cleared DMs');
    $check(count($service->messages(2,'pass-2',$dm,0)) === 2,
        'other DM member retains history after peer clears their view');

    // A sent message should not count as unread for its own author.
    $dmList = $service->nativeThreads(2,'pass-2',0,1);
    $check(count($dmList['rows']) === 1 &&
        (int)$dmList['rows'][0]['unread_count'] === 1,
        'native unread counter excludes own sent DM messages');
    // Earlier in this fixture we injected 52 archive rows from account 1
    // solely to test pagination. Move those fixture records outside the
    // minute-rate window so this real send still respects anti-spam.
    $db->prepare(
        'UPDATE mucho_thread_messages
         SET created_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)
         WHERE thread_id=:thread AND sender_account_id=1'
    )->execute(['thread'=>$newGroup]);
    $preserved = '  Keep original whitespace  ';
    $paddedId = $service->sendWithId(1,'pass-1',$dm,$preserved);
    $check($paddedId > 0 &&
        $db->query('SELECT body FROM mucho_thread_messages WHERE id=' .
            $paddedId)->fetchColumn() === $preserved,
        'ordinary thread sends retain user body bytes like initial sends');
    $check(count($service->messages(1,'pass-1',$dm,0)) === 1 &&
        $service->messages(1,'pass-1',$dm,0)[0]['body'] === $preserved,
        'cleared legacy history remains hidden, but new messages are visible');
    $check($service->search(1,'pass-1',$dm,'Private',0) === [] &&
        count($service->search(1,'pass-1',$dm,'Keep original',0)) === 1,
        'legacy search obeys clear boundary and finds post-clear content');
    $check((int)$service->nativeThreads(2,'pass-2',0,1)['rows'][0]['unread_count'] === 2,
        'unread count includes only the two peer messages, not own reply');
    $check($mode(2,'pass-2',0,3,(string)$dm) === '1' &&
        (int)$service->nativeThreads(2,'pass-2',0,1)['rows'][0]['unread_count'] === 0,
        'native read acknowledgement clears all peer-unread messages');
    $check($mode(1,'pass-1',$dm,1) === '1' &&
        (int)$service->nativeThreads(1,'pass-1',0,1)['rows'][0]['unread_count'] === 0,
        'clear history cannot leave unread badges on hidden messages');

    // Legacy/imported accounts can lack profile rows. A member and a
    // pending invite must remain visible to the other participants.
    $check($service->invite(1,'pass-1',$newGroup,3),
        'owner can re-invite former pending recipient');
    $db->exec('DELETE FROM profiles WHERE account_id IN (2,3)');
    $dmSnapshot = $service->nativeSnapshot(1,'pass-1',$dm);
    $check(count($dmSnapshot['members']) === 2 &&
        count($service->members(1,'pass-1',$dm)) === 2 &&
        count($service->nativeMemberView(1,'pass-1',$dm)['members']) === 2,
        'missing legacy profile does not hide real DM membership');
    $groupSnapshot = $service->nativeSnapshot(1,'pass-1',$newGroup);
    $groupRoster = $service->nativeMemberView(1,'pass-1',$newGroup);
    $check(count($groupSnapshot['invites']) === 1 &&
        count($groupRoster['invites']) === 1 &&
        (int)$groupSnapshot['invites'][0]['invitee_account_id'] === 3,
        'missing profile does not erase pending native group invitation');
    $wireRoster = $http->getMembers($req(1,'pass-1','getGJThreadMembers',[
        'threadID'=>(string)$newGroup
    ]))->body;
    $check(str_contains($wireRoster, '3:3:' . base64_encode('Stranger')),
        'native pending-invite wire uses account ID as safe user ID fallback');
    // Preserve an active invitee profile while simulating an old owner
    // without one; the authenticated invitee must still see the invite.
    $db->exec('INSERT INTO profiles(account_id) VALUES(3)');
    $db->exec('DELETE FROM profiles WHERE account_id=1');
    $check(count($service->invites(3,'pass-3')) === 1,
        'native inbox includes an invite when inviter profile is missing');

    // Restore the profiles removed in the historical-identity fixture.
    $db->exec('INSERT IGNORE INTO profiles(account_id) VALUES (1),(2),(3)');
    $inviteGroup = $service->create(1,'pass-1','Invitation invariants');
    $check($inviteGroup > 0 && $service->invite(1,'pass-1',$inviteGroup,2), 'new pending invitation');
    $findInvite = $db->prepare("SELECT id FROM mucho_thread_invites WHERE thread_id=? AND invitee_account_id=2");
    $findInvite->execute([$inviteGroup]);
    $pendingId = (int)$findInvite->fetchColumn();
    $db->exec('INSERT INTO blocks(account_id,blocked_account_id) VALUES (2,1)');
    $check(!$service->respondInvite(2,'pass-2',$pendingId,true), 'new block invalidates pending acceptance');
    $db->exec('DELETE FROM blocks WHERE account_id=2 AND blocked_account_id=1');
    $db->exec('UPDATE accounts SET is_banned=1 WHERE account_id=1');
    $check(!$service->respondInvite(2,'pass-2',$pendingId,true), 'banned inviter cannot admit new member');
    $db->exec('UPDATE accounts SET is_banned=0 WHERE account_id=1');
    $check($service->respondInvite(2,'pass-2',$pendingId,true), 'eligible invitation can still be accepted');
    $check($service->leave(2,'pass-2',$inviteGroup), 'member can leave under thread lock');
    $check($service->invite(1,'pass-1',$inviteGroup,2)
        && $service->respondInvite(2,'pass-2',$pendingId,true), 'former member can be re-admitted');
    $check((int)$db->query('SELECT COUNT(*) FROM mucho_thread_former_members WHERE thread_id='
        . $inviteGroup . ' AND account_id=2')->fetchColumn() === 0, 're-admission clears former status');
    $check(!$service->invite(1,'pass-1',$dm,3), 'legacy invite cannot add a third participant to a DM');

    // Reserve all remaining seats, then compare legacy single-invite behavior.
    $fillAccount = $db->prepare("INSERT INTO accounts(account_id,username,password_hash,gjp2_hash)
        VALUES (?,?,'unused','unused')");
    $fillInvite = $db->prepare("INSERT INTO mucho_thread_invites
        (thread_id,inviter_account_id,invitee_account_id,status) VALUES (?,1,?,'pending')");
    for ($slot=40; $slot<=70; $slot++) {
        $fillAccount->execute([$slot,'Capacity'.$slot]);
        if ($slot < 70) {
            $fillInvite->execute([$inviteGroup,$slot]);
        }
    }
    $check($service->invite(1,'pass-1',$inviteGroup,40), 'repeat pending invite at capacity succeeds');
    $check(!$service->invite(1,'pass-1',$inviteGroup,70), 'legacy single invite cannot exceed capacity');
    $check(!$db->inTransaction(), 'invitation operations close transactions');
    $db->exec('DELETE FROM accounts WHERE account_id BETWEEN 40 AND 70');

    // Transfer requires an eligible current member; pending users and
    // banned or inactive accounts must never gain ownership.
    $ownerOf = static function () use ($db,$inviteGroup): int {
        return (int)$db->query('SELECT owner_account_id FROM mucho_threads WHERE id=' . $inviteGroup)->fetchColumn();
    };
    $check($service->invite(1,'pass-1',$inviteGroup,3)
        && $mode(1,'pass-1',$inviteGroup,7,'3') === '-1'
        && $ownerOf() === 1, 'pending invitee cannot become owner');
    $db->exec('UPDATE accounts SET is_banned=1 WHERE account_id=2');
    $check($mode(1,'pass-1',$inviteGroup,7,'2') === '-1' && $ownerOf() === 1,
        'banned member cannot receive ownership');
    $db->exec('UPDATE accounts SET is_banned=0,is_active=0 WHERE account_id=2');
    $check($mode(1,'pass-1',$inviteGroup,7,'2') === '-1' && $ownerOf() === 1,
        'inactive member cannot receive ownership');
    $db->exec('UPDATE accounts SET is_active=1 WHERE account_id=2');

    $action = new Gd2209ThreadActionService($db,new AccountAuthenticator($db));
    $other = $connect($name);
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    $other->beginTransaction();
    try {
        $other->query('SELECT account_id FROM accounts WHERE account_id=2 FOR UPDATE')->fetchColumn();
        $locked = false;
        try {
            $action->change(1,'pass-1',$inviteGroup,7,'2');
        } catch (PDOException $error) {
            $locked = (int)($error->errorInfo[1] ?? 0) === 1205;
            if (!$locked) {
                throw $error;
            }
        }
        $check($locked && !$db->inTransaction() && $ownerOf() === 1,
            'ownership transfer waits for target account lock and rolls back on timeout');
    } finally {
        $other->rollBack();
        $other = null;
    }
    $check($mode(1,'pass-1',$inviteGroup,7,'2') === '1' && $ownerOf() === 2
        && !$service->leave(2,'pass-2',$inviteGroup), 'new owner cannot leave as ordinary member');
    $check($mode(2,'pass-2',$inviteGroup,7,'1') === '1' && $ownerOf() === 1,
        'reverse transfer restores original owner');
    $check($mode(1,'pass-1',$inviteGroup,13,'0') === '1'
        && $mode(2,'pass-2',$inviteGroup,4,'3') === '1', 'member owns a pending invitation');
    $pendingByMember = static function () use ($db,$inviteGroup): int {
        return (int)$db->query("SELECT COUNT(*) FROM mucho_thread_invites WHERE thread_id="
            . $inviteGroup . " AND inviter_account_id=2 AND status='pending'")->fetchColumn();
    };

    $db->exec("CREATE TRIGGER reject_departed_invite_cleanup BEFORE DELETE ON mucho_thread_invites
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated invitation cleanup failure'");
    try {
        $failed = false;
        try {
            $action->change(1,'pass-1',$inviteGroup,6,'2');
        } catch (PDOException $error) {
            $failed = true;
        }
        $check($failed && !$db->inTransaction() && $pendingByMember() === 1
            && count($service->members(2,'pass-2',$inviteGroup)) === 2
            && (int)$db->query('SELECT COUNT(*) FROM mucho_thread_former_members WHERE thread_id='
                . $inviteGroup . ' AND account_id=2')->fetchColumn() === 0,
            'invitation cleanup failure rolls back member kick and former status');
    } finally {
        $db->exec('DROP TRIGGER reject_departed_invite_cleanup');
    }
    $check($mode(1,'pass-1',$inviteGroup,6,'2') === '1' && $pendingByMember() === 0,
        'kick frees pending invitation seats');
    $check($service->invite(1,'pass-1',$inviteGroup,2)
        && $service->respondInvite(2,'pass-2',$pendingId,true), 'member re-admitted for leave test');
    $check($mode(2,'pass-2',$inviteGroup,4,'3') === '1' && $pendingByMember() === 1,
        're-admitted member creates pending invite');
    $check($service->leave(2,'pass-2',$inviteGroup) && $pendingByMember() === 0,
        'voluntary departure frees pending invitation seats');
    $check(!$db->inTransaction(), 'administrative operations close transactions');



    // The global per-sender limit must be shared between existing threads
    // and the native start-new-thread path, not scoped to one thread lock.
    $db->exec('UPDATE mucho_thread_messages SET created_at=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)
        WHERE sender_account_id=1');
    $check($service->sendWithId(1,'pass-1',$dm,"\xff") === 0, 'invalid UTF-8 cannot be persisted');
    $fixture = $db->prepare('INSERT INTO mucho_thread_messages(thread_id,sender_account_id,body) VALUES (?,1,?)');
    for ($i=0; $i<19; $i++) {
        $fixture->execute([$dm,'rate fixture']);
    }
    $recentCount = static function () use ($db): int {
        return (int)$db->query('SELECT COUNT(*) FROM mucho_thread_messages WHERE sender_account_id=1
            AND created_at>UTC_TIMESTAMP()-INTERVAL 60 SECOND')->fetchColumn();
    };
    $other = $connect($name);
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    $other->beginTransaction();
    try {
        $other->query('SELECT account_id FROM accounts WHERE account_id=1 FOR UPDATE')->fetchColumn();
        $locked = false;
        try {
            $service->sendWithId(1,'pass-1',$newGroup,'competing sender');
        } catch (PDOException $error) {
            $locked = (int)($error->errorInfo[1] ?? 0) === 1205;
            if (!$locked) {
                throw $error;
            }
        }
        $check($locked && !$db->inTransaction() && $recentCount() === 19,
            'existing thread send waits for sender lock and rolls back on timeout');
    } finally {
        $other->rollBack();
        $other = null;
    }
    $check($service->sendWithId(1,'pass-1',$newGroup,'twentieth message') > 0
        && $recentCount() === 20, 'twentieth message in another thread succeeds');
    $check($service->sendWithId(1,'pass-1',$dm,'over limit') === 0
        && $recentCount() === 20 && !$db->inTransaction(),
        'twenty-first message across threads is rejected without mutation');

    // Cursor parity and literal search over a conversation larger than one page.
    $historyGroup = $service->create(1,'pass-1','History regression');
    $check($historyGroup > 0 && $service->invite(1,'pass-1',$historyGroup,2)
        && $service->respondThreadInvite(2,'pass-2',$historyGroup,true), 'history fixture has two members');
    $postFixture = $db->prepare('INSERT INTO mucho_thread_messages(thread_id,sender_account_id,body) VALUES (?,1,?)');
    $ids = [];
    $literal = 'literal%_!\\path';
    for ($i=0; $i<65; $i++) {
        $postFixture->execute([$historyGroup, in_array($i,[5,45],true) ? $literal : 'literalXX!\\path']);
        $ids[] = (int)$db->lastInsertId();
    }
    $windowIds = static function (array $snapshot): array {
        return array_map('intval',array_column($snapshot['messages'],'id'));
    };
    $check($windowIds($service->nativeSnapshot(2,'pass-2',$historyGroup)) === array_slice($ids,-50),
        'latest history is chronological and bounded');
    $check($windowIds($service->nativeSnapshot(2,'pass-2',$historyGroup,0,$ids[0])) === array_slice($ids,1,50),
        'afterID returns the nearest 50 subsequent messages, not the newest 50');
    $check($windowIds($service->nativeSnapshot(2,'pass-2',$historyGroup,$ids[64])) === array_slice($ids,14,50),
        'beforeID returns preceding messages chronologically');
    $check($windowIds($service->nativeSnapshot(2,'pass-2',$historyGroup,0,0,$ids[30])) === array_slice($ids,6,50),
        'aroundID returns ordered context on both sides');
    foreach (['bad', str_repeat('9',32), ['1']] as $badCursor) {
        $check($http->getMessages($req(2,'pass-2','getGJThreadMessages',[
            'threadID'=>(string)$historyGroup,'beforeID'=>$badCursor
        ]))->body === '-1', 'malformed history cursor fails closed');
        $check($http->search($req(2,'pass-2','searchGJThreadMessages',[
            'threadID'=>(string)$historyGroup,'query'=>base64_encode('literal'),'beforeID'=>$badCursor
        ]))->body === '-1', 'malformed search cursor fails closed');
    }
    $matchIds = static function (array $rows): array {
        return array_map('intval',array_column($rows,'id'));
    };
    $check($matchIds($service->nativeSearch(2,'pass-2',$historyGroup,$literal,0)['rows']) === [$ids[45],$ids[5]]
        && $matchIds($service->search(2,'pass-2',$historyGroup,$literal,0)) === [$ids[45],$ids[5]],
        'search interprets percent underscore exclamation and backslash literally');
    $db->prepare('UPDATE mucho_thread_members SET last_cleared_message_id=? WHERE thread_id=? AND account_id=2')
        ->execute([$ids[20],$historyGroup]);
    $check($matchIds($service->nativeSearch(2,'pass-2',$historyGroup,$literal,0)['rows']) === [$ids[45]]
        && $matchIds($service->search(2,'pass-2',$historyGroup,$literal,0)) === [$ids[45]],
        'both searches enforce current member clear marker');
    $check($windowIds($service->nativeSnapshot(2,'pass-2',$historyGroup)) === array_slice($ids,21),
        'cleared history is excluded from all cursor windows');
    $check($service->leave(2,'pass-2',$historyGroup)
        && $service->messages(2,'pass-2',$historyGroup,0) === []
        && $service->search(2,'pass-2',$historyGroup,$literal,0) === [],
        'departed member cannot access legacy message history or search');

    // Read acknowledgement is atomic across multiple conversations, and
    // a cleared conversation must not expose old sender/time metadata.
    $readGroup = $service->create(1,'pass-1','Unread regression');
    $check($readGroup > 0 && $service->invite(1,'pass-1',$readGroup,2)
        && $service->respondThreadInvite(2,'pass-2',$readGroup,true), 'read fixture has two members');
    $postFixture->execute([$readGroup,'unread fixture']);
    $readId = (int)$db->lastInsertId();
    $getRead = static function (int $thread) use ($db): int {
        $q = $db->prepare('SELECT last_read_message_id FROM mucho_thread_members WHERE thread_id=? AND account_id=2');
        $q->execute([$thread]);
        return (int)$q->fetchColumn();
    };
    $action = new Gd2209ThreadActionService($db,new AccountAuthenticator($db));
    $check(!$action->change(2,'pass-2',0,3,$readGroup . ',' . ($readGroup+100000))
        && $getRead($readGroup) === 0 && !$db->inTransaction(),
        'invalid later thread rolls back prior read acknowledgement');
    $other = $connect($name);
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    $other->beginTransaction();
    try {
        $other->query('SELECT id FROM mucho_threads WHERE id=' . $readGroup . ' FOR UPDATE')->fetchColumn();
        $locked = false;
        try {
            $action->change(2,'pass-2',0,3,$readGroup . ',' . $dm);
        } catch (PDOException $error) {
            $locked = (int)($error->errorInfo[1] ?? 0) === 1205;
            if (!$locked) {
                throw $error;
            }
        }
        $check($locked && !$db->inTransaction() && $getRead($readGroup) === 0,
            'read acknowledgement waits for conversation lock and rolls back on timeout');
    } finally {
        $other->rollBack();
        $other = null;
    }
    $check($action->change(2,'pass-2',0,3,$readGroup . ',' . $dm)
        && $getRead($readGroup) === $readId
        && $action->change(2,'pass-2',0,3,$dm . ',' . $readGroup)
        && $getRead($readGroup) === $readId, 'reverse-order batch remains idempotent');

    $readRow = static function () use ($service,$readGroup): array {
        $page = $service->nativeThreads(2,'pass-2',0,2);
        foreach ($page['rows'] as $row) {
            if ((int)$row['id'] === $readGroup) {
                return $row;
            }
        }
        throw new RuntimeException('Missing unread fixture conversation');
    };
    $row = $readRow();
    $check((int)$row['unread_count'] === 0 && (int)$row['last_sender'] === 1
        && (int)$row['last_timestamp'] > 0 && $row['last_username'] === 'Owner',
        'read acknowledgement preserves visible latest message metadata');
    $check($action->change(2,'pass-2',$readGroup,1,''), 'member clears own conversation history');
    $row = $readRow();
    $check((int)$row['unread_count'] === 0 && $row['last_sender'] === null
        && $row['last_timestamp'] === null && $row['last_username'] === null,
        'clear history hides latest sender timestamp and username');
    $check(count($service->messages(1,'pass-1',$readGroup,0)) === 1,
        'clearing one member history preserves the peer copy');
    $postFixture->execute([$readGroup,'new visible message']);
    $freshId = (int)$db->lastInsertId();
    $row = $readRow();
    $check((int)$row['unread_count'] === 1 && (int)$row['last_sender'] === 1
        && $row['last_username'] === 'Owner', 'new message restores preview and unread count');
    $check($service->deleteOwnMessage(1,'pass-1',$readGroup,$freshId), 'sender deletes new message');
    $row = $readRow();
    $check((int)$row['unread_count'] === 0 && $row['last_sender'] === null
        && $row['last_timestamp'] === null && $row['last_username'] === null,
        'deleted visible message cannot revive cleared preview');
    $check(!$db->inTransaction(), 'read operations close transactions');

    // Authorization must be rechecked under the same locks as membership writes.
    $accessGroup = $service->create(1,'pass-1','Access regression');
    $check($accessGroup > 0 && $service->invite(1,'pass-1',$accessGroup,2)
        && $service->respondThreadInvite(2,'pass-2',$accessGroup,true)
        && $service->invite(1,'pass-1',$accessGroup,3), 'access fixture has member and pending invite');
    $rosterAllowed = static function () use ($http,$req,$accessGroup): bool {
        return $http->getMembers($req(3,'pass-3','getGJThreadMembers',[
            'threadID'=>(string)$accessGroup
        ]))->body !== '-1';
    };
    $check($rosterAllowed(), 'valid invite permits roster preview');
    $db->exec('INSERT INTO blocks(account_id,blocked_account_id) VALUES (3,1)');
    $check(!$rosterAllowed(), 'blocked invitation cannot reveal roster');
    $db->exec('DELETE FROM blocks WHERE account_id=3 AND blocked_account_id=1');
    $db->exec('UPDATE accounts SET is_banned=1 WHERE account_id=1');
    $check(!$rosterAllowed(), 'banned inviter cannot grant roster preview');
    $db->exec('UPDATE accounts SET is_banned=0 WHERE account_id=1');
    $check($rosterAllowed(), 'eligible invitation retains preview');

    $fixture = $db->prepare('INSERT INTO mucho_thread_messages(thread_id,sender_account_id,body) VALUES (?,2,?)');
    $fixture->execute([$accessGroup,'member message']);
    $accessMessage = (int)$db->lastInsertId();
    $check(!$service->deleteOwnMessage(1,'pass-1',$accessGroup,$accessMessage),
        'owner cannot delete another member message');
    $other = $connect($name);
    $db->exec('SET SESSION innodb_lock_wait_timeout=1');
    $other->beginTransaction();
    try {
        $other->query('SELECT id FROM mucho_threads WHERE id=' . $accessGroup . ' FOR UPDATE')->fetchColumn();
        $locked = false;
        try {
            $service->deleteOwnMessage(2,'pass-2',$accessGroup,$accessMessage);
        } catch (PDOException $error) {
            $locked = (int)($error->errorInfo[1] ?? 0) === 1205;
            if (!$locked) {
                throw $error;
            }
        }
        $check($locked && !$db->inTransaction()
            && (int)$db->query('SELECT COUNT(*) FROM mucho_thread_messages WHERE id=' . $accessMessage)->fetchColumn() === 1,
            'delete waits for conversation lock without mutating message on timeout');
    } finally {
        $other->rollBack();
        $other = null;
    }
    $check($mode(1,'pass-1',$accessGroup,7,'2') === '1'
        && !$service->modify(1,'pass-1',$accessGroup,'rename','Former owner')
        && !$service->modify(1,'pass-1',$accessGroup,'close'),
        'former owner loses modification rights');
    $check($mode(2,'pass-2',$accessGroup,7,'1') === '1', 'ownership restored');
    $check($mode(1,'pass-1',$accessGroup,6,'2') === '1'
        && !$service->deleteOwnMessage(2,'pass-2',$accessGroup,$accessMessage),
        'kicked sender cannot delete own previous message');
    $check((int)$db->query('SELECT COUNT(*) FROM mucho_thread_messages WHERE id=' . $accessMessage)->fetchColumn() === 1,
        'denied deletion leaves message untouched');
    $check($service->modify(1,'pass-1',$accessGroup,'rename','Access regression')
        && $service->modify(1,'pass-1',$accessGroup,'close')
        && $service->modify(1,'pass-1',$accessGroup,'close'),
        'authorized unchanged rename and repeated close are idempotent');
    $check(!$rosterAllowed() && !$service->modify(1,'pass-1',$accessGroup,'rename','Closed rename'),
        'closed group denies pending preview and rename');
    $check(count($service->members(1,'pass-1',$accessGroup)) === 1 && !$db->inTransaction(),
        'closed history remains visible to active member');

    $db->exec('DELETE FROM accounts WHERE account_id=1');
    $check(
        (int)$db->query('SELECT COUNT(*) FROM mucho_threads')->fetchColumn() === 0,
        'deleting owner cascades thread deletion'
    );
    $check(
        (int)$db->query('SELECT COUNT(*) FROM mucho_thread_messages')->fetchColumn() === 0,
        'deleting thread cascades messages'
    );
    echo "MUCHOCORE_GD_2209_THREAD_INTEGRATION_OK\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS ' . $name);
}

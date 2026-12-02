<?php
/** Disposable real MariaDB native PHP7 schema/auth/search/download test. */
declare(strict_types=1);
require dirname(__DIR__,2) . '/compat/php7/runtime.php';
require dirname(__DIR__,2) . '/compat/php7/schema.php';
require dirname(__DIR__,2) . '/compat/php7/auth.php';
require dirname(__DIR__,2) . '/compat/php7/download.php';
require dirname(__DIR__,2) . '/compat/php7/users.php';
require dirname(__DIR__,2) . '/compat/php7/levels.php';

$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$port = (int)(getenv('TEST_DB_PORT') ?: 3306);
$rootPassword = getenv('TEST_DB_ROOT_PASSWORD');
if ($rootPassword === false) {
    throw new RuntimeException('TEST_DB_ROOT_PASSWORD required');
}
$db = 'mucho_php7_native_ci';
$pdo = new PDO('mysql:host='.$host.';port='.$port.';charset=utf8mb4',
    'root',$rootPassword, [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES=>false
    ]);
$pdo->exec('DROP DATABASE IF EXISTS mucho_php7_native_ci');
$pdo->exec('CREATE DATABASE mucho_php7_native_ci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
try {
    $test = new PDO('mysql:host='.$host.';port='.$port.';dbname='.$db.';charset=utf8mb4',
        'root',$rootPassword, [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES=>false
        ]);
    mucho7_create_schema($test);
    try {
        mucho7_create_schema($test);
        throw new RuntimeException('Second install must refuse existing database tables.');
    } catch (RuntimeException $expected) {
        if (strpos($expected->getMessage(),'Expected an empty test database') === false) {
            throw $expected;
        }
    }
    $pepper = str_repeat('x',64);
    $opts = [
        'enable_accounts'=>true, 'enable_registration'=>true,
        'ip'=>'127.0.0.1','auth_pepper'=>$pepper
    ];
    $registration = mucho7_dispatch($test, '/accounts/registerGJAccount20.php',
        'POST',[
            'userName'=>'NativeP7','password'=>'LongSecret_1234',
            'email'=>'nativep7@example.invalid'
        ],$opts);
    if ($registration !== '1') {
        throw new RuntimeException('Registration failed: '.$registration);
    }
    $login = mucho7_dispatch($test,'/accounts/loginGJAccount20.php','POST',[
        'userName'=>'NativeP7','password'=>'LongSecret_1234'
    ], $opts);
    if ($login !== '1,1') {
        throw new RuntimeException('Login failed: '.$login);
    }
    $songUrl='https://fixture.invalid/music/example.mp3?v=1&cache=yes';
    $test->prepare('INSERT INTO songs(id,name,author_name,size,download_url) VALUES(700,?,?,?,?)')
        ->execute(array(' Native song ', ' Native artist ',1.25,$songUrl));
    $expectedSong='1~|~700~|~2~|~Native song~|~3~|~0~|~4~|~Native artist~|~5~|~1.25~|~6~|~~|~10~|~'.rawurlencode($songUrl).'~|~7~|~~|~8~|~0';
    if (mucho7_dispatch($test,'/database/getGJSongInfo.php','POST',array('songID'=>'700'),$opts)!==$expectedSong) {
        throw new RuntimeException('Native PHP7 song metadata is not safely encoded.');
    }
    $insert = $test->prepare(
        "INSERT INTO levels
         (account_id,name,description,level_data,game_version,level_version,
          difficulty,likes,stars,song_id)
         VALUES (1,'Native Level','Hello','kS1,1,2;',22,1,3,12,4,700)"
    );
    $insert->execute();
    $list = mucho7_dispatch($test,'/database/getGJLevels21.php','POST',[
        'gameVersion'=>'22','binaryVersion'=>'51',
        'type'=>'0','page'=>'0','str'=>'Native'
    ], $opts);
    if (strpos($list,'Native Level') === false || strpos($list,':62:') === false) {
        throw new RuntimeException('Search did not return 2.209-native level wire.');
    }
    if (strpos($list,$expectedSong)===false) {
        throw new RuntimeException('Native song lookup and level music metadata differ.');
    }
    $download = mucho7_dispatch($test,'/database/downloadGJLevel22.php','POST',[
        'gameVersion'=>'22','binaryVersion'=>'51','levelID'=>'1'
    ], $opts);
    if (strpos($download,':62:') === false || substr_count($download,'#') !== 2) {
        throw new RuntimeException('Download did not return 2.209-native level wire.');
    }
    $profile = mucho7_dispatch($test, '/database/getGJUserInfo20.php', 'POST',
        ['targetAccountID'=>'1', 'gameVersion'=>'22', 'binaryVersion'=>'51'], $opts);
    if (strpos($profile, '1:NativeP7:2:1:13:0') !== 0 ||
        strpos($profile, ':16:1:31:0') === false) {
        throw new RuntimeException('Native PHP7 public profile is unavailable.');
    }
    $viewerWithoutAuth = mucho7_dispatch($test,
        '/database/getGJUserInfo20.php', 'POST',
        ['targetAccountID'=>'1', 'accountID'=>'1', 'gameVersion'=>'22'], $opts);
    if ($viewerWithoutAuth !== '-1') {
        throw new RuntimeException('PHP7 public profile must not impersonate viewers.');
    }
    $found = mucho7_dispatch($test, '/database/getGJUsers20.php', 'POST',
        ['str'=>'NativeP7', 'page'=>'0', 'gameVersion'=>'22'], $opts);
    if (strpos($found, '1:NativeP7:2:1') !== 0 ||
        substr($found, -7) !== '#1:0:10') {
        throw new RuntimeException('Native PHP7 user search returned invalid wire.');
    }
    // The standalone public fallback must agree with the full core's
    // eligibility rules without requiring optional modern profile columns.
    $test->exec('UPDATE profiles SET stars=100 WHERE account_id=1');
    $top = mucho7_dispatch($test, '/database/getGJScores20.php', 'POST',
        ['type'=>'top'], $opts);
    if (strpos($top, '1:NativeP7:2:1:13:0') !== 0) {
        throw new RuntimeException('Native PHP7 top leaderboard is unavailable.');
    }
    $test->exec('UPDATE profiles SET stars=10000001 WHERE account_id=1');
    if (mucho7_public_leaderboard($test,array('type'=>'top')) !== '-1') {
        throw new RuntimeException('Out-of-range stars must not enter the public top.');
    }
    $test->exec('UPDATE profiles SET stars=0,creator_points=3 WHERE account_id=1');
    if (mucho7_public_leaderboard($test,array('type'=>'top')) !== '-1' ||
        strpos(mucho7_public_leaderboard($test,array('type'=>'creators')),'1:NativeP7:') !== 0) {
        throw new RuntimeException('Zero-star profiles cannot rank in top but can rank as creators.');
    }
    $test->exec('UPDATE profiles SET stars=100,creator_points=0 WHERE account_id=1');
    if (mucho7_public_leaderboard($test,array('type'=>'creators')) !== '-1') {
        throw new RuntimeException('Zero creator points must not enter the creator top.');
    }
    $privateTop = mucho7_dispatch($test, '/database/getGJScores20.php',
        'POST', ['type'=>'friends', 'accountID'=>'1'], $opts);
    if ($privateTop !== '-1') {
        throw new RuntimeException('Credentialled/friend leaderboard leaked.');
    }
    // Simulate importing a password-only account from an older database.
    $test->exec("UPDATE accounts SET gjp2_hash='' WHERE account_id=1");
    $digest=sha1('LongSecret_1234'.'mI29fmAnxgTs');
    if (mucho7_login($test,array('userName'=>'NativeP7','gjp2'=>$digest),'192.0.2.1',$pepper)!=='-1') {
        throw new RuntimeException('Missing GJP2 must not authenticate before verified backfill.');
    }
    if (mucho7_login($test,array('userName'=>'NativeP7','password'=>'wrong-password'),'192.0.2.2',$pepper)!=='-1'
        || $test->query('SELECT gjp2_hash FROM accounts WHERE account_id=1')->fetchColumn()!=='') {
        throw new RuntimeException('Incorrect password must never backfill GJP2.');
    }
    if (mucho7_login($test,array('userName'=>'NativeP7','password'=>'LongSecret_1234'),'192.0.2.3',$pepper)!=='1,1') {
        throw new RuntimeException('Imported account plaintext login failed.');
    }
    $stored=(string)$test->query('SELECT gjp2_hash FROM accounts WHERE account_id=1')->fetchColumn();
    if (!password_verify($digest,$stored) || !mucho7_authenticate($test,1,$digest)) {
        throw new RuntimeException('Backfilled GJP2 must authenticate subsequent endpoints.');
    }
    if (mucho7_login($test,array('userName'=>'NativeP7','gjp2'=>$digest),'192.0.2.4',$pepper)!=='1,1'
        || $test->query('SELECT gjp2_hash FROM accounts WHERE account_id=1')->fetchColumn()!==$stored) {
        throw new RuntimeException('GJP2 login must not rotate existing credentials.');
    }
    $test->exec("UPDATE accounts SET gjp2_hash='' WHERE account_id=1");
    $test->exec("CREATE TRIGGER native_backfill_failure BEFORE UPDATE ON accounts FOR EACH ROW
        BEGIN IF NEW.gjp2_hash <> OLD.gjp2_hash THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture backfill failure'; END IF; END");
    try {
        if (mucho7_login($test,array('userName'=>'NativeP7','password'=>'LongSecret_1234'),'192.0.2.5',$pepper)!=='1,1'
            || $test->query('SELECT gjp2_hash FROM accounts WHERE account_id=1')->fetchColumn()!=='') {
            throw new RuntimeException('Failed optional GJP2 backfill must preserve successful login.');
        }
    } finally {
        $test->exec('DROP TRIGGER native_backfill_failure');
    }
    echo "PHP7_NATIVE_REAL_MARIADB_SCHEMA_AUTH_LEVELS_USERS_OK\n";
} finally {
    $pdo->exec('DROP DATABASE IF EXISTS mucho_php7_native_ci');
}

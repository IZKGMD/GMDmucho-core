<?php

declare(strict_types=1);

$compiled = in_array('--compiled', $argv, true);
require dirname(__DIR__, 2) . ($compiled ? '/compat/php7/domain.php' : '/vendor/autoload.php');

use MuchoCore\Level\LevelRepository;
use MuchoCore\Protocol\GdLevelListEncoder;

// A real isolated MariaDB test verifies level search, wire metadata and
// absence of large level_data blobs in list results (download unchanged).
if (getenv('TEST_DB_HOST') !== '127.0.0.1'
    || !(getenv('TEST_DB_ROOT_PASSWORD') ?: false)) {
    throw new RuntimeException('Only run this test against isolated local CI MariaDB.');
}
$root = new PDO(
    'mysql:host=127.0.0.1;port=' . (getenv('TEST_DB_PORT') ?: '3306') . ';charset=utf8mb4',
    'root',
    (string)getenv('TEST_DB_ROOT_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
$name = 'mc_listperf_' . bin2hex(random_bytes(5));
$root->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4');
try {
    $db = new PDO(
        'mysql:host=127.0.0.1;port=' . (getenv('TEST_DB_PORT') ?: '3306')
            . ';dbname=' . $name . ';charset=utf8mb4',
        'root', (string)getenv('TEST_DB_ROOT_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $db->exec('CREATE TABLE accounts (
        account_id BIGINT UNSIGNED PRIMARY KEY,
        username VARCHAR(30) NOT NULL
    )');
    $db->exec('CREATE TABLE profiles (
        account_id BIGINT UNSIGNED PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        UNIQUE KEY uq_fixture_user (user_id)
    )');
    $db->exec('CREATE TABLE songs (
        id BIGINT UNSIGNED PRIMARY KEY,
        name VARCHAR(64) NOT NULL,
        author_id INT NOT NULL DEFAULT 0,
        author_name VARCHAR(64) NOT NULL DEFAULT "",
        size DECIMAL(10,2) NOT NULL DEFAULT 0,
        download_url VARCHAR(255) NOT NULL DEFAULT "",
        youtube_video_id VARCHAR(32) NOT NULL DEFAULT "",
        youtube_channel_id VARCHAR(32) NOT NULL DEFAULT "",
        is_verified TINYINT NOT NULL DEFAULT 1
    )');
    $db->exec('CREATE TABLE levels (
        level_id BIGINT UNSIGNED PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(64) NOT NULL,
        description TEXT NOT NULL,
        level_data LONGTEXT NOT NULL,
        level_version INT NOT NULL DEFAULT 1,
        game_version INT NOT NULL DEFAULT 22,
        length INT NOT NULL DEFAULT 1,
        difficulty INT NOT NULL DEFAULT 30,
        downloads INT NOT NULL DEFAULT 5,
        likes INT NOT NULL DEFAULT 3,
        audio_track INT NOT NULL DEFAULT 0,
        demon INT NOT NULL DEFAULT 0,
        demon_difficulty INT NOT NULL DEFAULT 0,
        auto_level INT NOT NULL DEFAULT 0,
        stars INT NOT NULL DEFAULT 5,
        featured INT NOT NULL DEFAULT 0,
        epic INT NOT NULL DEFAULT 0,
        object_count INT NOT NULL DEFAULT 100,
        original_level_id BIGINT NOT NULL DEFAULT 0,
        two_player INT NOT NULL DEFAULT 0,
        coins INT NOT NULL DEFAULT 1,
        coins_verified INT NOT NULL DEFAULT 1,
        requested_stars INT NOT NULL DEFAULT 5,
        ldm INT NOT NULL DEFAULT 0,
        song_id BIGINT NOT NULL DEFAULT 0,
        is_deleted INT NOT NULL DEFAULT 0,
        is_unlisted INT NOT NULL DEFAULT 0,
        unlisted2 INT NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    )');
    $db->exec("INSERT INTO accounts VALUES (2, 'Creator')");
    $db->exec('INSERT INTO profiles VALUES (2,222)');
    $row = $db->prepare(
        'INSERT INTO levels(level_id,account_id,name,description,level_data,downloads)
         VALUES (:id,2,:name,:description,:body,:downloads)'
    );
    for ($i = 1; $i <= 12; $i++) {
        $row->execute([
            'id' => $i,
            'name' => 'Level ' . $i,
            'description' => 'Normal description',
            'body' => str_repeat('x', 262144),
            'downloads' => $i,
        ]);
    }
    $repo = new LevelRepository($db);
    $result = $repo->search(1, '', 22, 0, 10, 0, []);
    if ($result['total'] !== 12 || count($result['levels']) !== 10
        || (int)$result['levels'][0]['level_id'] !== 12) {
        throw new RuntimeException('Search ordering/total regression.');
    }
    foreach ($result['levels'] as $level) {
        if (array_key_exists('level_data', $level) || array_key_exists('level_info', $level)) {
            throw new RuntimeException('Full editor payload leaked into metadata listing.');
        }
        if ($level['description'] !== 'Normal description'
            || (int)$level['user_id'] !== 222) {
            throw new RuntimeException('Metadata projection missing required fields.');
        }
    }
    $wire = (new GdLevelListEncoder())->encode($result['levels'], 12, 0, 10, 22);
    if (!str_contains($wire, 'Level 12')
        || !str_contains($wire, base64_encode('Normal description'))
        || !str_contains($wire, '#12:0:10#')) {
        throw new RuntimeException('Client list wire regressed after projection optimization.');
    }

    // JSON catalog can opt out of the count while retaining the same ordering
    // and visibility. The separately pinned PHP 7 runtime uses exact totals.
    if (!$compiled) {
        $fast = $repo->search(1, '', 22, 0, 11, includeTotal: false);
        $tail = $repo->search(1, '', 22, 10, 11, includeTotal: false);
        $empty = $repo->search(1, '', 22, 20, 11, includeTotal: false);
        if ($fast['total'] !== null || $tail['total'] !== null || $empty['total'] !== null
            || array_map('intval', array_column($fast['levels'], 'level_id')) !== range(12, 2)
            || array_map('intval', array_column($tail['levels'], 'level_id')) !== [2, 1]
            || $empty['levels'] !== []
            || $repo->search(1, '', 22, 10, 10)['total'] !== 12) {
            throw new RuntimeException('Count-free pagination changed ordering or exact-count defaults.');
        }
        echo "PASS count-free catalog lookahead and exact-count compatibility\n";
    }

    if (!$compiled) {
        $db->exec('UPDATE levels SET is_unlisted=1 WHERE level_id=11');
        $db->exec('UPDATE levels SET is_deleted=1 WHERE level_id=9');
        $db->exec('UPDATE levels SET game_version=23 WHERE level_id=7');
        try {
            $cursor = 0;
            $seen = [];
            do {
                $batch = $repo->search(4, '', 22, 0, 4, includeTotal: false, beforeId: $cursor);
                if ($batch['total'] !== null) {
                    throw new RuntimeException('Cursor scan unexpectedly returned an exact count.');
                }
                $ids = array_map('intval', array_column($batch['levels'], 'level_id'));
                $pageIds = array_slice($ids, 0, 3);
                $seen = array_merge($seen, $pageIds);
                $cursor = count($ids) > 3 ? end($pageIds) : null;
            } while ($cursor !== null);
            if ($seen !== [12, 10, 8, 6, 5, 4, 3, 2, 1]) {
                throw new RuntimeException('Cursor scan skipped, duplicated or leaked a level.');
            }
            $empty = $repo->search(4, '', 22, 0, 4, includeTotal: false, beforeId: 1);
            if ($empty !== ['levels' => [], 'total' => null]) {
                throw new RuntimeException('Cursor below first ID must return no rows.');
            }
        } finally {
            $db->exec('UPDATE levels SET is_unlisted=0,is_deleted=0,game_version=22 WHERE level_id IN (7,9,11)');
        }
        echo "PASS cursor pagination visibility, ordering, version ceiling and exhaustion\n";
    }

    // Type=5 numeric search retains both legacy user and account ID semantics.
    $byUser = $repo->search(5, '222', 22, 0, 10, 0, []);
    if ($byUser['total'] !== 12 || count($byUser['levels']) !== 10) {
        throw new RuntimeException('User-ID search count changed when removing joins.');
    }

    // The same numeric input may match one legacy user ID and another
    // account ID. Both creators must remain in the exact count and page.
    $db->exec("INSERT INTO accounts VALUES (222,'Collision'),(333,'NoProfile')");
    $db->exec('INSERT INTO profiles VALUES (222,444)');
    $db->exec("INSERT INTO levels(level_id,account_id,name,description,level_data,created_at)
        VALUES (101,222,'Collision','', '', '2026-01-02 00:00:00'),
               (102,333,'No profile','', '', '2026-01-02 00:00:00'),
               (103,222,'Hidden','', '', '2026-01-02 00:00:00'),
               (104,2,'Deleted','', '', '2026-01-02 00:00:00'),
               (105,2,'Future','', '', '2026-01-02 00:00:00')");
    $db->exec('UPDATE levels SET unlisted2=1 WHERE level_id=103');
    $db->exec('UPDATE levels SET is_deleted=1 WHERE level_id=104');
    $db->exec('UPDATE levels SET game_version=23 WHERE level_id=105');
    $db->exec('CREATE INDEX idx_fixture_creator ON levels(account_id,is_deleted,is_unlisted,unlisted2)');
    $collision = $repo->search(5,'222',22,0,10);
    $last = $repo->search(5,'222',22,10,10);
    $ids = array_map('intval',array_column(array_merge($collision['levels'],$last['levels']),'level_id'));
    sort($ids);
    if ($collision['total']!==13 || $last['total']!==13 || count($ids)!==13 ||
        $ids!==array_merge(range(1,12),[101])) {
        throw new RuntimeException('Creator ID collision or pagination regression.');
    }
    $missing = $repo->search(5,'333',22,0,1);
    if ($missing['total']!==1 || (int)$missing['levels'][0]['level_id']!==102 ||
        (int)$missing['levels'][0]['user_id']!==333) {
        throw new RuntimeException('Creator without profile must remain searchable.');
    }
    $self = $repo->search(5,'2',22,0,10);
    if ($self['total']!==12) {
        throw new RuntimeException('Account-only creator search changed.');
    }
    $db->exec('DELETE FROM levels WHERE level_id>=101');
    $db->exec('DELETE FROM profiles WHERE account_id=222');
    $db->exec('DELETE FROM accounts WHERE account_id IN (222,333)');
    echo "PASS creator search collision, visibility, missing profile and exact count\n";

    (require dirname(__DIR__, 2) . '/database/migrations/20260929_001_content_packs.php')($db);
    $db->exec("INSERT INTO mucho_gauntlets (id,name,level1,level2,level3,level4,level5)
        VALUES (2,'Fixture',4,8,2,7,1)");
    $gauntlet = $repo->search(0, '', 22, 0, 10, 0, ['gauntlet' => '2']);
    if (array_map('intval', array_column($gauntlet['levels'], 'level_id')) !== [4, 8, 2, 7, 1]) {
        throw new RuntimeException('Gauntlet levels must follow the configured order.');
    }
    $gauntletWire = (new GdLevelListEncoder())->encode($gauntlet['levels'], 5, 0, 10, 22, 51);
    $gauntletRecords = explode('|', explode('#', $gauntletWire, 2)[0]);
    $readFields = static function (string $record): array {
        $parts = explode(':', $record);
        if (count($parts) % 2 !== 0) {
            throw new RuntimeException('Malformed level record.');
        }
        $fields = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            if (isset($fields[$parts[$i]])) {
                throw new RuntimeException('Duplicate level record key.');
            }
            $fields[$parts[$i]] = $parts[$i + 1];
        }
        return $fields;
    };
    if (count($gauntletRecords) !== 5) {
        throw new RuntimeException('Gauntlet response must include all five records.');
    }
    foreach ($gauntletRecords as $record) {
        $fields = $readFields($record);
        if (($fields[44] ?? null) !== '1' || !isset($fields[62], $fields[63])) {
            throw new RuntimeException('Every Gauntlet level needs its own progress marker and 2.209 timestamps.');
        }
    }
    foreach (explode('|', explode('#', $wire, 2)[0]) as $record) {
        if (isset($readFields($record)[44])) {
            throw new RuntimeException('Ordinary search must not contain a Gauntlet marker.');
        }
    }
    if ($repo->search(0, '', 22, 0, 10, 0, ['gauntlet' => '999'])['total'] !== 0) {
        throw new RuntimeException('Regular and unknown Gauntlet searches must stay separate.');
    }
    foreach (['bad', '2junk', ['2'], -2, '999'] as $invalidGauntlet) {
        $invalid = $repo->search(0, '', 22, 0, 10, 0, ['gauntlet' => $invalidGauntlet]);
        if ($invalid !== ['levels' => [], 'total' => 0]) {
            throw new RuntimeException('Invalid Gauntlet must never fall back to ordinary levels.');
        }
    }
    foreach (['0', 0, ''] as $ordinaryFlag) {
        $ordinary = $repo->search(0, '', 22, 0, 10, 0, ['gauntlet' => $ordinaryFlag]);
        if ($ordinary['total'] !== 12 || count($ordinary['levels']) !== 10 ||
            array_key_exists('is_gauntlet', $ordinary['levels'][0])) {
            throw new RuntimeException('Empty Gauntlet flag must preserve ordinary search.');
        }
    }
    $db->exec('UPDATE mucho_gauntlets SET enabled=0 WHERE id=2');
    if ($repo->search(0, '', 22, 0, 10, 0, ['gauntlet'=>'2']) !== ['levels'=>[], 'total'=>0]) {
        throw new RuntimeException('Disabled Gauntlet must return no levels.');
    }
    $db->exec('UPDATE mucho_gauntlets SET enabled=1 WHERE id=2');
    echo "PASS Gauntlet projection, invalid IDs, disabled packs and ordinary search\n";
    // Insane and Demon share a stored difficulty. Only the ordinary level is returned.
    $db->exec('UPDATE levels SET difficulty=6,epic=2 WHERE level_id=1');
    $db->exec('UPDATE levels SET difficulty=6,demon=1,epic=3 WHERE level_id=2');
    foreach ([['diff' => '5'], ['diff' => '50'], ['legendary' => '1']] as $filter) {
        $matches = $repo->search(0, '', 22, 0, 10, 0, $filter);
        if (array_map('intval', array_column($matches['levels'], 'level_id')) !== [1]) {
            throw new RuntimeException('Insane or Legendary search returned the wrong levels.');
        }
    }
    $mythic = $repo->search(0, '', 22, 0, 10, 0, ['mythic' => '1']);
    if (array_map('intval', array_column($mythic['levels'], 'level_id')) !== [2]) {
        throw new RuntimeException('Mythic search returned the wrong levels.');
    }
    // Different award categories must form a single OR group while all
    // other filters (including visibility and game version) still apply.
    $db->exec('UPDATE levels SET length=0 WHERE level_id=1');
    $db->exec('UPDATE levels SET featured=1 WHERE level_id=3');
    $db->exec('UPDATE levels SET epic=1,length=0 WHERE level_id=4');
    $db->exec('UPDATE levels SET auto_level=1,difficulty=6,length=0 WHERE level_id=5');
    $db->exec('UPDATE levels SET epic=1,is_deleted=1,length=0 WHERE level_id=6');
    $db->exec('UPDATE levels SET epic=2,is_unlisted=1,length=0 WHERE level_id=7');
    $db->exec('UPDATE levels SET epic=3,unlisted2=1,length=0 WHERE level_id=8');
    $db->exec('UPDATE levels SET featured=1,game_version=23,length=0 WHERE level_id=9');
    $checkIds = static function (array $result, array $expected, int $total, string $label): void {
        if (array_map('intval', array_column($result['levels'], 'level_id')) !== $expected
            || $result['total'] !== $total) {
            throw new RuntimeException('Level filter regression: ' . $label);
        }
        echo 'PASS ' . $label . PHP_EOL;
    };
    $awards = ['featured'=>'1','epic'=>'1','legendary'=>'1','mythic'=>'1'];
    $checkIds($repo->search(0, '', 22, 0, 10, 0, $awards), [4,3,2,1], 4,
        'award union respects visibility and supported game version');
    $checkIds($repo->search(0, '', 22, 2, 2, 0, $awards), [2,1], 4,
        'award union preserves exact pagination count');
    $checkIds($repo->search(0, '', 22, 0, 10, 0, ['legendary'=>'1','mythic'=>'1']), [2,1], 2,
        'mutually exclusive epic tiers can be selected together');
    $checkIds($repo->search(0, '', 22, 0, 10, 0, $awards + ['len'=>'0']), [4,1], 2,
        'award union still intersects with Tiny filter');
    $checkIds($repo->search(0, '', 22, 0, 10, 0, ['len'=>'0']), [5,4,1], 3,
        'zero length is a valid Tiny category');
    $checkIds($repo->search(0, '', 22, 0, 10, 0, ['len'=>'0,1']), [12,11,10,5,4,3,2,1], 8,
        'Tiny and Short can be selected together');
    $checkIds($repo->search(0, '', 22, 0, 10, 0, ['diff'=>'5']), [1], 1,
        'normal difficulty excludes auto and demon');
    $checkIds($repo->search(0, '', 22, 0, 10, 0, ['diff'=>'-3']), [5], 1,
        'Auto filter still selects auto levels');
    foreach (['', 'not-a-user', '0'] as $invalidUser) {
        $checkIds($repo->search(5, $invalidUser, 22, 0, 10), [], 0,
            'invalid user search does not fall back to global levels: ' . $invalidUser);
    }
    $checkIds($repo->search(10, '0', 22, 0, 10), [], 0,
        'zero remains invalid as a pack level ID');
    // Rotations may reuse a level. The archive must count unique visible
    // levels and must not publish future or disabled schedules.
    $db->exec("CREATE TABLE mucho_daily_rotation (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(12) NOT NULL, level_id BIGINT UNSIGNED NOT NULL,
        enabled TINYINT NOT NULL DEFAULT 1,
        starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL,
        KEY idx_rotation(kind,enabled,starts_at,level_id)
    )");
    $rotation = $db->prepare("INSERT INTO mucho_daily_rotation
        (kind,level_id,enabled,starts_at,ends_at)
        VALUES (?,?,?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY),
                       DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY))");
    foreach ([21=>'daily',22=>'weekly',23=>'event'] as $type=>$kind) {
        foreach ([[1,1,-7,-6],[2,1,-3,-2],[1,1,-1,1],[3,1,-1,1],
                  [4,1,1,2],[5,0,-1,1],[6,1,-1,1],[7,1,-1,1],
                  [8,1,-1,1],[9,1,-1,1],[999,1,-1,1]] as $fixture) {
            $rotation->execute(array_merge([$kind],$fixture));
        }
        $checkIds($repo->search($type,'',22,0,10),[3,1,2],3,
            $kind . ' archive contains unique started public levels only');
        $checkIds($repo->search($type,'',22,0,2),[3,1],3,
            $kind . ' first page has exact unique total');
        $checkIds($repo->search($type,'',22,2,2),[2],3,
            $kind . ' second page does not repeat a rotated level');
        $checkIds($repo->search($type,'',22,3,2),[],3,
            $kind . ' offset past archive retains exact total');
    }
    // New PHP 8 search modes are tested independently of the pinned PHP7
    // build. Do not claim native game or PHP7 certification from this fixture.
    if (!$compiled) {
        $db->exec('CREATE TABLE mucho_level_lists (
            list_id BIGINT UNSIGNED PRIMARY KEY,
            level_ids TEXT NOT NULL
        )');
        $db->exec("INSERT INTO mucho_level_lists VALUES (1,'3,2,7,8,6,9'),(3,''),(20,'2,1,2')");
        $checkIds($repo->search(25,'1',22,0,10),[3,2],2,
            'server list resolves only visible supported members in list order');
        $checkIds($repo->search(25,'20',22,0,1),[2],2,
            'server list deduplicates members with exact count');
        $checkIds($repo->search(25,'20',22,1,1),[1],2,
            'server list second page preserves stored order');
        foreach (['2','3','1,2','999','0','18446744073709551615'] as $missingList) {
            $checkIds($repo->search(25,$missingList,22,0,10),[],0,
                'missing or malformed server list cannot resolve a level: ' . $missingList);
        }
        $checkIds($repo->search(26,'1',22,0,10),[1],1,
            'single local level does not resolve a colliding server list ID');
        $checkIds($repo->search(26,'7,3,7,8,6,9,1',22,0,10),[7,3,1],3,
            'local list preserves order, deduplication and existing direct-ID visibility');
        foreach (['1,bad','1,0','1,,2','18446744073709551615',
                  implode(',',range(1,101))] as $invalidLocal) {
            $checkIds($repo->search(26,$invalidLocal,22,0,10),[],0,
                'malformed or overlong local list has no fallback');
        }
        $service = new MuchoCore\Level\LevelService(
            $repo, new GdLevelListEncoder(), new MuchoCore\Cache\NullCache()
        );
        $longList = implode(',',array_merge([3,1],range(1000,1030)));
        $longWire = $service->getLevels([
            'type'=>'26','str'=>$longList,'gameVersion'=>'22','binaryVersion'=>'51',
        ]);
        if (strlen($longList) <= 100 || !str_contains($longWire,'#2:0:10#')) {
            throw new RuntimeException('Valid long local list was rejected by the service.');
        }
        echo "PASS local list exceeds text search length without exceeding ID count limit\n";

        foreach (['','0','invalid'] as $emptyCompleted) {
            $checkIds($repo->search(0,'',22,0,10,0,[
                'onlyCompleted'=>'1','completedLevels'=>$emptyCompleted,
            ]),[],0,'only-completed with no valid IDs returns no levels');
        }
        $checkIds($repo->search(0,'',22,0,10,0,[
            'onlyCompleted'=>'1','completedLevels'=>'1,3,6,7,8,9',
        ]),[3,1],2,'completion filter cannot bypass visibility or version');
        $uncompleted = $repo->search(0,'',22,0,10,0,['uncompleted'=>'1']);
        if ($uncompleted !== $repo->search(0,'',22,0,10)) {
            throw new RuntimeException('Empty uncompleted filter should retain all visible levels.');
        }
        echo "PASS empty uncompleted filter preserves public search\n";

        $db->exec('UPDATE levels SET length=5 WHERE level_id IN (1,6,7,8,9)');
        $checkIds($repo->search(29,'',22,0,10),[1],1,
            'bonus search selects only visible compatible platformers');
        $db->exec('UPDATE levels SET length=0 WHERE level_id IN (1,6,7,8,9)');
        foreach ([24,31,999] as $unsupported) {
            $checkIds($repo->search($unsupported,'',22,0,10),[],0,
                'unsupported search type never falls back to recent levels');
        }

        $db->exec('DELETE FROM mucho_daily_rotation');
        foreach ([32=>'daily',33=>'weekly',34=>'event'] as $type=>$kind) {
            foreach ([[1,1,-9,-8],[2,1,-7,-6],[2,1,-5,-4]] as $fixture) {
                $rotation->execute(array_merge([$kind],$fixture));
            }
            $secondId = (int)$db->lastInsertId();
            $rotation->execute([$kind,3,1,-3,-2]);
            $thirdId = (int)$db->lastInsertId();
            foreach ([[1,1,-1,1],[4,1,1,2],[5,1,-2,1],
                      [6,1,-7,-6],[7,1,-7,-6],[8,1,-7,-6],
                      [9,1,-7,-6],[4,0,-7,-6],[999,1,-7,-6]] as $fixture) {
                $rotation->execute(array_merge([$kind],$fixture));
            }
            $archive = $repo->search($type,'',22,0,10);
            $checkIds($archive,[3,2],2,
                $kind . ' completed archive excludes active reused, overlapping, future, hidden and disabled levels');
            $checkIds($repo->search($type,'',22,0,1),[3],2,
                $kind . ' archive first page exact count');
            $checkIds($repo->search($type,'',22,1,1),[2],2,
                $kind . ' archive second page exact count');
            $idOffset = [32=>0,33=>100001,34=>200001][$type];
            if (array_map('intval',array_column($archive['levels'],'timely_id'))
                !== [$thirdId+$idOffset,$secondId+$idOffset]) {
                throw new RuntimeException('Wrong timely rotation identity: ' . $kind);
            }
            $encoded = (new GdLevelListEncoder())->encode($archive['levels'],2,0,10,22,51);
            $records = explode('|',explode('#',$encoded,2)[0]);
            if (($readFields($records[0])[65] ?? '') !== (string)($thirdId+$idOffset)
                || ($readFields($records[1])[65] ?? '') !== (string)($secondId+$idOffset)) {
                throw new RuntimeException('Missing or incorrect archive wire key 65: ' . $kind);
            }
            $oldWire = (new GdLevelListEncoder())->encode($archive['levels'],2,0,10,22,47);
            if (isset($readFields(explode('|',explode('#',$oldWire,2)[0])[0])[65])) {
                throw new RuntimeException('Timely archive field leaked into legacy wire.');
            }
            $db->prepare('UPDATE mucho_daily_rotation SET enabled=0 WHERE kind=? AND ends_at>UTC_TIMESTAMP()')
                ->execute([$kind]);
            $checkIds($repo->search($type,'',22,0,10),[3,2,1],3,
                $kind . ' archive remains accessible when no current rotation exists');
        }
    }

    // Admin and in-game rating paths historically store different difficulty
    // representations. Both must remain searchable without rewriting old rows.
    $db->exec('UPDATE levels SET difficulty=0');
    $ratingFixture = $db->prepare('UPDATE levels SET difficulty=? WHERE level_id=?');
    foreach (range(1,5) as $category) {
        $ratingFixture->execute([$category+1,1]);
        $ratingFixture->execute([$category*10,3]);
        $ratingFixture->execute([$category*10,2]); // demon
        $ratingFixture->execute([$category+1,5]); // auto
        foreach ([(string)$category,(string)($category*10)] as $selector) {
            $checkIds($repo->search(0,'',22,0,10,0,['diff'=>$selector]),[3,1],2,
                'both rating representations match difficulty ' . $selector);
        }
    }
    $ratingFixture->execute([10,4]);
    $checkIds($repo->search(0,'',22,0,10,0,['diff'=>'1,5']),[4,3,1],3,
        'combined difficulty search counts mixed storage without duplicates');
    echo "MUCHOCORE_LEVEL_LIST_PERF_OK\n";
} finally {
    $root->exec('DROP DATABASE IF EXISTS ' . $name);
}

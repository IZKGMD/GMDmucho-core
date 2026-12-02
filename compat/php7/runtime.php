<?php
/**
 * Experimental PHP 7.0+ native MuchoCore endpoint runtime.
 * Uses its own PDO connection and the existing MuchoCore SQL schema.
 *
 * Not a full core: social, moderation and admin are still pending.
 * Authentication and writes require explicit configuration switches.
 *
 * This code MUST NOT include modern src/ classes or Composer dependencies.
 */
declare(strict_types=1);

function mucho7_mount_uri($uri, $scriptName)
{
    // Apache preserves REQUEST_URI when /mc/... is rewritten to public/php7.php.
    $scriptDirectory = rtrim(str_replace('\\', '/', dirname((string)$scriptName)), '/.');
    $mounts = array($scriptDirectory);
    if (substr($scriptDirectory, -7) === '/public') {
        $mounts[] = substr($scriptDirectory, 0, -7);
    }
    foreach ($mounts as $mount) {
        if ($mount !== '' && ($uri === $mount || strpos($uri, $mount . '/') === 0)) {
            return substr($uri, strlen($mount)) ?: '/';
        }
    }
    return $uri;
}

function mucho7_path($uri)
{
    $path = parse_url((string)$uri, PHP_URL_PATH);
    if (!is_string($path)) {
        return '/';
    }
    $path = strtolower(preg_replace('~/+~', '/', $path));
    $path = '/' . ltrim($path, '/');
    while (preg_match('~^/(database|accounts|api|a)(/|$)~', $path)) {
        $path = preg_replace('~^/(database|accounts|api|a)(?=/|$)~', '', $path, 1);
        $path = '/' . ltrim($path, '/');
    }
    return rtrim(preg_replace('~\.php$~', '', $path), '/') ?: '/';
}

function mucho7_number($value, $default, $max)
{
    if (!is_scalar($value) || !preg_match('/^\d{1,10}$/D', (string)$value)) {
        return $default;
    }
    return min($max, (int)$value);
}

function mucho7_field($value, $limit)
{
    if (!is_scalar($value)) {
        return '';
    }
    $value = str_replace(array("\0", "\r", "\n", ':', '|', '#', '~'), '', (string)$value);
    return substr($value, 0, $limit);
}

function mucho7_username($value)
{
    $name = trim((string)$value);
    $name = preg_replace('/[\x00-\x1F\x7F:|#~]/', '', $name);
    $name = substr($name, 0, 20);
    return $name !== '' ? $name : 'Player';
}

function mucho7_epoch($value)
{
    if (!is_string($value) || trim($value) === '') {
        return 0;
    }
    try {
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return max(0, $date->getTimestamp());
    } catch (Exception $e) {
        return 0;
    }
}

/**
 * Keep the standalone PHP 7.0 search output in parity with PHP 8's GD song
 * metadata without pulling in Composer or the PHP 8-only application classes.
 */
function mucho7_song_label($value)
{
    $label = mucho7_field(trim((string)$value), 128);
    return $label !== '' ? $label : 'Player';
}

function mucho7_song_download_url($value)
{
    $candidate = trim((string)$value);
    if ($candidate === '' || strlen($candidate) > 2048 ||
        preg_match('/[\\x00-\\x20\\x7F]/', $candidate)) {
        return '';
    }
    $url = rawurldecode($candidate);
    $parts = parse_url($url);
    if (!is_array($parts) ||
        !in_array(strtolower(isset($parts['scheme']) ? (string)$parts['scheme'] : ''), array('https', 'http'), true) ||
        empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
        preg_match('/[\\r\\n#~|]/', $url)) {
        return '';
    }
    return preg_match('~^https?%3A%2F%2F~iD', $candidate) === 1
        ? $candidate : rawurlencode($candidate);
}

/** Adapted byte-for-byte field order from GdLevelListEncoder for GD 2.2/2.209. */
function mucho7_encode_levels($levels, $total, $offset, $gameVersion, $binaryVersion)
{
    if (!$levels || $total <= 0) {
        return '-2';
    }
    $parts = array();
    $userStrings = array();
    $songs = array();
    $usersSeen = array();
    $songsSeen = array();
    $hashData = '';
    foreach ($levels as $level) {
        $id = (string)$level['level_id'];
        $userId = (string)$level['user_id'];
        $accountId = (string)$level['account_id'];
        $difficulty = (int)$level['difficulty'];
        // Compact schema: Auto=1, Easy=2, Normal=3, Hard=4,

        // Harder=5, Insane/Demon=6. GD wire key 9 uses 10..50.

        if ($difficulty >= 1 && $difficulty <= 6) {

            $difficultyCodes = array(1=>50, 2=>10, 3=>20, 4=>30, 5=>40, 6=>50);

            $difficulty = $difficultyCodes[$difficulty];

        }
        $description = (string)$level['description'];
        if ($gameVersion >= 20) {
            $description = strtr(base64_encode($description), '+/', '-_');
        } else {
            $description = strtr($description, '+/', '-_');
        }
        $fields = array(
            1, $id, 2, mucho7_field($level['name'], 65535),
            5, (int)$level['level_version'], 6, $userId, 8, 10,
            9, $difficulty, 10, (int)$level['downloads'],
            12, (int)$level['audio_track'],
            13, (int)$level['game_version'], 14, (int)$level['likes'],
            17, (int)$level['demon'], 43, (int)$level['demon_difficulty'],
            25, (int)$level['auto_level'], 18, (int)$level['stars'],
            19, (int)$level['featured'], 42, (int)$level['epic'],
            45, (int)$level['object_count'],
            3, mucho7_field($description, 65535),
            15, (int)$level['length'], 30, (int)$level['original_level_id'],
            31, (int)$level['two_player'], 37, (int)$level['coins'],
            38, (int)$level['coins_verified'], 39, (int)$level['requested_stars'],
            46, 1, 47, 2, 40, (int)$level['ldm'],
            35, (int)$level['song_id']
        );
        if ($gameVersion >= 22 && $binaryVersion >= 51) {
            $fields[] = 62;
            $fields[] = mucho7_epoch($level['created_at']);
            $fields[] = 63;
            $fields[] = mucho7_epoch($level['updated_at']);
        }
        $parts[] = implode(':', $fields);
        if (!isset($usersSeen[$userId])) {
            $usersSeen[$userId] = true;
            $userStrings[] = implode(':', array(
                $userId, mucho7_username($level['username']), $accountId
            ));
        }
        $songId = (int)$level['song_protocol_id'];
        if ($gameVersion > 18 && $songId > 0 && !isset($songsSeen[$songId])) {
            $songsSeen[$songId] = true;
            $songs[] = implode('~|~', array(
                1, $songId, 2, mucho7_song_label($level['song_name']),
                3, (int)$level['song_author_id'],
                4, mucho7_song_label($level['song_author_name']),
                5, round((float)$level['song_size'], 2),
                6, (string)$level['song_youtube_video_id'],
                10, mucho7_song_download_url($level['song_download_url']),
                7, (string)$level['song_youtube_channel_id'], 8, 0
            ));
        }
        $hashData .= $id[0] . $id[strlen($id) - 1]
            . max(0, (int)$level['stars']) . (int)$level['coins'];
    }
    return implode('|', $parts)
        . '#' . implode('|', $userStrings)
        . '#' . implode('~:~', $songs)
        . '#' . $total . ':' . $offset . ':10'
        . '#' . sha1($hashData . 'xI25fpAapCQg');
}

/**
 * Only the safe public search types are implemented. Types that depend on
 * authenticated identity, moderator privileges, friends or per-user filters
 * are rejected rather than leaking records.
 */
function mucho7_search(PDO $pdo, $data, $viewer = 0)
{
    $type = mucho7_number(isset($data['type']) ? $data['type'] : 0, 0, 999);
    if (!in_array($type, array(0, 1, 2, 5, 6, 11, 15, 16, 17), true)) {
        return '-1';
    }
    foreach (array(
        'accountID', 'followed', 'completedLevels', 'gauntlet',
        'uncompleted', 'onlyCompleted'
    ) as $personal) {
        if (isset($data[$personal]) && (string)$data[$personal] !== ''
            && (string)$data[$personal] !== '0') {
            return '-1';
        }
    }
    $search = isset($data['str']) && is_string($data['str'])
        ? trim($data['str']) : '';
    if (strlen($search) > 100) {
        return '-1';
    }
    $page = mucho7_number(isset($data['page']) ? $data['page'] : 0, 0, 1000);
    $gameVersion = mucho7_number(isset($data['gameVersion']) ? $data['gameVersion'] : 22, 22, 22);
    if ($gameVersion < 19) {
        // Old client hash/description variants are not certified yet.
        return '-1';
    }
    $binary = mucho7_number(isset($data['binaryVersion']) ? $data['binaryVersion'] : 0, 0, 1000);
    $offset = $page * 10;
    $where = array('l.is_deleted=0', '(l.is_unlisted=0 AND l.unlisted2=0)', 'l.game_version<=:gv');
    $params = array(':gv' => $gameVersion);
    if ($type === 5) {
        if($viewer>0){$where[1]='((l.is_unlisted=0 AND l.unlisted2=0) OR l.account_id=:viewer)';$params[':viewer']=$viewer;}
        if (!ctype_digit($search) || strlen($search)>10 || (int)$search<=0) { return '-1'; }
        $where[] = 'l.account_id=(SELECT account_id FROM profiles WHERE user_id=:author LIMIT 1)';
        $params[':author'] = (int)$search;
        $order = 'l.level_id DESC';
    } elseif ($type === 2) {
        $order = 'l.level_id DESC';
    } elseif ($type === 0 || $type === 15) {
        if ($search !== '') {
            if (ctype_digit($search)) {
                $where[] = 'l.level_id=:id';
                $params[':id'] = (int)$search;
            } else {
                $where[] = 'l.name LIKE :search';
                $params[':search'] = '%' . str_replace(array('\\','%','_'),array('\\\\','\\%','\\_'),$search) . '%';
            }
        }
        $order = 'l.likes DESC, l.level_id DESC';
    } elseif ($type === 1) {
        $order = 'l.downloads DESC, l.level_id DESC';
    } elseif ($type === 6 || $type === 17) {
        $where[] = $gameVersion > 21
            ? '(l.featured>0 OR l.epic>0)' : 'l.featured>0';
        $order = 'l.updated_at DESC, l.level_id DESC';
    } elseif ($type === 16) {
        $where[] = 'l.epic>0';
        $order = 'l.updated_at DESC, l.level_id DESC';
    } else {
        if ($type === 11) {
            $where[] = 'l.stars>0';
            $order = 'l.updated_at DESC, l.level_id DESC';
        } else {
            $order = 'l.likes DESC, l.level_id DESC';
        }
    }
    if (isset($data['diff']) && (string)$data['diff'] !== '-') {
        $diff = (string)$data['diff'];
        if ($diff === '-2') {
            $where[] = 'l.demon=1';
        } elseif ($diff === '-1') {
            $where[] = 'l.difficulty=0 AND l.demon=0';
        } elseif ($diff === '-3') {
            $where[] = 'l.auto_level=1';
        } elseif (preg_match('/^\d{1,2}$/D', $diff)) {
            $difficulty = (int)$diff;
            if ($difficulty >= 10 && $difficulty % 10 === 0) {
                $difficulty = (int)($difficulty / 10);
            }
            if ($difficulty >= 1 && $difficulty <= 5) {
                $where[] = 'l.difficulty IN (:difficulty_compact,:difficulty_wire)';
                $params[':difficulty_compact'] = $difficulty + 1;
                $params[':difficulty_wire'] = $difficulty * 10;
            } else {
                $where[] = 'l.difficulty=:difficulty';
                $params[':difficulty'] = $difficulty;
            }
            $where[] = 'l.demon=0 AND l.auto_level=0';
        } else {
            return '-1';
        }
    }
    foreach (array('coins' => 'l.coins_verified=1 AND l.coins<>0',
                   'original' => 'l.original_level_id=0',
                   'twoPlayer' => 'l.two_player=1',
                   'star' => 'l.stars>0', 'noStar' => 'l.stars=0',
                   'featured' => 'l.featured>0') as $name => $expr) {
        if (isset($data[$name]) && (string)$data[$name] === '1') {
            $where[] = $expr;
        }
    }
    if (isset($data['song']) && (string)$data['song'] !== '0'
        && (string)$data['song'] !== '') {
        if (!preg_match('/^\d{1,8}$/D', (string)$data['song'])) {
            return '-1';
        }
        $song = (int)$data['song'];
        if (isset($data['customSong']) && (string)$data['customSong'] === '1') {
            $where[] = 'l.song_id=:song';
            $params[':song'] = $song;
        } else {
            $where[] = 'l.song_id=0 AND l.audio_track=:song';
            $params[':song'] = max(0, $song - 1);
        }
    }
    if(isset($data['len']) && (string)$data['len']!=='' && (string)$data['len']!=='-') {
        $value=(string)$data['len'];
        if(!preg_match('/^[0-5](?:,[0-5]){0,5}$/D',$value)){return '-1';}
        $lengths=array_unique(array_map('intval',explode(',',$value)));
        $where[]='l.length IN ('.implode(',',$lengths).')';
    }
    foreach(array('epic'=>1,'legendary'=>2,'mythic'=>3) as $filter=>$rating){
        if(isset($data[$filter]) && (string)$data[$filter]==='1'){$where[]='l.epic'.($filter==='epic'?'>=':'=').$rating;}
    }
    if(isset($data['demonFilter']) && (string)$data['demonFilter']!=='' && (string)$data['demonFilter']!=='0'){
        $mapping=array(1=>3,2=>4,3=>0,4=>5,5=>6);$demon=(string)$data['demonFilter'];
        if(!preg_match('/^[1-5]$/D',$demon)){return '-1';}
        $where[]='l.demon=1 AND l.demon_difficulty='.$mapping[(int)$demon];
    }
    $condition = implode(' AND ', $where);
    $sql = 'SELECT l.level_id,l.account_id,l.name,l.description,l.level_version,
           l.game_version,l.length,l.difficulty,l.downloads,l.likes,
           l.audio_track,l.demon,l.demon_difficulty,l.auto_level,l.stars,
           l.featured,l.epic,l.object_count,l.original_level_id,l.two_player,
           l.coins,l.coins_verified,l.requested_stars,l.ldm,l.song_id,
           l.created_at,l.updated_at,
           COALESCE(a.username, \'Player\') AS username,
           COALESCE(p.user_id, l.account_id) AS user_id,
           COALESCE(s.id,0) AS song_protocol_id,
           COALESCE(s.name,\'\') AS song_name,
           COALESCE(s.author_id,0) AS song_author_id,
           COALESCE(s.author_name,\'\') AS song_author_name,
           COALESCE(s.size,0) AS song_size,
           COALESCE(s.download_url,\'\') AS song_download_url,
           COALESCE(s.youtube_video_id,\'\') AS song_youtube_video_id,
           COALESCE(s.youtube_channel_id,\'\') AS song_youtube_channel_id
           FROM levels l
           LEFT JOIN accounts a ON a.account_id=l.account_id
           LEFT JOIN profiles p ON p.account_id=l.account_id
           LEFT JOIN songs s ON s.id=l.song_id AND s.is_verified=1
           WHERE ' . $condition . ' ORDER BY ' . $order .
           ' LIMIT 10 OFFSET ' . $offset;
    $query = $pdo->prepare($sql);
    $query->execute($params);
    $rows=$query->fetchAll(PDO::FETCH_ASSOC);
    // A short first page is the complete result set. Do not run an extra
    // COUNT(*) on the most common empty and small-result searches.
    if($offset===0 && count($rows)<10){
        $total=count($rows);
    }else{
        $counter=$pdo->prepare('SELECT COUNT(*) FROM levels l WHERE '.$condition);
        $counter->execute($params);
        $total=(int)$counter->fetchColumn();
    }
    if($total===0)return '-2';
    return mucho7_encode_levels($rows,$total,$offset,$gameVersion,$binary);
}

function mucho7_dispatch($pdo, $uri, $method, $post, $options = array())
{
    if(!is_array($post) || count($post)>128){return '-1';}
    foreach($post as $value){if(!is_scalar($value) && $value!==null){return '-1';}}
    $path = mucho7_path($uri);
    // Health is a browser GET. Geometry Dash may probe the server through
    // a POST to checkIfServerOnline.php, including via the short /a/ alias.
    if ($path === '/health' && strtoupper($method) === 'GET') {
        return '1';
    }
    if ($path === '/checkifserveronline' &&
        in_array(strtoupper($method), array('GET', 'POST'), true)) {
        return '1';
    }
    // GD account-service discovery is a public endpoint. It must be
    // available even when experimental PHP7 registration stays disabled.
    if ($path === '/getaccounturl' &&
        in_array(strtoupper($method), array('GET', 'POST'), true)) {
        $site = isset($options['site_url']) && is_string($options['site_url'])
            ? rtrim($options['site_url'], '/') : '';
        return preg_match('~^https://[A-Za-z0-9.-]+$~D', $site) ? $site : '-1';
    }
    if (function_exists('mucho7_news_response') &&
        in_array($path, array('/news/news.dat',
            '/gd-content/news/news.dat',
            '/news/news_version.txt',
            '/gd-content/news/news_version.txt',
            '/getcustomcontenturl'), true)) {
        return mucho7_news_response($path, $method, $options);
    }
    if (strtoupper($method) !== 'POST') {
        return '-1';
    }
    $socialPath=preg_replace('~(?:19|20|21|22)$~','',$path);
    if($pdo instanceof PDO && function_exists('mucho7_social_dispatch') && in_array($socialPath,array(
        '/uploadfriendrequest','/getgjfriendrequests','/readgjfriendrequest',
        '/acceptgjfriendrequest','/deletegjfriendrequests','/removegjfriend',
        '/blockgjuser','/unblockgjuser','/getgjuserlist','/getgjmessages',
        '/downloadgjmessage','/uploadgjmessage','/deletegjmessages'),true)) {
        return mucho7_social_dispatch($pdo,$socialPath,$post,$options);
    }
    if($pdo instanceof PDO && function_exists('mucho7_song') && $socialPath==='/getgjsonginfo'){return mucho7_song($pdo,$post);}
    if ($pdo instanceof PDO && function_exists('mucho7_comments_read')) {
        if (preg_match('~^/getgjcomments(?:19|20|21|22)?$~D', $path)) {
            return mucho7_comments_read($pdo, $post, 1);
        }
        if (preg_match('~^/getgjaccountcomments(?:19|20|21|22)?$~D', $path)) {
            return mucho7_comments_read($pdo, $post, 2);
        }
        if (preg_match('~^/getgjcommenthistory(?:19|20|21|22)?$~D', $path)) {
            return mucho7_comments_read($pdo, $post, 1, true, $options);
        }
    }
    if ($pdo instanceof PDO && !empty($options['enable_accounts'])) {
        if (!empty($options['enable_cloudsave']) && function_exists('mucho7_cloudsave')
            && preg_match('~^/(backup|sync)gjaccount(?:new|19|20|21|22)?$~D', $path, $match)) {
            $backup = $match[1] === 'backup';
            if ($backup && empty($options['enable_writes'])) { return '-1'; }
            return mucho7_cloudsave($pdo, $post, $backup);
        }
        if (!empty($options['enable_writes'])) {
            if(function_exists('mucho7_level_action') && in_array($socialPath,array('/deletegjleveluser','/updategjdesc'),true)) {
                return mucho7_level_action($pdo,$post,$socialPath==='/deletegjleveluser');
            }
            if(function_exists('mucho7_update_settings') && preg_match('~^/updategjaccsettings(?:19|20|21|22)?$~D',$path)) {
                return mucho7_update_settings($pdo,$post);
            }
            if (function_exists('mucho7_update_score')
                && preg_match('~^/updategjuserscore(?:19|20|21|22)?$~D', $path)) {
                return mucho7_update_score($pdo, $post);
            }
            if (function_exists('mucho7_comments_write')
                && preg_match('~^/(upload|delete)gj(account|acc)?comment(?:19|20|21|22)?$~D', $path, $match)) {
                return mucho7_comments_write($pdo, $post, !empty($match[2]) ? 2 : 1, $match[1] === 'delete');
            }
            if (function_exists('mucho7_vote')
                && preg_match('~^/likegjitem(?:19|20|21|211|22)?$~D', $path)) {
                return mucho7_vote($pdo, $post);
            }
        }
    }
    // Account endpoints require an explicit experimental switch. No PHP7
    // credential processing occurs with the default downloaded package.
    if ($pdo instanceof PDO && function_exists('mucho7_login')
        && !empty($options['enable_accounts'])) {
        $ip = isset($options['ip']) && is_string($options['ip'])
            ? $options['ip'] : '';
        $pepper = isset($options['auth_pepper']) ? $options['auth_pepper'] : '';
        if (in_array($path, array(
            '/logingjaccount','/logingjaccount19',
            '/logingjaccount20','/logingjaccount21',
            '/logingjaccount22'
        ), true)) {
            return mucho7_login($pdo, $post, $ip, $pepper);
        }
        if (!empty($options['enable_registration'])
            && in_array($path, array(
                '/registergjaccount','/registergjaccount19',
                '/registergjaccount20','/registergjaccount21',
                '/registergjaccount22'
            ), true)) {
            return mucho7_register($pdo, $post, $ip, $pepper);
        }
    }
    // Authenticate the viewer before removing their ID from public-only queries.
    // This lets a logged-in 2.209 client search without inventing private access.
    $publicPost = $post; $verifiedViewer=0;
    if ($pdo instanceof PDO && function_exists('mucho7_identity')
        && !empty($options['enable_accounts'])
        && mucho7_number(isset($post['accountID']) ? $post['accountID'] : 0,0,2147483647)>0
        && preg_match('~^/(getgjlevels|getgjuserinfo|getgjscores)(?:19|20|21|22)?$~D', $path)) {
        $verifiedViewer=mucho7_identity($pdo, $post);
        if ($verifiedViewer <= 0) { return '-1'; }
        if (strpos($path, '/getgjuserinfo') === 0 && empty($publicPost['targetAccountID'])
            && empty($publicPost['targetUserID']) && empty($publicPost['userID'])) {
            $publicPost['targetAccountID'] = $post['accountID'];
        }
        unset($publicPost['accountID']);
    }
    // Public profile/search/leaderboard reads are independent of accounts
    // and are available even when PHP7 credential handling is disabled.
    if ($pdo instanceof PDO && function_exists('mucho7_public_profile')) {
        if (in_array($path, array(
            '/getgjuserinfo', '/getgjuserinfo19', '/getgjuserinfo20',
            '/getgjuserinfo21', '/getgjuserinfo22'
        ), true)) {
            return mucho7_public_profile($pdo, $publicPost, $verifiedViewer, !empty($options['enable_social']));
        }
        if (in_array($path, array(
            '/getgjusers20', '/getgjusers21', '/getgjusers22',
            '/getgjusers', '/getgjusersearch'
        ), true)) {
            return mucho7_public_user_search($pdo, $post);
        }
        if (in_array($path, array(
            '/getgjscores19', '/getgjscores20', '/getgjscores21',
            '/getgjscores22', '/getgjscores'
        ), true)) {
            return mucho7_public_leaderboard($pdo, $publicPost);
        }
    }
    if (in_array($path, array(
        '/getgjlevels', '/getgjlevels19', '/getgjlevels20',
        '/getgjlevels21', '/getgjlevels22'
    ), true)) {
        return $pdo instanceof PDO ? mucho7_search($pdo, $publicPost, $verifiedViewer) : '-1';
    }
    if ($pdo instanceof PDO && !empty($options['enable_accounts'])
        && !empty($options['enable_writes']) && function_exists('mucho7_upload')
        && in_array($path,array('/uploadgjlevel','/uploadgjlevel19',
          '/uploadgjlevel20','/uploadgjlevel21','/uploadgjlevel22'),true)) {
        return mucho7_upload($pdo,$post);
    }
    if (in_array($path, array(
        '/downloadgjlevel', '/downloadgjlevel19', '/downloadgjlevel20',
        '/downloadgjlevel21', '/downloadgjlevel22'
    ), true)) {
        return $pdo instanceof PDO && function_exists('mucho7_download')
            ? mucho7_download($pdo, $post, $options) : '-1';
    }
    return '-1';
}

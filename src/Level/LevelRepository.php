<?php

declare(strict_types=1);

namespace MuchoCore\Level;

use MuchoCore\Diagnostics\RequestProfiler;
use PDO;
use Throwable;

final readonly class LevelRepository
{
    public function __construct(
        private PDO $pdo
    ) {
    }

    public function search(
        int $type,
        string $search,
        int $gameVersion,
        int $offset,
        int $limit,
        int $demonFilter = 0,
        array $input = [],
        bool $literalSearch = false,
        bool $includeTotal = true,
        ?int $beforeId = null
    ): array {
        $where = [
            "l.is_deleted = 0",
            "l.is_unlisted = 0",
            "l.unlisted2 = 0",
        ];

        $params = [];
        $historyJoin = '';
        $timelyIdExpr = '';
        $fixedOrder = null;

        if ($demonFilter > 0) {
            $where[] = "l.demon = 1";

            switch ($demonFilter) {
                case 1:
                case 7:
                    $where[] = "l.demon_difficulty = 3";
                    break;
                case 2:
                case 8:
                    $where[] = "l.demon_difficulty = 4";
                    break;
                case 3:
                case 6:
                case 11:
                    $where[] = "COALESCE(l.demon_difficulty, 0) = 0";
                    break;
                case 4:
                case 9:
                    $where[] = "l.demon_difficulty = 5";
                    break;
                case 5:
                case 10:
                    $where[] = "l.demon_difficulty = 6";
                    break;
                case 12:
                    $where[] = "l.demon_difficulty = 8";
                    break;
                case 13:
                    $where[] = "l.demon_difficulty = 9";
                    break;
                case 14:
                    $where[] = "l.demon_difficulty = 10";
                    break;
                default:
                    $where[] = "1 = 0";
                    break;
            }
        }

        if ($gameVersion > 0) {
            $where[] = "l.game_version <= :game_version";
            $params['game_version'] = $gameVersion;
        }

        $diff = (string)($input['diff'] ?? '-');

        if ($diff === '-2' && $demonFilter === 0) {
            $where[] = 'l.demon = 1';

            $raw = $input['demonFilter'] ?? 0;
            $demonFilterValue = is_scalar($raw) && preg_match('/^-?\d+$/', (string)$raw) === 1
                ? (int)$raw
                : 0;

            if ($demonFilterValue > 0) {
                $this->applyDemonFilter(
                    $where,
                    $demonFilterValue
                );
            }
        } elseif ($diff === '-1') {
            // Legacy GD 1.9 "unrated" difficulty filter.
            $where[] = 'l.difficulty = 0';
            $where[] = 'l.demon = 0';
        } elseif ($diff === '-3') {
            // Legacy GD 1.9 "Auto" difficulty filter.
            $where[] = 'l.auto_level = 1';
        } elseif ($diff !== '-' && $diff !== '-2') {
            $difficultyIds = $this->idList($diff, 20);

            if ($difficultyIds) {
                $normalized = [];

                foreach ($difficultyIds as $value) {
                    if ($value >= 10 && $value <= 50 && $value % 10 === 0) {
                        $value = intdiv($value, 10);
                    }
                    // Admin ratings use compact 2..6; in-game ratings and
                    // imported levels can use wire values 10..50.
                    if ($value >= 1 && $value <= 5) {
                        $normalized[] = $value * 10;
                        $normalized[] = $value + 1;
                    } else {
                        $normalized[] = $value;
                    }
                }

                $marks = [];

                foreach (array_values(array_unique($normalized)) as $i => $value) {
                    $key = 'difficulty_' . $i;
                    $marks[] = ':' . $key;
                    $params[$key] = $value;
                }

                if ($marks) {
                    $where[] = 'l.difficulty IN (' . implode(',', $marks) . ')';
                    $where[] = 'l.demon = 0';
                    $where[] = 'l.auto_level = 0';
                }
            }
        }

        if ((string)($input['original'] ?? '0') === '1') {
            $where[] = 'l.original_level_id = 0';
        }

        if ((string)($input['coins'] ?? '0') === '1') {
            $where[] = 'l.coins_verified = 1 AND l.coins <> 0';
        }

        if ((string)($input['twoPlayer'] ?? '0') === '1') {
            $where[] = 'l.two_player = 1';
        }

        if ((string)($input['star'] ?? '0') === '1') {
            $where[] = 'l.stars > 0';
        }

        if ((string)($input['noStar'] ?? '0') === '1') {
            $where[] = 'l.stars = 0';
        }

        // Award filters are alternatives within one group, not independent
        // requirements. Parentheses keep visibility and other filters mandatory.
        $awards = [];
        foreach ([
            'featured' => 'l.featured > 0',
            'epic' => 'l.epic = 1',
            'legendary' => 'l.epic = 2',
            'mythic' => 'l.epic = 3',
        ] as $flag => $predicate) {
            $value = $input[$flag] ?? '0';
            if (is_scalar($value) && (string)$value === '1') {
                $awards[] = $predicate;
            }
        }
        if ($awards !== []) {
            $where[] = '(' . implode(' OR ', $awards) . ')';
        }

        if (isset($input['len']) && (string)$input['len'] !== '-') {
            $lengths = $this->idList((string)$input['len'], 10, true);
            if ($lengths) {
                $marks = [];

                foreach ($lengths as $i => $value) {
                    $key = 'length_' . $i;
                    $marks[] = ':' . $key;
                    $params[$key] = $value;
                }

                $where[] = 'l.length IN (' . implode(',', $marks) . ')';
            }
        }

        $order = 'l.created_at DESC, l.level_id DESC';

        switch ($type) {
            case 0:
            case 15:
                $order = 'l.likes DESC, l.level_id DESC';

                if ($search !== '') {
                    if (ctype_digit($search)) {
                        $where[] = 'l.level_id = :level_id';
                        $params['level_id'] = (int)$search;
                    } else {
                        $where[] = $literalSearch
                            ? "l.name LIKE :search ESCAPE '!'"
                            : 'l.name LIKE :search';
                        $term = $literalSearch ? strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) : $search;
                        $params['search'] = '%' . $term . '%';
                    }
                }
                break;

            case 1:
                $order = 'l.downloads DESC, l.level_id DESC';
                break;

            case 2:
                $order = 'l.likes DESC, l.level_id DESC';
                break;

            case 3:
                $where[] = 'l.created_at >= (CURRENT_TIMESTAMP - INTERVAL 7 DAY)';
                // Prevent trending bans from promoting affected creators.
                if (\MuchoCore\Moderation\Gd2209Restrictions::schemaAvailable($this->pdo)) {
                    $where[] = 'NOT EXISTS (
                        SELECT 1 FROM mucho_gd2209_restrictions ban
                        WHERE ban.account_id=l.account_id AND ban.kind="trending"
                          AND (ban.expires_at IS NULL OR ban.expires_at>UTC_TIMESTAMP())
                    )';
                }
                $order = 'l.likes DESC, l.level_id DESC';
                break;

            case 4:
                break;

            case 5:
                if (!ctype_digit($search) || (int)$search <= 0) {
                    return ['levels' => [], 'total' => 0];
                }
                // Resolve the legacy user ID through the profile index, not a
                // profile join for every matching level. Keep account-ID matches too.
                $where[] = '(l.account_id = :aid OR l.account_id IN (
                    SELECT creator_profile.account_id FROM profiles creator_profile
                    WHERE creator_profile.user_id = :uid
                ))';
                $params['uid'] = (int)$search;
                $params['aid'] = (int)$search;
                break;

            case 6:
            case 17:
                /* GD 2.1 only exposes featured levels; Epic is a later protocol surface. */
                $where[] = $gameVersion > 21
                    ? '(l.featured > 0 OR l.epic > 0)'
                    : 'l.featured > 0';
                $order = 'l.updated_at DESC, l.level_id DESC';
                break;

            case 7:
                $where[] = 'l.object_count > 9999';
                $order = 'l.downloads DESC, l.level_id DESC';
                break;

            case 10:
            case 19:
                $ids = $this->idList($search, 100);

                if (!$ids) {
                    return ['levels' => [], 'total' => 0];
                }

                $marks = [];

                foreach ($ids as $i => $id) {
                    $key = 'pack_' . $i;
                    $marks[] = ':' . $key;
                    $params[$key] = $id;
                }

                $where[] = 'l.level_id IN (' . implode(',', $marks) . ')';
                $fixedOrder = $ids;
                break;

            case 11:
                $where[] = 'l.stars > 0';
                $order = 'l.updated_at DESC, l.level_id DESC';
                break;

            case 12:
                $ids = $this->idList(
                    (string)($input['followed'] ?? ''),
                    500
                );

                if (!$ids) {
                    return ['levels' => [], 'total' => 0];
                }

                $marks = [];

                foreach ($ids as $i => $id) {
                    $key = 'followed_' . $i;
                    $marks[] = ':' . $key;
                    $params[$key] = $id;
                }

                $where[] = 'l.account_id IN (' . implode(',', $marks) . ')';
                $order = 'l.created_at DESC, l.level_id DESC';
                break;

            case 13:
                $friendIds = $this->friendAccountIds(
                    ctype_digit((string)($input['accountID'] ?? ''))
                        ? (int)$input['accountID']
                        : 0
                );

                if (!$friendIds) {
                    return ['levels' => [], 'total' => 0];
                }

                $marks = [];

                foreach ($friendIds as $i => $id) {
                    $key = 'friend_' . $i;
                    $marks[] = ':' . $key;
                    $params[$key] = $id;
                }

                $where[] = 'l.account_id IN (' . implode(',', $marks) . ')';
                $order = 'l.created_at DESC, l.level_id DESC';
                break;

            case 16:
                $where[] = 'l.epic > 0';
                $order = 'l.updated_at DESC, l.level_id DESC';
                break;

            case 21:
            case 22:
            case 23:
                $kind = [21 => 'daily', 22 => 'weekly', 23 => 'event'][$type];
                // History contains unique levels that have actually started.
                // Keep the most recent rotation ID for deterministic ordering.
                $historyJoin = "
                    INNER JOIN (
                        SELECT level_id, MAX(id) AS id
                        FROM mucho_daily_rotation
                        WHERE kind = :history_kind
                          AND enabled = 1
                          AND starts_at <= UTC_TIMESTAMP()
                        GROUP BY level_id
                    ) mdr ON mdr.level_id = l.level_id
                ";
                $params['history_kind'] = $kind;
                $order = 'mdr.id DESC, l.level_id DESC';
                break;

            case 32:
            case 33:
            case 34:
                // The archive contains completed rotations, not the current
                // schedule or duplicate occurrences of the same level.
                $kind = [32 => 'daily', 33 => 'weekly', 34 => 'event'][$type];
                $historyJoin = "
                    INNER JOIN (
                        SELECT level_id, MAX(id) AS id
                        FROM mucho_daily_rotation
                        WHERE kind = :archive_kind
                          AND enabled = 1
                          AND starts_at <= UTC_TIMESTAMP()
                          AND ends_at <= UTC_TIMESTAMP()
                        GROUP BY level_id
                    ) mdr ON mdr.level_id = l.level_id
                ";
                $params['archive_kind'] = $kind;
                // Match the active-rotation selection used by the download
                // endpoint even when an older occurrence of that level exists.
                $where[] = 'l.level_id <> COALESCE((
                    SELECT active_rotation.level_id
                    FROM mucho_daily_rotation active_rotation
                    INNER JOIN levels active_level
                      ON active_level.level_id = active_rotation.level_id
                     AND active_level.is_deleted = 0
                    WHERE active_rotation.kind = :active_kind
                      AND active_rotation.enabled = 1
                      AND active_rotation.starts_at <= UTC_TIMESTAMP()
                      AND active_rotation.ends_at > UTC_TIMESTAMP()
                    ORDER BY active_rotation.starts_at DESC, active_rotation.id DESC
                    LIMIT 1
                ), 0)';
                $params['active_kind'] = $kind;
                $timelyOffset = [32 => 0, 33 => 100001, 34 => 200001][$type];
                $timelyIdExpr = '(mdr.id + ' . $timelyOffset . ') AS timely_id,';
                $order = 'mdr.id DESC, l.level_id DESC';
                break;

            case 25:
            case 26:
                $ids = $type === 25
                    ? $this->serverListLevelIds($search)
                    : $this->localListLevelIds($search);

                if (!$ids) {
                    return ['levels' => [], 'total' => 0];
                }

                $marks = [];

                foreach ($ids as $i => $id) {
                    $key = 'list_' . $i;
                    $marks[] = ':' . $key;
                    $params[$key] = $id;
                }

                $where[] = 'l.level_id IN (' . implode(',', $marks) . ')';
                $fixedOrder = $ids;

                if ($type === 26) {
                    $where[1] = '1 = 1';
                }
                break;

            case 8:
                // Queue: unrated levels with real moderator submissions.
                $where[] = 'l.stars = 0';
                $where[] = 'EXISTS (
                    SELECT 1 FROM moderation_suggestions ms
                    WHERE ms.level_id = l.level_id
                )';
                $order = '(SELECT MAX(ms_order.id)
                    FROM moderation_suggestions ms_order
                    WHERE ms_order.level_id = l.level_id) DESC, l.level_id DESC';
                if ($search !== '') {
                    if (ctype_digit($search)) {
                        $where[] = 'l.level_id = :queue_level_id';
                        $params['queue_level_id'] = (int)$search;
                    } else {
                        $where[] = 'l.name LIKE :queue_name';
                        $params['queue_name'] = '%' . $search . '%';
                    }
                }
                break;

            case 27:
                // Sent: only submissions by the authenticated advisor.
                $senderId = (int)($input['accountID'] ?? 0);
                if ($senderId <= 0) {
                    return ['levels' => [], 'total' => 0];
                }
                $where[] = 'EXISTS (
                    SELECT 1 FROM moderation_suggestions ms
                    WHERE ms.level_id = l.level_id
                      AND ms.account_id = :sender_account_id
                )';
                $params['sender_account_id'] = $senderId;
                // This ORDER BY subquery does not participate in the COUNT
                // query, so do not add an ORDER-only bound param to $params.
                $order = '(SELECT MAX(ms_order.id)
                    FROM moderation_suggestions ms_order
                    WHERE ms_order.level_id = l.level_id
                      AND ms_order.account_id = ' . (int)$senderId .
                ') DESC, l.level_id DESC';
                if ($search !== '') {
                    if (ctype_digit($search)) {
                        $where[] = 'l.level_id = :sent_level_id';
                        $params['sent_level_id'] = (int)$search;
                    } else {
                        $where[] = 'l.name LIKE :sent_name';
                        $params['sent_name'] = '%' . $search . '%';
                    }
                }
                break;

            case 29:
                // GD Lite bonus levels: only platformer levels.
                $where[] = 'l.length = 5';
                break;

            default:
                return ['levels' => [], 'total' => 0];
        }

        $uncompleted = (string)($input['uncompleted'] ?? '0') === '1';
        $onlyCompleted = (string)($input['onlyCompleted'] ?? '0') === '1';
        if ($uncompleted || $onlyCompleted) {
            $completed = $this->idList(
                (string)($input['completedLevels'] ?? ''),
                1000
            );

            if (!$completed && !$uncompleted) {
                return ['levels' => [], 'total' => 0];
            }

            if ($completed) {
                $marks = [];

                foreach ($completed as $i => $id) {
                    $key = 'completed_' . $i;
                    $marks[] = ':' . $key;
                    $params[$key] = $id;
                }

                if ($uncompleted) {
                    $where[] = 'l.level_id NOT IN (' . implode(',', $marks) . ')';
                } else {
                    $where[] = 'l.level_id IN (' . implode(',', $marks) . ')';
                }
            }
        }

        if (
            isset($input['song']) &&
            (string)$input['song'] !== '' &&
            (string)$input['song'] !== '0'
        ) {
            $song = max(0, (int)$input['song']);

            if ((string)($input['customSong'] ?? '0') === '1') {
                $where[] = 'l.song_id = :song_id';
                $params['song_id'] = $song;
            } else {
                $where[] = 'l.audio_track = :audio_track';
                $params['audio_track'] = max(0, $song - 1);
                $where[] = 'l.song_id = 0';
            }
        }

        $gauntlet = $input['gauntlet'] ?? '';
        $isGauntlet = !in_array($gauntlet, ['', '0', 0], true);
        if ($isGauntlet) {
            if ((!is_string($gauntlet) && !is_int($gauntlet)) || !ctype_digit((string)$gauntlet)) {
                return ['levels' => [], 'total' => 0];
            }
            try {
                $q = $this->pdo->prepare(
                    'SELECT level1,level2,level3,level4,level5
                     FROM mucho_gauntlets
                     WHERE id=:id AND enabled=1
                     LIMIT 1'
                );
                $q->execute(['id' => (int)$gauntlet]);
                $g = $q->fetch(PDO::FETCH_ASSOC);
            } catch (Throwable) {
                return ['levels' => [], 'total' => 0];
            }

            $ids = $g ? array_filter(array_map('intval', $g), static fn(int $id): bool => $id > 0) : [];
            if ($ids === []) {
                return ['levels' => [], 'total' => 0];
            }

            $marks = [];
            foreach (array_values($ids) as $i => $id) {
                $key = 'gauntlet_' . $i;
                $marks[] = ':' . $key;
                $params[$key] = $id;
            }
            $where[] = 'l.level_id IN (' . implode(',', $marks) . ')';
            $fixedOrder = $ids;
        }

        // Public catalog export: stable primary-key order, independent of
        // mutable likes/downloads/timestamps. Zero starts at the highest ID.
        if ($beforeId !== null) {
            if ($beforeId < 0 || $type !== 4 || $offset !== 0 || $includeTotal || $fixedOrder !== null) {
                throw new \InvalidArgumentException('Invalid ID cursor search');
            }
            if ($beforeId > 0) {
                $where[] = 'l.level_id < :before_id';
                $params['before_id'] = $beforeId;
            }
            $order = 'l.level_id DESC';
        }

        $whereSql = implode(' AND ', $where);

        $from = "
            FROM levels l
            {$historyJoin}
            LEFT JOIN accounts a ON a.account_id = l.account_id
            LEFT JOIN profiles p ON p.account_id = l.account_id
            LEFT JOIN songs s
              ON s.id = l.song_id
             AND s.is_verified = 1
        ";

        // COUNT(*) should not pay for username and song metadata joins.
        $countFrom = "FROM levels l {$historyJoin}";

        $orderSql = $order;

        if ($fixedOrder) {
            $escaped = array_map(
                static fn(int $id): string => (string)$id,
                $fixedOrder
            );
            $orderSql = 'FIELD(l.level_id,' . implode(',', $escaped) . ')';
        }

        // Type 27 is the requesting advisor's history, not the global last
        // suggestion. The sender ID is an integer from the authenticated
        // request, not an interpolated untrusted string.
        $senderFilterSql = $type === 27
            ? ' AND ms_stars.account_id = ' . (int)$senderId
            : '';
        $requestedStarsExpr = in_array($type, [8, 27], true)
            ? 'COALESCE((SELECT ms_stars.stars
                  FROM moderation_suggestions ms_stars
                  WHERE ms_stars.level_id = l.level_id'
                    . $senderFilterSql .
                  ' ORDER BY ms_stars.id DESC LIMIT 1), l.requested_stars)'
            : 'l.requested_stars';

        $sql = '
            SELECT
                -- No LONGTEXT level_data or revision fields in level lists.
                l.level_id, l.account_id, l.name, l.description,
                l.level_version, l.game_version, l.length,
                l.difficulty, l.downloads, l.likes, l.audio_track,
                l.demon, l.demon_difficulty, l.auto_level,
                l.stars, l.featured, l.epic, l.object_count,
                l.original_level_id, l.two_player, l.coins,
                l.coins_verified, l.ldm, l.song_id,
                l.created_at, l.updated_at,
                ' . ($isGauntlet ? '1 AS is_gauntlet,' : '') . '
                ' . $timelyIdExpr . '
                ' . $requestedStarsExpr . ' AS requested_stars,
                COALESCE(a.username, "Player") AS username,
                COALESCE(p.user_id, l.account_id) AS user_id,
                s.id AS song_protocol_id,
                s.name AS song_name,
                s.author_id AS song_author_id,
                s.author_name AS song_author_name,
                s.size AS song_size,
                s.download_url AS song_download_url,
                s.youtube_video_id AS song_youtube_video_id,
                s.youtube_channel_id AS song_youtube_channel_id
            ' . $from . '
            WHERE ' . $whereSql . '
            ORDER BY ' . $orderSql . '
            LIMIT ' . (int)$limit . '
            OFFSET ' . (int)$offset;

        $sqlStartedAt = RequestProfiler::clock();
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $levels = $stmt->fetchAll(PDO::FETCH_ASSOC);
        RequestProfiler::observe('sql_levels', $sqlStartedAt);

        // A first page with fewer rows than
        // LIMIT is the entire result set. No exact COUNT(*) is needed.
        // Rotation history now has at most one row per level.
        // Full pages and later offsets still query the precise total used
        // by Geometry Dash pagination and hash framing.
        if (!$includeTotal) {
            $total = null;
        } elseif ($offset === 0 && $limit > 0 
            && count($levels) < $limit) {
            $total = count($levels);
        } else {
            $countStartedAt = RequestProfiler::clock();
            $count = $this->pdo->prepare(
                'SELECT COUNT(*) ' . $countFrom . ' WHERE ' . $whereSql
            );
            $count->execute($params);
            $total = (int)$count->fetchColumn();
            RequestProfiler::observe('sql_count', $countStartedAt);
        }

        return [
            'levels' => $levels,
            'total' => $total,
        ];
    }

    private function searchIndexAvailable(): bool
    {
        static $available = null;

        if ($available !== null) {
            return $available;
        }

        try {
            $indexProbeStartedAt = RequestProfiler::clock();
            $stmt = $this->pdo->query(
                "SELECT COUNT(*)
                 FROM information_schema.tables
                 WHERE table_schema = DATABASE()
                   AND table_name = 'mucho_level_search_index'"
            );
            $available = (int)$stmt->fetchColumn() === 1;
            RequestProfiler::observe('sql_index_probe', $indexProbeStartedAt);
        } catch (Throwable) {
            $available = false;
        }

        return $available;
    }

    private function applyDemonFilter(
        array &$where,
        int $demonFilter
    ): void {
        switch ($demonFilter) {
            case 1:
            case 7:
                $where[] = 'l.demon_difficulty = 3';
                break;
            case 2:
            case 8:
                $where[] = 'l.demon_difficulty = 4';
                break;
            case 3:
            case 6:
            case 11:
                $where[] = 'COALESCE(l.demon_difficulty, 0) = 0';
                break;
            case 4:
            case 9:
                $where[] = 'l.demon_difficulty = 5';
                break;
            case 5:
            case 10:
                $where[] = 'l.demon_difficulty = 6';
                break;
            case 12:
                $where[] = 'l.demon_difficulty = 8';
                break;
            case 13:
                $where[] = 'l.demon_difficulty = 9';
                break;
            case 14:
                $where[] = 'l.demon_difficulty = 10';
                break;
            default:
                break;
        }
    }

    private function friendAccountIds(int $accountId): array
    {
        if ($accountId <= 0) {
            return [];
        }

        try {
            $q = $this->pdo->prepare(
                'SELECT friend_account_id
                 FROM friends
                 WHERE account_id=:outgoing_id
                 UNION
                 SELECT account_id
                 FROM friends
                 WHERE friend_account_id=:incoming_id'
            );
            $q->execute(['outgoing_id'=>$accountId, 'incoming_id'=>$accountId]);
            $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));

            return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        } catch (Throwable) {
            return [];
        }
    }

    private function serverListLevelIds(string $search): array
    {
        $listId = $this->positiveId($search);
        if ($listId === null) {
            return [];
        }

        $query = $this->pdo->prepare(
            'SELECT level_ids
             FROM mucho_level_lists
             WHERE list_id = :id
             LIMIT 1'
        );
        $query->execute(['id' => $listId]);
        $value = $query->fetchColumn();

        return is_string($value) ? $this->idList($value, 1000) : [];
    }

    private function localListLevelIds(string $search): array
    {
        // A local list is a comma-separated sequence of level IDs, even
        // when it contains just one level. Never resolve a server list ID.
        if (strlen($search) > 2000 || !preg_match('/\A[0-9]+(?:,[0-9]+)*\z/', $search)) {
            return [];
        }
        $parts = explode(',', $search);
        if (count($parts) > 100) {
            return [];
        }

        $ids = [];
        foreach ($parts as $part) {
            $id = $this->positiveId($part);
            if ($id === null) {
                return [];
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    private function positiveId(string $value): ?int
    {
        if (!ctype_digit($value)) {
            return null;
        }
        $normalized = ltrim($value, '0');
        $id = (int)$value;

        return $id > 0 && (string)$id === $normalized ? $id : null;
    }

    private function idList(string $value, int $max, bool $allowZero = false): array
    {
        $result = [];

        foreach (preg_split('/[,\s]+/', trim($value)) ?: [] as $part) {
            if (ctype_digit($part)) {
                $id = (int)$part;

                if (($id > 0 || ($allowZero && $id === 0)) && !in_array($id, $result, true)) {
                    $result[] = $id;
                }
            }

            if (count($result) >= $max) {
                break;
            }
        }

        return $result;
    }
}

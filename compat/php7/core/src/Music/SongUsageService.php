<?php

declare(strict_types=1);

namespace MuchoCore\Music;

use MuchoCore\Account\AccountAuthenticator;
use PDO;

/**
 * GD 2.209 getGJSongUsage response.
 * Wire: allLevels,ratedLevels,downloadsOnRated#tier:difficulty:count|...
 */
final class SongUsageService
{
    private $pdo;
    public function __construct(PDO $pdo) { $this->pdo = $pdo; }

    public function usage(int $songId, int $accountId = null, string $credential = ''): string
    {
        if ($songId <= 0) {
            return '-1';
        }

        $visibility = '(l.is_unlisted = 0 AND l.unlisted2 = 0)';
        $params = ['song' => $songId];

        if ($accountId !== null || $credential !== '') {
            if ($accountId === null || $accountId <= 0 || $credential === '') {
                return '-1';
            }
            (new AccountAuthenticator($this->pdo))->authenticate($accountId, $credential);
            // Directly unlisted levels are not discoverable by friends.
            // Friends-only levels follow the same relationship rules as LevelAccess.
            $visibility .= ' OR l.account_id = :owner
                OR (l.unlisted2 <> 0 AND EXISTS (
                    SELECT 1 FROM friends f
                    WHERE (f.account_id = :viewer AND f.friend_account_id = l.account_id)
                       OR (f.friend_account_id = :reverse_viewer AND f.account_id = l.account_id)
                ))';
            $params += ['owner' => $accountId, 'viewer' => $accountId, 'reverse_viewer' => $accountId];
        }

        // One grouped query produces the summary and breakdown from the same
        // database snapshot, including rated tiers without a star award.
        $query = $this->pdo->prepare(
            'SELECT
                CASE
                  WHEN l.epic >= 3 THEN 4
                  WHEN l.epic = 2 THEN 3
                  WHEN l.epic = 1 THEN 2
                  WHEN l.featured > 0 THEN 1
                  WHEN l.stars > 0 THEN 0
                  ELSE -1
                END AS tier,
                CASE
                  WHEN l.demon > 0 THEN 6
                  WHEN l.auto_level > 0 THEN 0
                  WHEN l.difficulty >= 10 AND l.difficulty <= 60
                       AND MOD(l.difficulty, 10) = 0 THEN LEAST(5, l.difficulty DIV 10)
                  ELSE LEAST(5, GREATEST(0, l.difficulty))
                END AS difficulty_bucket,
                COUNT(*) AS amount,
                COALESCE(SUM(l.downloads), 0) AS downloads
             FROM levels l
             WHERE l.song_id = :song AND l.is_deleted = 0 AND (' . $visibility . ')
             GROUP BY tier, difficulty_bucket
             ORDER BY tier ASC, difficulty_bucket ASC'
        );
        $query->execute($params);

        $total = 0;
        $rated = 0;
        $ratedDownloads = 0;
        $groups = [];
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $amount = (int)$row['amount'];
            $total += $amount;
            $tier = (int)$row['tier'];
            if ($tier < 0) {
                continue;
            }
            $rated += $amount;
            $ratedDownloads += (int)$row['downloads'];
            $groups[] = $tier . ':' . (int)$row['difficulty_bucket'] . ':' . $amount;
        }

        return $total . ',' . $rated . ',' . $ratedDownloads . '#' . implode('|', $groups);
    }
}

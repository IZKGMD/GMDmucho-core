<?php
declare(strict_types=1);

namespace MuchoCore\Community;

use InvalidArgumentException;
use PDO;

final readonly class PublicRatingFeed
{
    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT = 50;

    public function __construct(private PDO $db) {}

    /** Only committed game rating actions for levels that are public and rated now. */
    public function read(?int $afterId = null, int $limit = self::DEFAULT_LIMIT): array
    {
        if (($afterId !== null && $afterId < 0) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('Invalid rating feed pagination.');
        }

        $sql = "SELECT m.id AS event_id, m.created_at, m.action,
                       l.level_id, l.name, l.stars, l.featured, l.epic,
                       l.account_id, a.username
                FROM moderation_logs m
                INNER JOIN levels l ON l.level_id=m.level_id
                INNER JOIN accounts a ON a.account_id=l.account_id
                WHERE m.action IN ('RATE_APPLIED','STAR_RATE_APPLIED')
                  AND l.is_deleted=0 AND l.is_unlisted=0 AND l.unlisted2=0
                  AND l.stars>0 AND a.is_active=1 AND a.is_banned=0";

        if ($afterId !== null) {
            $sql .= ' AND m.id>:after_id ORDER BY m.id ASC';
        } else {
            $sql .= ' ORDER BY m.id DESC';
        }
        $sql .= ' LIMIT :row_limit';

        $query = $this->db->prepare($sql);
        if ($afterId !== null) {
            $query->bindValue(':after_id', $afterId, PDO::PARAM_INT);
        }
        $query->bindValue(':row_limit', $limit + 1, PDO::PARAM_INT);
        $query->execute();

        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        if ($afterId === null) {
            $rows = array_reverse($rows);
        }

        $events = [];
        $cursor = $afterId ?? 0;
        foreach ($rows as $item) {
            $cursor = (int)$item['event_id'];
            $events[] = [
                'event_id' => $cursor,
                'occurred_at' => $item['created_at'],
                'type' => $item['action'] === 'RATE_APPLIED' ? 'full_rating' : 'star_rating',
                'level' => [
                    'id' => (int)$item['level_id'],
                    'name' => $item['name'],
                    'creator' => [
                        'account_id' => (int)$item['account_id'],
                        'name' => $item['username'],
                    ],
                    'stars' => (int)$item['stars'],
                    'award' => match ((int)$item['epic']) {
                        1 => 'epic',
                        2 => 'legendary',
                        3 => 'mythic',
                        default => (int)$item['featured'] > 0 ? 'featured' : null,
                    },
                ],
            ];
        }

        return [
            'events' => $events,
            'next_after_id' => $cursor,
            'has_more' => $afterId !== null && $more,
            'snapshot_truncated' => $afterId === null && $more,
        ];
    }
}

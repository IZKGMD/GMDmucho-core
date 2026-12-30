<?php
declare(strict_types=1);

namespace MuchoCore\Demonlist;

use InvalidArgumentException;
use PDO;

final class DemonlistCatalog
{
    public const MAIN_END = 75;
    public const EXTENDED_END = 150;
    private const PUBLIC_LEVEL = 'd.is_published=1 AND d.position IS NOT NULL AND l.demon=1 AND l.is_deleted=0 AND l.is_unlisted=0 AND l.unlisted2=0';

    public function __construct(private readonly PDO $db)
    {
    }

    public static function category(int $position): string
    {
        if ($position < 1) {
            throw new InvalidArgumentException('Invalid list position.');
        }
        return $position <= self::MAIN_END ? 'main' : ($position <= self::EXTENDED_END ? 'extended' : 'legacy');
    }

    public static function points(int $position): int
    {
        return $position >= 1 && $position <= self::EXTENDED_END ? self::EXTENDED_END + 1 - $position : 0;
    }

    public function levels(): array
    {
        return $this->db->query('SELECT d.level_id,d.position,l.name,a.username AS creator,
            m.verification_video_id
            FROM mucho_demonlist_levels d JOIN levels l ON l.level_id=d.level_id
            LEFT JOIN accounts a ON a.account_id=l.account_id
            LEFT JOIN mucho_demonlist_metadata m ON m.level_id=d.level_id
            WHERE ' . self::PUBLIC_LEVEL . ' ORDER BY d.position LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function metadata(int $levelId): array
    {
        $q = $this->db->prepare('SELECT m.verifier_account_id,m.verification_video_id,m.description,a.username AS verifier
            FROM mucho_demonlist_metadata m LEFT JOIN accounts a ON a.account_id=m.verifier_account_id
            WHERE m.level_id=?');
        $q->execute([$levelId]);
        $metadata = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $q = $this->db->prepare('SELECT c.account_id,a.username FROM mucho_demonlist_creators c
            JOIN accounts a ON a.account_id=c.account_id WHERE c.level_id=? ORDER BY c.account_id');
        $q->execute([$levelId]);
        $metadata['creators'] = $q->fetchAll(PDO::FETCH_ASSOC);
        return $metadata;
    }

    public function leaderboard(): array
    {
        $max = self::EXTENDED_END;
        return $this->db->query("SELECT a.account_id,a.username,COUNT(*) AS completions,
            SUM({$max}+1-d.position) AS points,MIN(d.position) AS hardest
            FROM mucho_demonlist_records r JOIN accounts a ON a.account_id=r.account_id
            JOIN mucho_demonlist_levels d ON d.level_id=r.level_id
            JOIN levels l ON l.level_id=d.level_id
            WHERE r.status='approved' AND a.is_active=1 AND a.is_banned=0
            AND d.position BETWEEN 1 AND {$max} AND " . self::PUBLIC_LEVEL . '
            GROUP BY a.account_id,a.username ORDER BY points DESC,hardest ASC,a.account_id ASC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function history(): array
    {
        return $this->db->query('SELECT h.level_id,h.previous_position,h.new_position,h.created_at,l.name
            FROM mucho_demonlist_history h JOIN mucho_demonlist_levels d ON d.level_id=h.level_id
            JOIN levels l ON l.level_id=h.level_id
            WHERE ' . self::PUBLIC_LEVEL . ' ORDER BY h.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveLevel(int $levelId, int $position, bool $published, int $adminId): void
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Demonlist changes require a transaction.');
        }
        $q = $this->db->prepare('SELECT position FROM mucho_demonlist_levels WHERE level_id=? FOR UPDATE');
        $q->execute([$levelId]);
        $previous = $q->fetchColumn();
        $previous = $previous === false || $previous === null ? null : (int)$previous;
        (new DemonlistService($this->db))->saveLevel($levelId, $position, $published);
        $next = $published ? $position : null;
        if ($previous !== $next) {
            $q = $this->db->prepare('INSERT INTO mucho_demonlist_history
                (level_id,previous_position,new_position,admin_id) VALUES (?,?,?,?)');
            $q->execute([$levelId,$previous,$next,$adminId]);
        }
    }

    public function saveMetadata(int $levelId, ?int $verifier, string $video, string $description, string $creatorIds): void
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Demonlist changes require a transaction.');
        }
        $video = trim($video);
        $videoId = $video === '' ? null : DemonlistService::videoId($video);
        if ($video !== '' && $videoId === null) {
            throw new InvalidArgumentException('Enter a valid HTTPS YouTube verification link.');
        }
        $description = trim($description);
        if (strlen($description) > 4000 || !preg_match('//u', $description)) {
            throw new InvalidArgumentException('Description must be valid UTF-8 and at most 4000 bytes.');
        }
        $creators = [];
        if (strlen($creatorIds) > 512) {
            throw new InvalidArgumentException('Too many creator IDs.');
        }
        if (trim($creatorIds) !== '') {
            foreach (explode(',', $creatorIds) as $value) {
                $id = filter_var(trim($value), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if ($id === false) {
                    throw new InvalidArgumentException('Creator IDs must be positive account IDs.');
                }
                $creators[$id] = $id;
            }
        }
        if (count($creators) > 20) {
            throw new InvalidArgumentException('A maximum of 20 co-creators is supported.');
        }
        $accounts = $creators;
        if ($verifier !== null) {
            if ($verifier < 1) {
                throw new InvalidArgumentException('Invalid verifier account ID.');
            }
            $accounts[$verifier] = $verifier;
        }
        if ($accounts) {
            $q = $this->db->prepare('SELECT COUNT(*) FROM accounts WHERE account_id IN (' .
                implode(',', array_fill(0, count($accounts), '?')) . ')');
            $q->execute(array_values($accounts));
            if ((int)$q->fetchColumn() !== count($accounts)) {
                throw new InvalidArgumentException('One or more specified accounts do not exist.');
            }
        }
        $q = $this->db->prepare('INSERT INTO mucho_demonlist_metadata
            (level_id,verifier_account_id,verification_video_id,description) VALUES (?,?,?,?)
            ON DUPLICATE KEY UPDATE verifier_account_id=VALUES(verifier_account_id),
            verification_video_id=VALUES(verification_video_id),description=VALUES(description)');
        $q->execute([$levelId,$verifier,$videoId,$description]);
        $q = $this->db->prepare('DELETE FROM mucho_demonlist_creators WHERE level_id=?');
        $q->execute([$levelId]);
        $q = $this->db->prepare('INSERT INTO mucho_demonlist_creators (level_id,account_id) VALUES (?,?)');
        foreach ($creators as $id) {
            $q->execute([$levelId,$id]);
        }
    }
}

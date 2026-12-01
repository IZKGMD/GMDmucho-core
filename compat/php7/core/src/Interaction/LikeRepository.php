<?php
declare(strict_types=1);

namespace MuchoCore\Interaction;

use PDO;
use RuntimeException;
use Throwable;

final class LikeRepository
{
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function addLike(
        int $itemId,
        int $type,
        int $accountId,
        bool $isLike,
        string $ip = ''
    ): bool {
        switch ($type) {
            case 1: $table = 'levels'; $pk = 'level_id'; break;
            case 2: $table = 'comments'; $pk = 'id'; break;
            case 3: $table = 'account_comments'; $pk = 'id'; break;
            case 4: $table = 'mucho_level_lists'; $pk = 'list_id'; break;
            default: throw new RuntimeException('Invalid like type');
        }

        if ($itemId <= 0 || $accountId < 0) {
            return false;
        }

        $this->db->beginTransaction();

        try {
            // Lock the target before checking or changing votes. This makes
            // concurrent votes for the same item serialize even when a voter
            // has no existing row yet, and blocks votes on deleted targets.
            $visibility = $type === 1 ? " AND is_deleted=0" : "";
            $target = $this->db->prepare(
                "SELECT account_id FROM `{$table}`
                 WHERE `{$pk}`=:id{$visibility} FOR UPDATE"
            );
            $target->execute(['id' => $itemId]);
            $owner = $target->fetchColumn();
            if ($owner === false || ($accountId > 0 && (int)$owner === $accountId)) {
                $this->db->rollBack();
                return false;
            }

            if ($accountId > 0) {
                // Authenticated votes are keyed by account, not source IP.
                $q = $this->db->prepare(
                    'SELECT id, is_like
                     FROM likes
                     WHERE item_id=:item
                       AND type=:type
                       AND account_id=:account
                     LIMIT 1
                     FOR UPDATE'
                );
                $q->execute([
                    'item' => $itemId,
                    'type' => $type,
                    'account' => $accountId,
                ]);
            } else {
                $ip = trim($ip);
                if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                    $this->db->rollBack();
                    return false;
                }

                $q = $this->db->prepare(
                    'SELECT id, is_like
                     FROM likes
                     WHERE item_id=:item
                       AND type=:type
                       AND account_id=0
                       AND ip=:ip
                     LIMIT 1
                     FOR UPDATE'
                );
                $q->execute([
                    'item' => $itemId,
                    'type' => $type,
                    'ip' => $ip,
                ]);
            }

            $existing = $q->fetch(PDO::FETCH_ASSOC);

            if ($existing) {
                // Do not infer the meaning of historically corrupted votes.
                if (!in_array((string)$existing['is_like'], ['0', '1'], true)) {
                    $this->db->rollBack();
                    return false;
                }
                $oldLike = (int)$existing['is_like'] === 1;
                if ($oldLike === $isLike) {
                    $this->db->rollBack();
                    return true; // A duplicate request is an idempotent success.
                }

                $q = $this->db->prepare(
                    'UPDATE likes SET is_like=:is_like WHERE id=:id'
                );
                $q->execute([
                    'is_like' => $isLike ? 1 : 0,
                    'id' => (int)$existing['id'],
                ]);
                // Switching -1 -> +1 (or the reverse) changes net score by 2.
                $delta = ($isLike ? 1 : -1) - ($oldLike ? 1 : -1);
            } else {
                $q = $this->db->prepare(
                    'INSERT INTO likes
                     (item_id,type,account_id,ip,is_like)
                     VALUES (:item,:type,:account,:ip,:like)'
                );
                $q->execute([
                    'item' => $itemId,
                    'type' => $type,
                    'account' => $accountId,
                    'ip' => $accountId > 0 ? '' : $ip,
                    'like' => $isLike ? 1 : 0,
                ]);
                $delta = $isLike ? 1 : -1;
            }

            $q = $this->db->prepare(
                'UPDATE `'.$table.'`
                 SET likes = likes + :amount
                 WHERE `'.$pk.'` = :id'
            );
            $q->execute([
                'amount' => $delta,
                'id' => $itemId,
            ]);

            if ($q->rowCount() !== 1) {
                throw new RuntimeException('Like target not found');
            }

            if (!$this->db->commit()) {
                throw new RuntimeException('Unable to commit vote');
            }
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}

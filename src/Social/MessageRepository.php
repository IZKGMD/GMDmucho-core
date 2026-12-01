<?php
declare(strict_types=1);

namespace MuchoCore\Social;

use PDO;

final readonly class MessageRepository
{
    private const PAGE_SIZE = 10;

    public function __construct(private PDO $pdo) {}

    public function isMessageBanned(int $accountId): bool
    {
        return \MuchoCore\Moderation\Gd2209Restrictions::active(
            $this->pdo, $accountId, 'message'
        );
    }

    public function send(
        int $from,
        int $to,
        string $subject,
        string $body
    ): bool {
        $q = $this->pdo->prepare(
            'INSERT INTO messages
             (account_id,to_account_id,subject,body,content_format)
             VALUES (:f,:t,:s,:b,1)'
        );

        return $q->execute([
            'f'=>$from,
            't'=>$to,
            's'=>$subject,
            'b'=>$body,
        ]);
    }

    public function list(
        int $accountId,
        bool $sent,
        int $page
    ): array {
        $offset = max(0, $page) * self::PAGE_SIZE;

        if ($sent) {
            $sql =
                "SELECT m.id,m.account_id,m.to_account_id,
                        m.subject,m.content_format,m.is_read,m.created_at,
                        COALESCE(p.user_id,a.account_id) AS to_user_id,
                        a.username AS to_username,
                        COALESCE((SELECT c.tag FROM mucho_clan_members cm INNER JOIN mucho_clans c ON c.clan_id=cm.clan_id WHERE cm.account_id=a.account_id LIMIT 1), '') AS to_clan_tag
                 FROM messages m
                 JOIN accounts a
                   ON a.account_id=m.to_account_id
                 LEFT JOIN profiles p
                   ON p.account_id=a.account_id
                 WHERE m.account_id=:id
                   AND m.is_sender_deleted=0
                 ORDER BY m.id DESC
                 LIMIT 10 OFFSET {$offset}";
        } else {
            $sql =
                "SELECT m.id,m.account_id,m.to_account_id,
                        m.subject,m.content_format,m.is_read,m.created_at,
                        COALESCE(p.user_id,a.account_id) AS user_id,a.username,
                        COALESCE((SELECT c.tag FROM mucho_clan_members cm INNER JOIN mucho_clans c ON c.clan_id=cm.clan_id WHERE cm.account_id=a.account_id LIMIT 1), '') AS clan_tag
                 FROM messages m
                 JOIN accounts a
                   ON a.account_id=m.account_id
                 LEFT JOIN profiles p
                   ON p.account_id=a.account_id
                 WHERE m.to_account_id=:id
                   AND m.is_receiver_deleted=0
                 ORDER BY m.id DESC
                 LIMIT 10 OFFSET {$offset}";
        }

        $q = $this->pdo->prepare($sql);
        $q->execute(['id'=>$accountId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function count(int $accountId, bool $sent): int
    {
        $where = $sent
            ? 'account_id=:id AND is_sender_deleted=0'
            : 'to_account_id=:id AND is_receiver_deleted=0';

        $q = $this->pdo->prepare(
            "SELECT COUNT(*) FROM messages WHERE $where"
        );
        $q->execute(['id'=>$accountId]);
        return (int)$q->fetchColumn();
    }

    public function read(int $messageId, int $accountId): ?array
    {
        $q = $this->pdo->prepare(
            'SELECT m.*,
                    COALESCE(pf.user_id,af.account_id) AS user_id,af.username,
                    COALESCE(pt.user_id,at.account_id) AS to_user_id,
                    at.username AS to_username
             FROM messages m
             JOIN accounts af ON af.account_id=m.account_id
             LEFT JOIN profiles pf ON pf.account_id=af.account_id
             JOIN accounts at ON at.account_id=m.to_account_id
             LEFT JOIN profiles pt ON pt.account_id=at.account_id
             WHERE m.id=:mid
               AND (
                    (m.account_id=:sender_aid AND m.is_sender_deleted=0)
                    OR (m.to_account_id=:receiver_aid AND m.is_receiver_deleted=0)
               )
             LIMIT 1'
        );
        $q->execute([
            'mid'=>$messageId,
            'sender_aid'=>$accountId,
            'receiver_aid'=>$accountId
        ]);
        $m = $q->fetch(PDO::FETCH_ASSOC);

        if (!$m) {
            return null;
        }

        if (
            (int)$m['to_account_id'] === $accountId &&
            (int)$m['is_read'] === 0
        ) {
            $this->pdo->prepare(
                'UPDATE messages
                 SET is_read=1
                 WHERE id=:id
                   AND to_account_id=:recipient
                   AND is_receiver_deleted=0
                   AND is_read=0'
            )->execute(['id'=>$messageId, 'recipient'=>$accountId]);

            $m['is_read'] = 1;
        }

        return $m;
    }

    public function delete(
        int $messageId,
        int $accountId,
        bool $sent
    ): bool {
        return $this->deleteMany([$messageId], $accountId, $sent ? 1 : 0);
    }

    /** Hide at most one page of messages, only in the caller's own mailbox. */
    public function deleteMany(array $ids, int $accountId, int $direction): bool
    {
        if ($accountId <= 0 || $ids === [] || count($ids) > self::PAGE_SIZE
            || !in_array($direction, [-1, 0, 1], true)) {
            return false;
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id <= 0) {
                return false;
            }
        }
        $ids = array_values(array_unique($ids));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        if ($direction === -1) {
            // Legacy bulk requests omit the mailbox direction. Change only
            // the actor's copy, even when the batch mixes inbox and outbox.
            $sql = "UPDATE messages
                SET is_sender_deleted=CASE WHEN account_id=? THEN 1 ELSE is_sender_deleted END,
                    is_receiver_deleted=CASE WHEN to_account_id=? THEN 1 ELSE is_receiver_deleted END
                WHERE id IN ($marks)
                  AND ((account_id=? AND is_sender_deleted=0)
                    OR (to_account_id=? AND is_receiver_deleted=0))";
            $params = array_merge([$accountId, $accountId], $ids, [$accountId, $accountId]);
        } else {
            $field = $direction === 1 ? 'is_sender_deleted' : 'is_receiver_deleted';
            $owner = $direction === 1 ? 'account_id' : 'to_account_id';
            $sql = "UPDATE messages SET $field=1
                WHERE id IN ($marks) AND $owner=? AND $field=0";
            $params = array_merge($ids, [$accountId]);
        }
        $q = $this->pdo->prepare($sql);
        $q->execute($params);
        return $q->rowCount() > 0;
    }
}

<?php

declare(strict_types=1);

namespace MuchoCore\Social;

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Protocol\ProtocolText;
use PDO;

/**
 * Notification inbox for native 2.209 events.
 *
 * Uses the GD 2.209 key layout published by GD Docs. Only follow
 * notifications are emitted until other event types have verified mapping.
 * No currency is awarded by claiming: reward rules are not yet verified.
 */
final readonly class NotificationService
{
    public function __construct(
        private PDO $db,
        private AccountAuthenticator $auth,
    ) {}

    public function list(int $accountId, string $credential, int $page): string
    {
        $this->auth->authenticate($accountId, $credential);
        $page = max(0, min(1000, $page));
        $offset = $page * 20;
        $count = $this->db->prepare(
            "SELECT COUNT(*) FROM mucho_notifications n
             INNER JOIN accounts a ON a.account_id=n.actor_account_id
             WHERE n.account_id=:account AND n.notification_type='follow'"
        );
        $count->execute(['account' => $accountId]);
        $total = (int)$count->fetchColumn();

        $stmt = $this->db->prepare(
            "SELECT n.id,n.notification_type,n.source_id,n.is_read,n.reward_claimed,
                    n.created_at,n.actor_account_id,a.username
             FROM mucho_notifications n
             INNER JOIN accounts a ON a.account_id=n.actor_account_id
             WHERE n.account_id=:account AND n.notification_type='follow'
             ORDER BY n.id DESC
             LIMIT 20 OFFSET {$offset}"
        );
        $stmt->execute(['account' => $accountId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            return '-2';
        }

        $items = [];
        $now = time();
        foreach ($rows as $row) {
            $items[] = self::encodeNotification($row, $now);
        }
        return implode('|', $items) . '#' . $total . ':' . $offset . ':20';
    }

    /**
     * Native GD 2.209 notification keys, as documented at
     * https://boomlings.dev/resources/server/notification
     *
     * Only 'follow' is currently persisted by PHP 8's notification writers.
     * Field 9 is a level ID, never a Unix timestamp or actor ID.
     *
     * @param array<string,mixed> $row
     */
    public static function encodeNotification(array $row, ?int $now = null): string
    {
        if ((string)($row['notification_type'] ?? '') !== 'follow') {
            throw new \InvalidArgumentException('Unsupported notification event type.');
        }

        $username = ProtocolText::username((string)($row['username'] ?? 'Player'));
        $created = strtotime((string)($row['created_at'] ?? ''));
        $elapsed = $created === false ? 0 : max(0, ($now ?? time()) - $created);
        // Sub-minute ages are shown as a stable new notification in both runtimes.
        // Exact seconds are not actionable and cause nondeterministic parity tests.
        if ($elapsed < 60) {
            $elapsed = 0;
        }
        $age = '0 seconds';
        foreach ([
            [31536000, 'year'],
            [2592000, 'month'],
            [604800, 'week'],
            [86400, 'day'],
            [3600, 'hour'],
            [60, 'minute'],
            [1, 'second'],
        ] as [$duration, $unit]) {
            if ($elapsed < $duration) {
                continue;
            }
            $count = intdiv($elapsed, $duration);
            $age = $count . ' ' . $unit . ($count === 1 ? '' : 's');
            break;
        }

        $encode = static fn(string $text): string =>
            strtr(base64_encode($text), '+/', '-_');

        // Field 2 type 13 is the documented follower notification class.
        // The event wording needs confirmation against the actual 2.209 UI.
        return implode(':', [
            1, (int)$row['id'],
            2, 13,
            3, '',
            4, $encode('New follower'),
            5, $encode($username . ' started following you.'),
            6, $age,
            7, (int)($row['is_read'] ?? 0) === 0 ? 1 : 0,
            8, 0,
            9, 0,
            10, '',
            11, 0,
            12, 0,
            13, 0,
            14, 0,
            15, (int)$row['actor_account_id'],
            16, $username,
        ]);
    }

    /**
     * Claiming verifies ownership and is idempotent, without inventing an
     * unsupported RobTop reward amount/currency. Full reward parity is pending.
     */
    public function claim(int $accountId, string $credential, int $notificationId): bool
    {
        $this->auth->authenticate($accountId, $credential);
        if ($notificationId <= 0) {
            return false;
        }
        $stmt = $this->db->prepare(
            "UPDATE mucho_notifications
             SET reward_claimed=1,is_read=1
             WHERE id=:id AND account_id=:account
               AND notification_type='follow' AND reward_claimed=0"
        );
        $stmt->execute(['id' => $notificationId, 'account' => $accountId]);
        return $stmt->rowCount() === 1;
    }
}

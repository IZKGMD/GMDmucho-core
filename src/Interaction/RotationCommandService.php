<?php
declare(strict_types=1);

namespace MuchoCore\Interaction;

use DateTimeImmutable;
use DateTimeZone;
use MuchoCore\User\GameRole;
use PDO;

final class RotationCommandService
{
    const DEFAULT_REWARDS = '7,100,8,10';
    const MAX_EVENT_MINUTES = 10080;
    const MAX_REWARD_AMOUNT = 100000;

    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    private static function kind(string $command): string
    {
        $commands = [
            '!daily' => 'daily', '!da' => 'daily',
            '!weekly' => 'weekly', '!w' => 'weekly',
            '!event' => 'event', '!ev' => 'event',
        ];
        return $commands[strtolower($command)] ?? '';
    }

    public static function supports(string $command): bool
    {
        return self::kind($command) !== '';
    }

    public static function validRewards(string $rewards): bool
    {
        $parts = explode(',', $rewards);
        if (count($parts) < 2 || count($parts) > 4 || count($parts) % 2 !== 0) {
            return false;
        }
        $used = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            $type = $parts[$i];
            $amount = $parts[$i + 1];
            if (!in_array($type, ['7', '8'], true) || isset($used[$type])
                || !preg_match('/^[1-9][0-9]{0,5}$/D', $amount)
                || (int)$amount > self::MAX_REWARD_AMOUNT) {
                return false;
            }
            $used[$type] = true;
        }
        return true;
    }

    public function execute(int $accountId, int $levelId, string $command): array
    {
        $parts = preg_split('/\s+/', trim($command)) ?: [];
        $kind = self::kind((string)($parts[0] ?? ''));
        if ($kind === '' || $accountId <= 0 || $levelId <= 0) {
            return [false, 'Invalid rotation command.'];
        }
        $duration = 0;
        $rewards = self::DEFAULT_REWARDS;
        if ($kind === 'event') {
            if (!isset($parts[1]) || !preg_match('/^[1-9][0-9]{0,4}$/D', $parts[1])
                || (int)$parts[1] > self::MAX_EVENT_MINUTES) {
                return [false, 'Usage: !event <minutes> [7 amount] [8 amount].'];
            }
            $duration = (int)$parts[1];
            if (count($parts) > 2) {
                $rewards = implode(',', array_slice($parts, 2));
            }
            if (!self::validRewards($rewards)) {
                return [false, 'Invalid event rewards. Use type 7 or 8 with a positive amount.'];
            }
        } elseif (count($parts) !== 1) {
            return [false, 'Usage: !' . $kind . ' without arguments.'];
        }

        if ($this->db->inTransaction()) {
            return [false, 'Rotation scheduler is busy.'];
        }

        // All writers through this service serialize by database and rotation kind.
        $database = (string)$this->db->query('SELECT DATABASE()')->fetchColumn();
        $lockName = 'mc_rotation_' . substr(hash('sha256', $database . ':' . $kind), 0, 40);
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 5)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) {
            return [false, 'Rotation scheduler is busy. Try again.'];
        }

        try {
            $this->db->beginTransaction();
            $actor = $this->db->prepare(
                "SELECT NULLIF(r.code, '') AS role_code, a.role AS legacy_role
                 FROM accounts a LEFT JOIN roles r ON r.id=a.role_id
                 WHERE a.account_id=? AND a.is_active=1 AND a.is_banned=0 FOR UPDATE"
            );
            $actor->execute([$accountId]);
            $row = $actor->fetch(PDO::FETCH_ASSOC);
            $role = GameRole::USER;
            if ($row) {
                try {
                    $role = GameRole::normalize((string)($row['role_code'] ?? $row['legacy_role']));
                } catch (\InvalidArgumentException $ignored) {
                    $role = GameRole::USER;
                }
            }
            if (!in_array($role, [GameRole::OWNER, GameRole::ELDER_MODERATOR], true)) {
                $this->db->rollBack();
                return [false, 'Rotation commands require Owner or Elder Moderator.'];
            }

            $level = $this->db->prepare(
                'SELECT level_id FROM levels WHERE level_id=? AND is_deleted=0
                 AND is_unlisted=0 AND unlisted2=0 FOR UPDATE'
            );
            $level->execute([$levelId]);
            if (!$level->fetchColumn()) {
                $this->db->rollBack();
                return [false, 'Only public levels can be scheduled.'];
            }

            $utc = new DateTimeZone('UTC');
            $now = new DateTimeImmutable((string)$this->db->query('SELECT UTC_TIMESTAMP()')->fetchColumn(), $utc);
            $duplicate = $this->db->prepare(
                'SELECT COUNT(*) FROM mucho_daily_rotation
                 WHERE kind=? AND level_id=? AND enabled=1'
            );
            $duplicate->execute([$kind, $levelId]);
            if ((int)$duplicate->fetchColumn() > 0) {
                $this->db->rollBack();
                return [false, 'This level is already scheduled for ' . $kind . '.'];
            }

            if ($kind === 'event') {
                $start = $now;
                $end = $now->modify('+' . $duration . ' minutes');
                $overlap = $this->db->prepare(
                    "SELECT COUNT(*) FROM mucho_daily_rotation WHERE kind='event' AND enabled=1
                     AND starts_at < ? AND ends_at > ?"
                );
                $overlap->execute([$end->format('Y-m-d H:i:s'), $start->format('Y-m-d H:i:s')]);
                if ((int)$overlap->fetchColumn() > 0) {
                    $this->db->rollBack();
                    return [false, 'Another event overlaps this time.'];
                }
            } else {
                $start = $now->modify($kind === 'daily' ? 'tomorrow midnight' : 'next monday midnight');
                $tail = $this->db->prepare(
                    'SELECT MAX(ends_at) FROM mucho_daily_rotation
                     WHERE kind=? AND enabled=1 AND ends_at>?'
                );
                $tail->execute([$kind, $now->format('Y-m-d H:i:s')]);
                $last = $tail->fetchColumn();
                if (is_string($last) && $last !== '') {
                    $next = new DateTimeImmutable($last, $utc);
                    if ($next > $start) {
                        $start = $next;
                        if ($kind === 'daily' && $start->format('H:i:s') !== '00:00:00') {
                            $start = $start->modify('tomorrow midnight');
                        } elseif ($kind === 'weekly' && ($start->format('N') !== '1' || $start->format('H:i:s') !== '00:00:00')) {
                            $start = $start->modify('next monday midnight');
                        }
                    }
                }
                $end = $start->modify($kind === 'daily' ? '+1 day' : '+7 days');
            }

            $insert = $this->db->prepare(
                'INSERT INTO mucho_daily_rotation (kind,level_id,enabled,starts_at,ends_at,event_rewards)
                 VALUES (?,?,1,?,?,?)'
            );
            $insert->execute([$kind, $levelId, $start->format('Y-m-d H:i:s'),
                $end->format('Y-m-d H:i:s'), $rewards]);
            $id = (int)$this->db->lastInsertId();
            $details = json_encode([
                'rotation_id' => $id,
                'kind' => $kind,
                'starts_at' => $start->format('Y-m-d H:i:s'),
                'ends_at' => $end->format('Y-m-d H:i:s'),
                'event_rewards' => $kind === 'event' ? $rewards : null,
            ]);
            $audit = $this->db->prepare(
                'INSERT INTO moderation_logs (moderator_account_id,level_id,action,details)
                 VALUES (?,?,?,?)'
            );
            $audit->execute([$accountId, $levelId, 'COMMENT_COMMAND_' . strtoupper($kind), $details]);
            $this->db->commit();

            return [true, ucfirst($kind) . ' scheduled: ' . $start->format('Y-m-d H:i') . ' UTC.'];
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$lockName]);
        }
    }
}

<?php

declare(strict_types=1);

namespace MuchoCore\User;

use PDO;
use RuntimeException;

/**
 * Bounded, opt-in telemetry of authenticated profile updates, not proof of
 * cheating. Call while holding the profile lock inside the writer transaction.
 */
final class ProfileScoreObservation
{
    const HISTORY_LIMIT = 16;

    private static function fields(): array
    {
        return array_fill_keys(['stars', 'moons', 'demons', 'diamonds', 'secret_coins', 'user_coins'], true);
    }

    public static function enabled(): bool
    {
        $raw = $_ENV['MUCHO_PROFILE_SCORE_OBSERVATION'] ?? getenv('MUCHO_PROFILE_SCORE_OBSERVATION');
        return in_array(strtolower(trim((string)$raw)), ['1', 'true', 'yes', 'on'], true);
    }

    public static function record(PDO $db, int $accountId, array $fields)
    {
        if (!$db->inTransaction()) {
            throw new RuntimeException('Profile observation requires an active transaction.');
        }
        $submitted = array_intersect_key($fields, self::fields());
        if ($submitted === []) {
            return;
        }

        // All selected identifiers come from the fixed allowlist above.
        $columns = implode(',', array_keys($submitted));
        $query = $db->prepare('SELECT '.$columns.' FROM profiles WHERE account_id=? FOR UPDATE');
        if (!$query->execute([$accountId])) {
            throw new RuntimeException('Unable to lock profile observation.');
        }
        $row = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if (!$row) {
            // No established baseline; never infer a delta from a new profile.
            return;
        }

        $before = $after = $delta = [];
        $growth = $decrease = false;
        foreach ($submitted as $key => $value) {
            $old = (int)$row[$key];
            $new = (int)$value;
            if ($old === $new) {
                continue;
            }
            $before[$key] = $old;
            $after[$key] = $new;
            $delta[$key] = $new - $old;
            $growth = $growth || $new > $old;
            $decrease = $decrease || $new < $old;
        }
        if ($delta === []) {
            return;
        }

        // The profile row lock serializes slot assignment for this account.
        $sequence = $db->prepare('SELECT sequence_no FROM mucho_profile_score_observations WHERE account_id=? ORDER BY sequence_no DESC LIMIT 1 FOR UPDATE');
        if (!$sequence->execute([$accountId])) {
            throw new RuntimeException('Unable to resolve profile observation sequence.');
        }
        $next = (int)$sequence->fetchColumn() + 1;
        $sequence->closeCursor();
        $write = $db->prepare('INSERT INTO mucho_profile_score_observations
            (account_id,slot,sequence_no,kind,previous_stats,submitted_stats,deltas)
            VALUES (?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE sequence_no=VALUES(sequence_no), observed_at=CURRENT_TIMESTAMP,
                kind=VALUES(kind),previous_stats=VALUES(previous_stats),
                submitted_stats=VALUES(submitted_stats),deltas=VALUES(deltas)');
        if (!$write->execute([
            $accountId, ($next - 1) % self::HISTORY_LIMIT, $next,
            $growth && $decrease ? 'mixed' : ($growth ? 'growth' : 'decrease'),
            json_encode($before), json_encode($after), json_encode($delta),
        ])) {
            throw new RuntimeException('Unable to write profile observation.');
        }
    }
}

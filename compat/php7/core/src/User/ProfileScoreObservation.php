<?php

declare(strict_types=1);

namespace MuchoCore\User;

use MuchoCore\Core\Environment;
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
        $raw = Environment::get('MUCHO_PROFILE_SCORE_OBSERVATION', '0');
        return in_array(strtolower(trim((string)$raw)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Isolate optional telemetry failures without abandoning the caller's
     * transaction. Never continue if a deadlock or connection failure has
     * invalidated that transaction, or the savepoint cannot be restored.
     */
    public static function recordBestEffort(PDO $db, int $accountId, array $fields)
    {
        if (!$db->inTransaction()) {
            throw new RuntimeException('Profile observation requires an active transaction.');
        }
        if (array_intersect_key($fields, self::fields()) === []) {
            return;
        }
        if ($db->exec('SAVEPOINT mucho_profile_observation') === false) {
            throw new RuntimeException('Unable to isolate profile observation.');
        }
        try {
            self::record($db, $accountId, $fields);
        } catch (RuntimeException $error) {
            if (!$db->inTransaction()) {
                throw $error;
            }
            if ($error instanceof \PDOException) {
                $state = (string)($error->errorInfo[0] ?? $error->getCode());
                $driver = (int)($error->errorInfo[1] ?? 0);
                if (substr($state, 0, 2) === '08' || substr($state, 0, 2) === '40'
                    || in_array($driver, [1213, 2006, 2013], true)) {
                    throw $error;
                }
            }
            if ($db->exec('ROLLBACK TO SAVEPOINT mucho_profile_observation') === false
                || !$db->inTransaction()) {
                throw new RuntimeException('Unable to restore profile transaction.', 0, $error);
            }
            // No SQL, credentials or player data in the diagnostic.
            error_log('MuchoCore: optional profile observation unavailable.');
        }
        if (!$db->inTransaction() || $db->exec('RELEASE SAVEPOINT mucho_profile_observation') === false) {
            throw new RuntimeException('Unable to release profile observation savepoint.');
        }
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

    /**
     * Read-only, bounded review signals. A score snapshot is not a play
     * session: offline progress, imports and restores can look unusual.
     */
    public static function review(PDO $db, int $accountId): array
    {
        if ($accountId <= 0) {
            throw new RuntimeException('Invalid account ID.');
        }
        $q = $db->prepare('SELECT sequence_no,UNIX_TIMESTAMP(observed_at) AS observed_at,
            previous_stats,submitted_stats FROM mucho_profile_score_observations
            WHERE account_id=? ORDER BY sequence_no ASC LIMIT 16');
        if (!$q->execute([$accountId])) {
            throw new RuntimeException('Unable to read profile observations.');
        }
        $now = time();
        $report = self::summarize($q->fetchAll(PDO::FETCH_ASSOC), $now);
        $q->closeCursor();
        $report['completion_context'] = self::completionContext($db, $accountId, $now);
        return $report;
    }

    /**
     * Only count gains above an observed high-water mark, within a recent
     * continuous per-counter history. Never use an unobserved baseline or
     * count a rollback followed by restoration as newly earned progress.
     */
    public static function summarize(array $rows, int $now): array
    {
        $cutoff = $now - 600;
        $thresholds = ['stars'=>1000,'moons'=>1000,'demons'=>100,'diamonds'=>2000,
            'secret_coins'=>50,'user_coins'=>500];
        $totals = array_fill_keys(array_keys($thresholds), 0);
        $state = [];
        $lastSequence = null;
        $lastTime = null;
        $observations = 0;
        foreach (array_slice($rows, -self::HISTORY_LIMIT) as $row) {
            $seq = (int)($row['sequence_no'] ?? 0);
            $at = (int)($row['observed_at'] ?? 0);
            $before = json_decode((string)($row['previous_stats'] ?? ''), true);
            $after = json_decode((string)($row['submitted_stats'] ?? ''), true);
            if ($seq <= 0 || $at <= 0 || $at > $now || !is_array($before) || !is_array($after)) {
                $state = [];
                $lastSequence = $lastTime = null;
                continue;
            }
            if ($lastSequence !== null && ($seq !== $lastSequence + 1 || $at < $lastTime)) {
                $state = [];
            }
            $lastSequence = $seq;
            $lastTime = $at;
            $observations++;
            foreach ($thresholds as $key => $threshold) {
                if (!array_key_exists($key, $before) && !array_key_exists($key, $after)) {
                    continue;
                }
                $old = $before[$key] ?? null;
                $new = $after[$key] ?? null;
                if (!is_int($old) || !is_int($new) || $old < 0 || $new < 0) {
                    unset($state[$key]);
                    continue;
                }
                $prior = $state[$key] ?? null;
                if ($prior === null || $prior['value'] !== $old) {
                    $state[$key] = ['value'=>$new,'peak'=>max($old,$new),'at'=>$at];
                    continue;
                }
                $peak = $prior['peak'];
                if ($prior['at'] >= $cutoff && $at >= $cutoff) {
                    $totals[$key] += max(0, $new - $peak);
                }
                $state[$key] = ['value'=>$new,'peak'=>max($peak,$new),'at'=>$at];
            }
        }
        $signals = [];
        foreach ($thresholds as $key => $threshold) {
            if ($totals[$key] >= $threshold) {
                $signals[] = $key;
            }
        }
        return [
            'status' => $signals !== [] ? 'review' : 'no_signal',
            'window_seconds' => 600,
            'observations' => $observations,
            'new_high_water_growth' => $totals,
            'signals' => $signals,
            'enforcement' => false,
        ];
    }

    /**
     * Server-recorded best scores provide context, not proof of new rewards.
     * A recent update can be a replay; offline progress need not appear here.
     * No inference about cheating or earned stars is made from this sample.
     */
    public static function completionContext(PDO $db, int $accountId, int $now): array
    {
        if ($accountId <= 0) {
            throw new RuntimeException('Invalid account ID.');
        }
        $result = ['available'=>true,'complete_sample'=>true,'window_seconds'=>600,
            'classic_records'=>0,'timely_records'=>0,'platformer_records'=>0,
            'distinct_rated_levels'=>0,'current_rated_stars'=>0,
            'flagged_records'=>0,'unassessed_records'=>0,'proof_of_progress'=>false];
        $levels = [];
        $queries = [
            'classic' => "SELECT s.level_id,s.is_daily, l.stars,
                e.status AS integrity_status,e.risk_score
                FROM mucho_level_scores s
                JOIN levels l ON l.level_id=s.level_id AND l.is_deleted=0
                LEFT JOIN mucho_score_integrity_events e ON e.score_id=s.score_id
                  AND e.score_type=CASE WHEN s.is_daily=1 THEN 'regular_daily' ELSE 'regular' END
                WHERE s.account_id=? AND s.updated_at BETWEEN ? AND ? AND s.percent=100
                AND l.length<>5 ORDER BY s.updated_at DESC,s.score_id DESC LIMIT 501",
            'platformer' => "SELECT s.level_id,0 AS is_daily,l.stars,
                e.status AS integrity_status,e.risk_score
                FROM mucho_platformer_scores s
                JOIN levels l ON l.level_id=s.level_id AND l.is_deleted=0 AND l.length=5
                LEFT JOIN mucho_score_integrity_events e ON e.score_id=s.score_id
                  AND e.score_type='platformer'
                WHERE s.account_id=? AND s.updated_at BETWEEN ? AND ? AND s.time_ms>0
                ORDER BY s.updated_at DESC,s.score_id DESC LIMIT 501",
        ];
        try {
            foreach ($queries as $mode => $sql) {
                $q = $db->prepare($sql);
                if (!$q->execute([$accountId, $now - 600, $now])) {
                    throw new RuntimeException('Unable to read completion context.');
                }
                $rows = $q->fetchAll(PDO::FETCH_ASSOC);
                $q->closeCursor();
                if (count($rows) > 500) {
                    $result['complete_sample'] = false;
                    $rows = array_slice($rows, 0, 500);
                }
                foreach ($rows as $row) {
                    $kind = $mode === 'platformer' ? 'platformer_records'
                        : ((int)$row['is_daily'] === 1 ? 'timely_records' : 'classic_records');
                    $result[$kind]++;
                    $status = $row['integrity_status'];
                    if ($status === null || !in_array($status, ['trusted','reviewed','suspicious','quarantined'], true)) {
                        $result['unassessed_records']++;
                    } elseif (in_array($status, ['suspicious','quarantined'], true)) {
                        $result['flagged_records']++;
                    }
                    $stars = (int)$row['stars'];
                    if ($stars >= 1 && $stars <= 10) {
                        $levels[(string)$row['level_id']] = $stars;
                    }
                }
            }
        } catch (\Throwable $error) {
            // Older/partially migrated installations may lack score tables.
            // Never replace missing evidence with a misleading zero count.
            return ['available'=>false,'complete_sample'=>false,'proof_of_progress'=>false];
        }
        $result['distinct_rated_levels'] = count($levels);
        $result['current_rated_stars'] = array_sum($levels);
        return $result;
    }
}

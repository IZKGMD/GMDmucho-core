<?php

declare(strict_types=1);

namespace MuchoCore\Score;

use PDO;
use Throwable;

final class ScoreIntegrity
{
    public const STATUS_TRUSTED = 'trusted';
    public const STATUS_UNASSESSED = 'unassessed';
    public const STATUS_SUSPICIOUS = 'suspicious';
    public const STATUS_QUARANTINED = 'quarantined';

    public static function evaluateRegular(
        int $percent,
        int $attempts,
        int $clicks,
        int $playTime,
        string $progresses,
        array $missing = []
    ): array {
        $risk = 0;
        $reasons = [];

        if (!in_array('play_time', $missing, true) && $percent >= 90 && $playTime > 0 && $playTime < 2) {
            $risk += 80;
            $reasons[] = 'near_complete_in_under_2s';
        } elseif (!in_array('play_time', $missing, true) && $percent === 100 && $playTime > 0 && $playTime < 5) {
            $risk += 60;
            $reasons[] = 'complete_in_under_5s';
        }

        if (!in_array('attempts', $missing, true) && $percent >= 95 && $attempts <= 1) {
            $risk += 55;
            $reasons[] = 'near_complete_with_one_attempt';
        }

        if (!in_array('clicks', $missing, true) && $percent >= 90 && $clicks <= 3) {
            $risk += 40;
            $reasons[] = 'near_complete_with_three_or_fewer_clicks';
        }

        if (!in_array('attempts', $missing, true) && $percent > 0 && $attempts === 0) {
            $risk += 45;
            $reasons[] = 'progress_without_attempts';
        }

        if (!in_array('progresses', $missing, true) && $percent >= 90 && $progresses === '') {
            $risk += 15;
            $reasons[] = 'high_progress_without_progress_trace';
        }

        $risk = min(100, $risk);
        $status = $risk >= 70
            ? self::STATUS_SUSPICIOUS
            : ($missing === [] ? self::STATUS_TRUSTED : self::STATUS_UNASSESSED);

        return [
            'risk_score' => $risk,
            'status' => $status,
            'reasons' => $reasons,
            'metrics' => [
                'percent' => $percent,
                'attempts' => $attempts,
                'clicks' => $clicks,
                'play_time' => $playTime,
                'progress_bytes' => strlen($progresses), 
                'missing_fields' => $missing,
            ],
        ];
    }

    public static function evaluatePlatformer(
        int $timeMs,
        int $points
    ): array {
        $risk = 0;
        $reasons = [];

        if ($timeMs <= 250 && $points > 0) {
            $risk += 80;
            $reasons[] = 'platformer_completion_under_250ms';
        } elseif ($timeMs <= 1000 && $points > 0) {
            $risk += 55;
            $reasons[] = 'platformer_completion_under_1s';
        }

        if ($points > 100000000) {
            $risk += 35;
            $reasons[] = 'abnormally_high_platformer_points';
        }

        $risk = min(100, $risk);
        $status = $risk >= 70
            ? self::STATUS_SUSPICIOUS
            : self::STATUS_TRUSTED;

        return [
            'risk_score' => $risk,
            'status' => $status,
            'reasons' => $reasons,
            'metrics' => [
                'time_ms' => $timeMs,
                'points' => $points,
            ],
        ];
    }

    /**
     * Commit a score and its verdict together, keeping the score row locked.
     * An unchanged best score keeps its existing verdict.
     */
    public static function persist(PDO $db, callable $write, string $scoreType, int $accountId, int $levelId, array $result): void
    {
        if ($db->inTransaction()) {
            throw new \RuntimeException('Score persistence requires its own transaction.');
        }
        if (!$db->beginTransaction()) {
            throw new \RuntimeException('Unable to begin score transaction.');
        }
        try {
            $scoreId = $write();
            if ($scoreId !== null) {
                self::record($db, $scoreType, $scoreId, $accountId, $levelId, $result);
            }
            if (!$db->commit()) {
                throw new \RuntimeException('Unable to commit score transaction.');
            }
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    public static function record(
        PDO $db,
        string $scoreType,
        int $scoreId,
        int $accountId,
        int $levelId,
        array $result
    ): void {
        if (
            $scoreType === '' ||
            $scoreId <= 0 ||
            $accountId <= 0 ||
            $levelId <= 0
        ) {
            return;
        }

        try {
            // The combined platformer row can retain a previously flagged
            // personal best even when a different metric improves. Do not
            // clear a high-risk verdict solely from a lower-risk new run.
            if (($scoreType === 'platformer' || ($result['status'] ?? '') === self::STATUS_UNASSESSED)
                && (int)($result['risk_score'] ?? 0) < 70) {
                $previous = $db->prepare("SELECT 1 FROM mucho_score_integrity_events
                    WHERE score_type=:type AND score_id=:score
                    AND risk_score>=70 AND status IN ('suspicious','quarantined')");
                if ($previous === false || !$previous->execute(['type'=>$scoreType,'score'=>$scoreId])) {
                    throw new \RuntimeException('Unable to read existing score integrity.');
                }
                $flagged = $previous->fetchColumn() !== false;
                $previous->closeCursor();
                if ($flagged) {
                    return;
                }
            }
            $q = $db->prepare(
                'INSERT INTO mucho_score_integrity_events
                 (score_type,score_id,account_id,level_id,risk_score,status,reasons,metrics)
                 VALUES
                 (:type,:score,:account,:level,:risk,:status,:reasons,:metrics)
                 ON DUPLICATE KEY UPDATE
                    account_id=VALUES(account_id),
                    level_id=VALUES(level_id),
                    risk_score=VALUES(risk_score),
                    status=VALUES(status),
                    reasons=VALUES(reasons),
                    metrics=VALUES(metrics),
                    updated_at=CURRENT_TIMESTAMP'
            );

            if ($q === false || !$q->execute([
                'type' => $scoreType,
                'score' => $scoreId,
                'account' => $accountId,
                'level' => $levelId,
                'risk' => (int)($result['risk_score'] ?? 0),
                'status' => self::effectiveStatus($result),
                'reasons' => json_encode(
                    $result['reasons'] ?? [],
                    JSON_UNESCAPED_SLASHES
                ),
                'metrics' => json_encode(
                    $result['metrics'] ?? [],
                    JSON_UNESCAPED_SLASHES
                ),
            ])) {
                throw new \RuntimeException('Unable to record score integrity.');
            }
        } catch (Throwable $error) {
            if (self::quarantineEnabled()) {
                throw $error;
            }
            // Telemetry-only mode must not block normal gameplay.
        }
    }

    public static function effectiveStatus(array $result): string
    {
        $status = (string)($result['status'] ?? self::STATUS_TRUSTED);
        if ($status === self::STATUS_SUSPICIOUS && self::quarantineEnabled()) {
            return self::STATUS_QUARANTINED;
        }
        return in_array(
            $status,
            [self::STATUS_TRUSTED, self::STATUS_UNASSESSED, self::STATUS_SUSPICIOUS, self::STATUS_QUARANTINED],
            true
        ) ? $status : self::STATUS_TRUSTED;
    }

    public static function quarantineEnabled(): bool
    {
        $raw = $_ENV['MUCHO_ANTICHEAT_QUARANTINE']
            ?? getenv('MUCHO_ANTICHEAT_QUARANTINE')
            ?? '0';

        return in_array(
            strtolower(trim((string)$raw)),
            ['1', 'true', 'yes', 'on'],
            true
        );
    }
}

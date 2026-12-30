<?php

declare (strict_types=1);
/*
 * MuchoCore v7.6 Moderation
 * Copyright (C) 2026 IZK
 */
namespace MuchoCore\Moderation;

use PDO;
use RuntimeException;
use Throwable;
final class ModerationRepository
{
    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }
    /** Keep rating, creator points and audit entries in one owned transaction. */
    public function atomic(callable $operation)
    {
        if ($this->pdo->inTransaction() || !$this->pdo->beginTransaction()) {
            throw new RuntimeException('Rating requires its own transaction.');
        }
        try {
            $operation();
            if (!$this->pdo->commit()) {
                throw new RuntimeException('Rating commit failed.');
            }
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function execute($statement, array $params)
    {
        if ($statement === false || !$statement->execute($params)) {
            throw new RuntimeException('Moderation database statement failed.');
        }
    }

    public function getAccountRole(int $accountId): string
    {
        $q = $this->pdo->prepare('SELECT COALESCE(r.code, \'user\') AS role
             FROM accounts a
             LEFT JOIN roles r
               ON r.id=a.role_id
             WHERE a.account_id=:id
               AND is_active=1
               AND is_banned=0
             LIMIT 1' . ($this->pdo->inTransaction() ? ' FOR UPDATE' : ''));
        $this->execute($q, ['id' => $accountId]);
        return strtolower((string) ($q->fetchColumn() ?: 'user'));
    }
    public function levelExists(int $levelId): bool
    {
        $q = $this->pdo->prepare('SELECT 1
             FROM levels
             WHERE level_id=:id
               AND is_deleted=0
             LIMIT 1');
        $this->execute($q, ['id' => $levelId]);
        return (bool) $q->fetchColumn();
    }
    public function recordSuggestion(int $levelId, int $accountId, int $stars, int $featureTier, int $coinsVerified)
    {
        $q = $this->pdo->prepare('INSERT INTO moderation_suggestions
             (
                level_id,
                account_id,
                stars,
                feature_tier,
                coins_verified
             )
             VALUES
             (
                :level,
                :account,
                :stars,
                :feature,
                :coins
             )');
        $this->execute($q, ['level' => $levelId, 'account' => $accountId, 'stars' => $stars, 'feature' => $featureTier, 'coins' => $coinsVerified]);
    }
    public function applyFullRate(int $levelId, int $stars, int $featureTier, int $coinsVerified)
    {
        $author = $this->author($levelId);
        if ($author === null) {
            return null;
        }
        list($difficulty, $auto, $demon) = $this->starState($stars);
        $featured = $featureTier >= 1 ? 1 : 0;
        $epic = (function () use (&$featureTier) {
            $__mcMatch1 = $featureTier;
            if ($__mcMatch1 === 2) {
                return 1;
            }
            if ($__mcMatch1 === 3) {
                return 2;
            }
            if ($__mcMatch1 === 4) {
                return 3;
            }
            return 0;
        })();
        $q = $this->pdo->prepare('UPDATE levels
             SET
                demon_difficulty=CASE
                    WHEN :keep_demon=1 AND demon=1 AND custom_difficulty=0
                    THEN demon_difficulty ELSE 0 END,
                custom_difficulty=0,
                stars=:stars,
                difficulty=:difficulty,
                auto_level=:auto,
                demon=:demon,
                featured=:featured,
                epic=:epic,
                coins_verified=:coins,
                requested_stars=0,
                updated_at=NOW()
             WHERE level_id=:id
               AND is_deleted=0');
        $this->execute($q, ['keep_demon' => $demon, 'stars' => $stars, 'difficulty' => $difficulty, 'auto' => $auto, 'demon' => $demon, 'featured' => $featured, 'epic' => $epic, 'coins' => $coinsVerified, 'id' => $levelId]);
        $this->recalculateCreatorPoints($author);
        return $author;
    }
    public function applyStarRate(int $levelId, int $stars)
    {
        $author = $this->author($levelId);
        if ($author === null) {
            return null;
        }
        list($difficulty, $auto, $demon) = $this->starState($stars);
        $q = $this->pdo->prepare('UPDATE levels
             SET
                demon_difficulty=CASE
                    WHEN :keep_demon=1 AND demon=1 AND custom_difficulty=0
                    THEN demon_difficulty ELSE 0 END,
                custom_difficulty=0,
                stars=:stars,
                difficulty=:difficulty,
                auto_level=:auto,
                demon=:demon,
                requested_stars=0,
                updated_at=NOW()
             WHERE level_id=:id
               AND is_deleted=0');
        $this->execute($q, ['keep_demon' => $demon, 'stars' => $stars, 'difficulty' => $difficulty, 'auto' => $auto, 'demon' => $demon, 'id' => $levelId]);
        $this->recalculateCreatorPoints($author);
        return $author;
    }
    public function applyLegacyDifficulty(int $levelId, int $rating): bool
    {
        // Legacy selector values and explicit search-protocol special values.
        $states = [
            -3 => [50, 1, 0], -2 => [50, 0, 1], -1 => [0, 0, 0],
            0 => [0, 0, 0], 1 => [10, 0, 0], 2 => [20, 0, 0],
            3 => [30, 0, 0], 4 => [40, 0, 0], 5 => [50, 0, 0],
            6 => [50, 0, 1], 7 => [50, 1, 0],
        ];
        if (!isset($states[$rating]) || $this->author($levelId) === null) {
            return false;
        }
        list($difficulty, $auto, $demon) = $states[$rating];
        $q = $this->pdo->prepare(
            'UPDATE levels SET
                demon_difficulty=CASE WHEN :keep_demon=1 AND demon=1 AND custom_difficulty=0
                    THEN demon_difficulty ELSE 0 END,
                custom_difficulty=0, difficulty=:difficulty, auto_level=:auto,
                demon=:demon, updated_at=NOW()
             WHERE level_id=:id AND is_deleted=0'
        );
        $this->execute($q, [
            'keep_demon' => $demon, 'difficulty' => $difficulty,
            'auto' => $auto, 'demon' => $demon, 'id' => $levelId,
        ]);
        return true;
    }

    public function applyDemonDifficulty(int $levelId, int $rating): bool
    {
        $difficulty = (function () use (&$rating) {
            $__mcMatch2 = $rating;
            if ($__mcMatch2 === 1) {
                return 3;
            }
            if ($__mcMatch2 === 2) {
                return 4;
            }
            if ($__mcMatch2 === 3) {
                return 0;
            }
            if ($__mcMatch2 === 4) {
                return 5;
            }
            if ($__mcMatch2 === 5) {
                return 6;
            }
            if ($__mcMatch2 === 6) {
                return 8;
            }
            if ($__mcMatch2 === 7) {
                return 9;
            }
            if ($__mcMatch2 === 8) {
                return 10;
            }
            return -1;
        })();
        if ($difficulty < 0) {
            return false;
        }
        $customDifficulty = (function () use (&$rating) {
            $__mcMatch3 = $rating;
            if ($__mcMatch3 === 6) {
                return 1;
            }
            if ($__mcMatch3 === 7) {
                return 2;
            }
            if ($__mcMatch3 === 8) {
                return 3;
            }
            return 0;
        })();
        $stars = (function () use (&$customDifficulty) {
            $__mcMatch4 = $customDifficulty;
            if ($__mcMatch4 === 1) {
                return 15;
            }
            if ($__mcMatch4 === 2) {
                return 30;
            }
            if ($__mcMatch4 === 3) {
                return 50;
            }
            return 10;
        })();
        $author = $this->author($levelId);
        if ($author === null) {
            return false;
        }
        $q = $this->pdo->prepare('UPDATE levels
             SET
                stars=:stars,
                demon=1,
                difficulty=50,
                auto_level=0,
                demon_difficulty=:difficulty,
                custom_difficulty=:custom_difficulty,
                requested_stars=0,
                updated_at=NOW()
             WHERE level_id=:id
               AND is_deleted=0');
        $this->execute($q, ['stars' => $stars, 'difficulty' => $difficulty, 'custom_difficulty' => $customDifficulty, 'id' => $levelId]);
        $this->recalculateCreatorPoints($author);
        return $q->rowCount() === 1 || $this->levelExists($levelId);
    }
    public function reportLevel(int $levelId, string $reporterHash): int
    {
        if (!$this->levelExists($levelId)) {
            return 0;
        }
        $q = $this->pdo->prepare('INSERT IGNORE INTO mucho_level_reports
             (level_id,reporter_hash)
             VALUES (:level,:reporter)');
        $this->execute($q, ['level' => $levelId, 'reporter' => $reporterHash]);
        if ($q->rowCount() !== 1) {
            return 0;
        }
        return (int) $this->pdo->lastInsertId();
    }
    public function recalculateCreatorPoints(int $authorAccountId)
    {
        if ($this->pdo->inTransaction()) {
            // Serialize recalculation for concurrent ratings of the same creator.
            $lock = $this->pdo->prepare('SELECT account_id FROM profiles WHERE account_id=:account FOR UPDATE');
            $this->execute($lock, ['account'=>$authorAccountId]);
            $lock->closeCursor();
        }
        $q = $this->pdo->prepare('SELECT
                COALESCE(
                    SUM(
                        (CASE
                            WHEN stars>0 THEN 1
                            ELSE 0
                        END)
                        +
                        (CASE
                            WHEN featured>0 THEN 1
                            ELSE 0
                        END)
                        +
                        epic
                    ),
                    0
                )
             FROM levels
             WHERE account_id=:account
               AND is_deleted=0');
        $this->execute($q, ['account' => $authorAccountId]);
        $cp = (int) $q->fetchColumn();
        $q = $this->pdo->prepare('UPDATE profiles
             SET creator_points=:cp
             WHERE account_id=:account');
        $this->execute($q, ['cp' => $cp, 'account' => $authorAccountId]);
    }
    public function logAction(int $moderatorAccountId, int $levelId, string $action, array $details)
    {
        $q = $this->pdo->prepare('INSERT INTO moderation_logs
             (
                moderator_account_id,
                level_id,
                action,
                details
             )
             VALUES
             (
                :moderator,
                :level,
                :action,
                :details
             )');
        $this->execute($q, ['moderator' => $moderatorAccountId, 'level' => $levelId, 'action' => $action, 'details' => \mucho7_json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
    private function author(int $levelId)
    {
        $q = $this->pdo->prepare('SELECT account_id
             FROM levels
             WHERE level_id=:id
               AND is_deleted=0
             LIMIT 1' . ($this->pdo->inTransaction() ? ' FOR UPDATE' : ''));
        $this->execute($q, ['id' => $levelId]);
        $id = $q->fetchColumn();
        return $id === false ? null : (int) $id;
    }
    private function starState(int $stars): array
    {
        return (function () use (&$stars) {
            $__mcMatch5 = $stars;
            if ($__mcMatch5 === 1) {
                return [50, 1, 0];
            }
            if ($__mcMatch5 === 2) {
                return [10, 0, 0];
            }
            if ($__mcMatch5 === 3) {
                return [20, 0, 0];
            }
            if ($__mcMatch5 === 4 || $__mcMatch5 === 5) {
                return [30, 0, 0];
            }
            if ($__mcMatch5 === 6 || $__mcMatch5 === 7) {
                return [40, 0, 0];
            }
            if ($__mcMatch5 === 8 || $__mcMatch5 === 9) {
                return [50, 0, 0];
            }
            if ($__mcMatch5 === 10) {
                return [50, 0, 1];
            }
            return [0, 0, 0];
        })();
    }
    private $pdo;
}

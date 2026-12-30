<?php

declare(strict_types=1);

/*
 * MuchoCore v7.6 Moderation
 * Copyright (C) 2026 IZK
 */

namespace MuchoCore\Moderation;

use PDO;
use RuntimeException;
use Throwable;

final readonly class ModerationRepository
{
    public function __construct(
        private PDO $pdo
    ) {}

    /** Keep rating, creator points and audit entries in one owned transaction. */
    public function atomic(callable $operation): void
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

    private function execute($statement, array $params): void
    {
        if ($statement === false || !$statement->execute($params)) {
            throw new RuntimeException('Moderation database statement failed.');
        }
    }

    public function getAccountRole(int $accountId): string
    {
        $q=$this->pdo->prepare(
            'SELECT COALESCE(r.code, \'user\') AS role
             FROM accounts a
             LEFT JOIN roles r
               ON r.id=a.role_id
             WHERE a.account_id=:id
               AND is_active=1
               AND is_banned=0
             LIMIT 1' . ($this->pdo->inTransaction() ? ' FOR UPDATE' : '')
        );

        $this->execute($q, ['id'=>$accountId]);

        return strtolower(
            (string)($q->fetchColumn() ?: 'user')
        );
    }

    public function levelExists(int $levelId): bool
    {
        $q=$this->pdo->prepare(
            'SELECT 1
             FROM levels
             WHERE level_id=:id
               AND is_deleted=0
             LIMIT 1'
        );

        $this->execute($q, ['id'=>$levelId]);

        return (bool)$q->fetchColumn();
    }

    public function recordSuggestion(
        int $levelId,
        int $accountId,
        int $stars,
        int $featureTier,
        int $coinsVerified
    ): void {
        $q=$this->pdo->prepare(
            'INSERT INTO moderation_suggestions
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
             )'
        );

        $this->execute($q, [
            'level'=>$levelId,
            'account'=>$accountId,
            'stars'=>$stars,
            'feature'=>$featureTier,
            'coins'=>$coinsVerified
        ]);
    }

    public function applyFullRate(
        int $levelId,
        int $stars,
        int $featureTier,
        int $coinsVerified
    ): ?int {
        $author=$this->author($levelId);

        if ($author === null) {
            return null;
        }

        [$difficulty,$auto,$demon]
            =$this->starState($stars);

        $featured=$featureTier >= 1 ? 1 : 0;

        $epic=match($featureTier){
            2 => 1,
            3 => 2,
            4 => 3,
            default => 0
        };

        $q=$this->pdo->prepare(
            'UPDATE levels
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
               AND is_deleted=0'
        );

        $this->execute($q, [
            'keep_demon'=>$demon,
            'stars'=>$stars,
            'difficulty'=>$difficulty,
            'auto'=>$auto,
            'demon'=>$demon,
            'featured'=>$featured,
            'epic'=>$epic,
            'coins'=>$coinsVerified,
            'id'=>$levelId
        ]);

        $this->recalculateCreatorPoints($author);

        return $author;
    }

    public function applyStarRate(
        int $levelId,
        int $stars
    ): ?int {
        $author=$this->author($levelId);

        if ($author === null) {
            return null;
        }

        [$difficulty,$auto,$demon]
            =$this->starState($stars);

        $q=$this->pdo->prepare(
            'UPDATE levels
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
               AND is_deleted=0'
        );

        $this->execute($q, [
            'keep_demon'=>$demon,
            'stars'=>$stars,
            'difficulty'=>$difficulty,
            'auto'=>$auto,
            'demon'=>$demon,
            'id'=>$levelId
        ]);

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

    public function applyDemonDifficulty(
        int $levelId,
        int $rating
    ): bool {
        $difficulty=match($rating){
            1 => 3,
            2 => 4,
            3 => 0,
            4 => 5,
            5 => 6,
            6 => 8,   // INSANED
            7 => 9,   // BRUTAL
            8 => 10,  // NIGHTMARE
            default => -1
        };

        if ($difficulty < 0) {
            return false;
        }

        $customDifficulty=match($rating){
            6 => 1,
            7 => 2,
            8 => 3,
            default => 0
        };

        $stars=match($customDifficulty){
            1 => 15,
            2 => 30,
            3 => 50,
            default => 10
        };

        $author=$this->author($levelId);
        if ($author === null) return false;

        $q=$this->pdo->prepare(
            'UPDATE levels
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
               AND is_deleted=0'
        );

        $this->execute($q, [
            'stars'=>$stars,
            'difficulty'=>$difficulty,
            'custom_difficulty'=>$customDifficulty,
            'id'=>$levelId
        ]);

        $this->recalculateCreatorPoints($author);

        return $q->rowCount() === 1
            || $this->levelExists($levelId);
    }

    public function reportLevel(
        int $levelId,
        string $reporterHash
    ): int {
        if (!$this->levelExists($levelId)) {
            return 0;
        }

        $q=$this->pdo->prepare(
            'INSERT IGNORE INTO mucho_level_reports
             (level_id,reporter_hash)
             VALUES (:level,:reporter)'
        );

        $this->execute($q, [
            'level'=>$levelId,
            'reporter'=>$reporterHash
        ]);

        if ($q->rowCount() !== 1) {
            return 0;
        }

        return (int)$this->pdo->lastInsertId();
    }

    public function recalculateCreatorPoints(
        int $authorAccountId
    ): void {
        if ($this->pdo->inTransaction()) {
            // Serialize recalculation for concurrent ratings of the same creator.
            $lock = $this->pdo->prepare('SELECT account_id FROM profiles WHERE account_id=:account FOR UPDATE');
            $this->execute($lock, ['account'=>$authorAccountId]);
            $lock->closeCursor();
        }
        $q=$this->pdo->prepare(
            'SELECT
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
               AND is_deleted=0'
        );

        $this->execute($q, [
            'account'=>$authorAccountId
        ]);

        $cp=(int)$q->fetchColumn();

        $q=$this->pdo->prepare(
            'UPDATE profiles
             SET creator_points=:cp
             WHERE account_id=:account'
        );

        $this->execute($q, [
            'cp'=>$cp,
            'account'=>$authorAccountId
        ]);
    }

    public function logAction(
        int $moderatorAccountId,
        int $levelId,
        string $action,
        array $details
    ): void {
        $q=$this->pdo->prepare(
            'INSERT INTO moderation_logs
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
             )'
        );

        $this->execute($q, [
            'moderator'=>$moderatorAccountId,
            'level'=>$levelId,
            'action'=>$action,
            'details'=>json_encode(
                $details,
                JSON_UNESCAPED_UNICODE |
                JSON_UNESCAPED_SLASHES
            )
        ]);
    }

    private function author(
        int $levelId
    ): ?int {
        $q=$this->pdo->prepare(
            'SELECT account_id
             FROM levels
             WHERE level_id=:id
               AND is_deleted=0
             LIMIT 1' . ($this->pdo->inTransaction() ? ' FOR UPDATE' : '')
        );

        $this->execute($q, ['id'=>$levelId]);

        $id=$q->fetchColumn();

        return $id === false
            ? null
            : (int)$id;
    }

    private function starState(
        int $stars
    ): array {
        return match($stars){
            1 => [50,1,0],
            2 => [10,0,0],
            3 => [20,0,0],
            4,5 => [30,0,0],
            6,7 => [40,0,0],
            8,9 => [50,0,0],
            10 => [50,0,1],
            default => [0,0,0]
        };
    }
}

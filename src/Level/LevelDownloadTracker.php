<?php

declare(strict_types=1);

namespace MuchoCore\Level;

use MuchoCore\Core\Environment;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final readonly class LevelDownloadTracker
{
    public function __construct(
        private PDO $pdo
    ) {}

    public function record(
        int $levelId,
        string $clientIp
    ): bool {
        $clientIp = trim($clientIp);

        if (
            $levelId <= 0 ||
            filter_var($clientIp, FILTER_VALIDATE_IP) === false
        ) {
            return false;
        }

        // Never commit or roll back the caller's transaction.
        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('Download tracker requires its own transaction.');
        }
        $clientHash = hash_hmac(
            'sha256',
            $clientIp,
            $this->hashKey()
        );

        $window = (int)(Environment::get(
            'MUCHO_DOWNLOAD_DEDUP_SECONDS',
            '300'
        ) ?? '300');
        $window = max(30, min(604800, $window));

        // A saturated window cannot add a download. Check its two indexed
        // slots without opening a write transaction or locking a popular level.
        $slots = $this->pdo->prepare(
            'SELECT COUNT(*) FROM mucho_level_downloads
             WHERE level_id=:level_id
               AND client_hash=:client_hash
               AND created_at >= (CURRENT_TIMESTAMP - INTERVAL ' . $window . ' SECOND)'
        );
        if ($slots === false || !$slots->execute(['level_id' => $levelId, 'client_hash' => $clientHash])) {
            throw new RuntimeException('Unable to read download slots.');
        }
        $slotCount = (int)$slots->fetchColumn();
        $slots->closeCursor();
        if ($slotCount >= 2) {
            return false;
        }

        for ($attempt = 0; ; $attempt++) {
            if (!$this->pdo->beginTransaction()) {
                throw new RuntimeException('Unable to begin download counter transaction.');
            }
            try {
                $counted = $this->claimDownload($levelId, $clientHash, $window);
                if (!$this->pdo->inTransaction() || !$this->pdo->commit()) {
                    throw new RuntimeException('Unable to commit download counter transaction.');
                }
                return $counted;
            } catch (Throwable $error) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $driverCode = $error instanceof PDOException ? (int)($error->errorInfo[1] ?? 0) : 0;
                if ($attempt < 3 && ($error->getCode() === '40001'
                    || $driverCode === 1213 || $driverCode === 1205)) {
                    usleep(2000 * (1 << $attempt) + random_int(0, 3000));
                    continue;
                }
                throw new RuntimeException('Download counter transaction failed.', 0, $error);
            }
        }
    }

    private function claimDownload(int $levelId, string $clientHash, int $window): bool
    {
        // Take the same level lock before touching any slots. All counters for
        // this level update that row anyway. Establish a consistent lock order.
        $level = $this->pdo->prepare('SELECT level_id FROM levels WHERE level_id=? AND is_deleted=0 FOR UPDATE');
        if ($level === false || !$level->execute([$levelId])) {
            throw new RuntimeException('Unable to lock download level.');
        }
        $exists = $level->fetchColumn() !== false;
        $level->closeCursor();
        if (!$exists) {
            return false;
        }
        $params = ['level_id' => $levelId, 'client_hash' => $clientHash];
        $clientSlots = $this->pdo->prepare(
            'SELECT slot, created_at >= (CURRENT_TIMESTAMP - INTERVAL '.$window.' SECOND) AS active
             FROM mucho_level_downloads WHERE level_id=:level_id AND client_hash=:client_hash'
        );
        if ($clientSlots === false || !$clientSlots->execute($params)) {
            throw new RuntimeException('Unable to read locked download slots.');
        }
        $knownSlots = $clientSlots->fetchAll(PDO::FETCH_KEY_PAIR);
        $clientSlots->closeCursor();
        $activeSlots = array_filter($knownSlots);
        if (count($activeSlots) >= 2) {
            return false;
        }
        if (count($activeSlots) !== count($knownSlots)) {
            $delete = $this->pdo->prepare(
                'DELETE FROM mucho_level_downloads
                 WHERE level_id=:level_id
                   AND client_hash=:client_hash
                   AND created_at < (
                       CURRENT_TIMESTAMP - INTERVAL '.$window.' SECOND
                   )'
            );
            if ($delete === false || !$delete->execute($params)) {
                throw new RuntimeException('Unable to expire download slots.');
            }
        }
        // Keep the unique-key backstop when other runtimes use the same table.
        $insert = $this->pdo->prepare(
            'INSERT IGNORE INTO mucho_level_downloads
             (level_id,client_hash,slot) VALUES (:level_id,:client_hash,:slot)'
        );
        for ($slot = 1; $slot <= 2; $slot++) {
            if (isset($activeSlots[$slot])) {
                continue;
            }
            if ($insert === false || !$insert->execute($params + ['slot' => $slot])) {
                throw new RuntimeException('Unable to claim download slot.');
            }
            if ($insert->rowCount() === 1) {
                $update = $this->pdo->prepare('UPDATE levels SET downloads=downloads+1 WHERE level_id=?');
                if ($update === false || !$update->execute([$levelId]) || $update->rowCount() !== 1) {
                    throw new RuntimeException('Unable to increment download count.');
                }
                return true;
            }
        }
        return false;
    }

    /**
     * Bounded cleanup for the background worker, never the request path.
     * The window matches record() so active deduplication slots survive.
     */
    public static function pruneExpired(PDO $pdo, int $batch = 512): int
    {
        $window = (int)(Environment::get(
            'MUCHO_DOWNLOAD_DEDUP_SECONDS', '300'
        ) ?? '300');
        $window = max(30, min(604800, $window));
        $batch = max(1, min(10000, $batch));
        $stmt = $pdo->prepare(
            'DELETE FROM mucho_level_downloads
             WHERE created_at < (
                 CURRENT_TIMESTAMP - INTERVAL ' . $window . ' SECOND
             )
             ORDER BY created_at ASC
             LIMIT ' . $batch
        );
        if ($stmt === false || !$stmt->execute()) {
            throw new RuntimeException('Unable to prune expired download slots.');
        }
        return $stmt->rowCount();
    }

    private function hashKey(): string
    {
        $configured = trim((string)(
            Environment::get('MUCHO_DOWNLOAD_HMAC_KEY', '')
            ?? ''
        ));

        if ($configured !== '') {
            return $configured;
        }

        /*
         * Reuse only a one-way derivation of the protected DB secret so the
         * dedupe hash remains stable across PHP workers without exposing the
         * database password or requiring a new mandatory secret.
         */
        $dbSecret = (string)(Environment::get('DB_PASS', '') ?? '');

        if ($dbSecret !== '') {
            return hash(
                'sha256',
                'muchocore-download-dedup|' . $dbSecret
            );
        }

        static $processFallback = null;
        $processFallback ??= bin2hex(random_bytes(32));

        return $processFallback;
    }
}

<?php
declare(strict_types=1);

namespace MuchoCore\Security;

use PDO;
use Throwable;

final readonly class DatabasePenaltyStore implements PenaltyStoreBackend
{
    public function __construct(private PDO $db) {}

    public function status(string $key): array
    {
        return $this->statuses([$key])[$key] ?? ['active'=>false,'remaining'=>0,'strikes'=>0];
    }

    /** @param list<string> $keys @return array<string,array{active:bool,remaining:int,strikes:int}> */
    public function statuses(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $byHash = [];
        foreach ($keys as $key) {
            $byHash[hash('sha256', $key)] = $key;
        }
        $marks = implode(',', array_fill(0, count($byHash), '?'));
        try {
            $stmt = $this->db->prepare(
                'SELECT bucket_key,expires_at,strikes
                 FROM mucho_security_penalties WHERE bucket_key IN (' . $marks . ')'
            );
            if (!$stmt->execute(array_keys($byHash))) {
                return [];
            }
            $now = time();
            $statuses = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $remaining = (int)$row['expires_at'] - $now;
                $statuses[$byHash[$row['bucket_key']]] = [
                    'active' => $remaining > 0,
                    'remaining' => max(0, $remaining),
                    'strikes' => max(0, (int)$row['strikes']),
                ];
            }
            return $statuses;
        } catch (Throwable) {
            return [];
        }
    }

    public function penalize(string $key, int $baseSeconds = 15, int $maxSeconds = 900, int $strikeWindowSeconds = 600): array
    {
        $failure = ['seconds'=>0,'strikes'=>0];
        if ($baseSeconds < 1 || $maxSeconds < $baseSeconds || $strikeWindowSeconds < 0) {
            return $failure;
        }
        $owned = false;
        try {
            if ($this->db->inTransaction() || !$this->db->beginTransaction()) {
                return $failure;
            }
            $owned = true;
            $bucket = hash('sha256', $key);
            $insert = $this->db->prepare('INSERT INTO mucho_security_penalties
                (bucket_key,expires_at,last_at,strikes) VALUES(:bucket,0,0,0)
                ON DUPLICATE KEY UPDATE bucket_key=VALUES(bucket_key)');
            if (!$insert->execute(['bucket'=>$bucket])) {
                return $failure;
            }
            $select = $this->db->prepare('SELECT expires_at,last_at,strikes FROM mucho_security_penalties
                WHERE bucket_key=:bucket FOR UPDATE');
            if (!$select->execute(['bucket'=>$bucket])) {
                return $failure;
            }
            $row = $select->fetch(PDO::FETCH_ASSOC);
            $select->closeCursor();
            if (!is_array($row)) {
                return $failure;
            }
            // Measure the penalty from acquisition of the bucket lock,
            // not from the time spent waiting for a competing transaction.
            $now = time();
            $last = (int)($row['last_at'] ?? 0);
            $oldStrikes = max(0, min(8, (int)($row['strikes'] ?? 0)));
            // The locked row is authoritative, including when another request
            // activated the penalty after the initial status check.
            $expires = (int)($row['expires_at'] ?? 0);
            if ($expires > $now) {
                if (!$this->db->commit()) {
                    return $failure;
                }
                $owned = false;
                return ['seconds'=>$expires - $now,'strikes'=>$oldStrikes];
            }
            $strikes = ($last > 0 && $now >= $last && ($now - $last) <= $strikeWindowSeconds)
                ? min(8, $oldStrikes + 1) : 1;
            $seconds = min($maxSeconds, $baseSeconds * (2 ** min(7, $strikes - 1)));
            if ($seconds > PHP_INT_MAX - $now) {
                return $failure;
            }
            $update = $this->db->prepare('UPDATE mucho_security_penalties
                SET expires_at=:expires,last_at=:last_at,strikes=:strikes,updated_at=CURRENT_TIMESTAMP
                WHERE bucket_key=:bucket');
            if (!$update->execute(['expires'=>$now + (int)$seconds,'last_at'=>$now,
                'strikes'=>$strikes,'bucket'=>$bucket]) || !$this->db->commit()) {
                return $failure;
            }
            $owned = false;
            return ['seconds'=>(int)$seconds,'strikes'=>$strikes];
        } catch (Throwable $error) {
            return $failure;
        } finally {
            if ($owned) {
                try {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                } catch (Throwable $rollbackError) {
                    // Do not turn a storage failure into a request exception.
                }
            }
        }
    }

    public function cleanup(int $staleAfterSeconds=3600,int $maxEntries=64): int
    {
        if ($staleAfterSeconds < 1 || $maxEntries < 1) return 0;

        $cutoff = time() - $staleAfterSeconds;
        $maxEntries = max(1,min(1000,$maxEntries));

        try {
            if ($this->db->inTransaction()) {
                return 0;
            }
            $stmt = $this->db->prepare(
                "DELETE FROM mucho_security_penalties
                 WHERE updated_at < FROM_UNIXTIME(:cutoff) AND expires_at <= UNIX_TIMESTAMP()
                 ORDER BY updated_at ASC LIMIT {$maxEntries}"
            );
            if (!$stmt->execute(['cutoff'=>$cutoff])) {
                return 0;
            }
            return $stmt->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }
}

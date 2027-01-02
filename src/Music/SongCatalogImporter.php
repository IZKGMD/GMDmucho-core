<?php

declare(strict_types=1);

namespace MuchoCore\Music;

use PDO;
use RuntimeException;
use Throwable;

final class SongCatalogImporter
{
    const MAX_RECORDS = 50000;
    const MAX_FILE_BYTES = 64 * 1024 * 1024;
    const MAX_LINE_BYTES = 8192;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Import a local, authorized JSON Lines export. All records in the file
     * commit together, or none do. This never performs network or audio IO.
     */
    public function importStream($stream, bool $dryRun = false): array
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new \InvalidArgumentException('Expected an open metadata stream.');
        }
        if (!$dryRun && $this->pdo->inTransaction()) {
            throw new RuntimeException('Import requires its own transaction.');
        }
        $catalog = new SongMetadataCatalog($this->pdo);
        $seen = [];
        $line = 0;
        $bytes = 0;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
        }
        try {
            while (($raw = fgets($stream, self::MAX_LINE_BYTES + 2)) !== false) {
                ++$line;
                $bytes += strlen($raw);
                if (strlen($raw) > self::MAX_LINE_BYTES || $bytes > self::MAX_FILE_BYTES) {
                    throw new RuntimeException('Import size limit exceeded at line ' . $line . '.');
                }
                $raw = trim($raw);
                if ($raw === '') {
                    continue;
                }
                if (count($seen) >= self::MAX_RECORDS) {
                    throw new RuntimeException('Import record limit exceeded at line ' . $line . '.');
                }
                try {
                    $entry = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                    if (!is_array($entry)) {
                        throw new \InvalidArgumentException('Expected metadata object.');
                    }
                    $normalized = SongMetadataCatalog::normalizeAuthorized($entry);
                } catch (\JsonException | \InvalidArgumentException $error) {
                    // Do not include an untrusted source row in logs or CLI output.
                    throw new RuntimeException('Invalid metadata at line ' . $line . '.', 0, $error);
                }
                $id = $normalized['song_id'];
                if (isset($seen[$id])) {
                    throw new RuntimeException('Duplicate song ID at line ' . $line . '.');
                }
                $seen[$id] = true;
                if (!$dryRun) {
                    $catalog->importAuthorized($normalized);
                }
            }
            if (!feof($stream)) {
                throw new RuntimeException('Metadata stream read failed.');
            }
            if ($seen === []) {
                throw new RuntimeException('Metadata export contains no records.');
            }
            if (!$dryRun) {
                $this->pdo->commit();
            }
            return ['records' => count($seen), 'bytes' => $bytes, 'dry_run' => $dryRun];
        } catch (Throwable $error) {
            if (!$dryRun && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }
}

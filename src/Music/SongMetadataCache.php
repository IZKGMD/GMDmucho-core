<?php

declare(strict_types=1);

namespace MuchoCore\Music;

use PDO;

final class SongMetadataCache
{
    const METADATA_TTL = 21600;
    const NEGATIVE_TTL = 60;
    const DENIED_TTL = 300;

    private $pdo;
    private $provider;
    private $catalog;

    public function __construct(PDO $pdo, NewgroundsMetadata $provider = null)
    {
        $this->pdo = $pdo;
        $this->provider = $provider ?? new NewgroundsMetadata();
        $this->catalog = new SongMetadataCatalog($pdo);
    }

    public function lookupForClient(int $songId): string
    {
        if (!$this->validId($songId)) {
            return '-1';
        }
        if ($this->catalog->find($songId) !== null) {
            return '-2';
        }
        $entry = $this->find($songId);
        if ($entry !== null) {
            return $entry['status'] === 'unavailable' ? '-1' : '-2';
        }

        $wire = $this->provider->lookup($songId);
        if ($wire === '-2') {
            $this->write($songId, 'boomlings', 'denied', [], self::DENIED_TTL);
            return '-2';
        }

        $metadata = $this->parseWire($songId, $wire);
        if ($metadata === null) {
            $this->write($songId, 'boomlings', 'unavailable', [], self::NEGATIVE_TTL);
            return '-1';
        }

        $this->write($songId, 'boomlings', 'metadata', $metadata, self::METADATA_TTL);
        // External metadata alone is never permission to play audio.
        return '-2';
    }

    public function cachedMetadata(int $songId)
    {
        if (!$this->validId($songId)) {
            return null;
        }
        $local = $this->catalog->find($songId);
        if ($local !== null) {
            return $local;
        }
        $entry = $this->find($songId);
        if ($entry === null || $entry['status'] !== 'metadata') {
            return null;
        }
        return [
            'song_id' => $songId,
            'name' => (string) $entry['name'],
            'author_id' => (int) $entry['author_id'],
            'author_name' => (string) $entry['author_name'],
            'size_mb' => $entry['size_mb'] === null ? null : (float) $entry['size_mb'],
            'page_url' => 'https://www.newgrounds.com/audio/listen/' . $songId,
            'source' => (string) $entry['source'],
            'permission_status' => 'pending',
            'playable' => false,
        ];
    }

    // Only the operator's explicitly authorized metadata import calls this.
    // It cannot supply audio URLs or grant playback permission.
    public function importAuthorized(array $entry)
    {
        $this->catalog->importAuthorized($entry);
    }

    private function validId(int $songId): bool
    {
        return $songId > 0 && $songId < NewgroundsMetadata::CUSTOM_ID_START;
    }

    private function find(int $songId)
    {
        $stmt = $this->pdo->prepare(
            "SELECT source, status, name, author_id, author_name, size_mb
             FROM song_metadata_cache
             WHERE song_id = :id AND expires_at > :now
             ORDER BY CASE WHEN source = 'authorized_import' THEN 0 ELSE 1 END
             LIMIT 1"
        );
        $stmt->execute(['id' => $songId, 'now' => time()]);
        $entry = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($entry) ? $entry : null;
    }

    private function parseWire(int $songId, string $wire)
    {
        if ($wire === '-1' || $wire === '-2') {
            return null;
        }
        $parts = explode('~|~', $wire);
        if (count($parts) % 2 !== 0) {
            return null;
        }
        $fields = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            $fields[$parts[$i]] = $parts[$i + 1];
        }
        if (($fields[1] ?? '') !== (string) $songId) {
            return null;
        }
        $author = $fields[3] ?? '0';
        $size = $fields[5] ?? null;
        if (!preg_match('/^[0-9]{1,10}$/D', $author)
            || (float) $author > 2147483647
            || ($size !== null && !is_numeric($size))) {
            return null;
        }
        return SongMetadataCatalog::validateMetadata([
            'name' => $fields[2] ?? null,
            'author_id' => (int) $author,
            'author_name' => $fields[4] ?? null,
            'size_mb' => $size === null ? null : (float) $size,
        ]);
    }

    private function write(int $songId, string $source, string $status, array $metadata, int $ttl)
    {
        $sql = 'INSERT INTO song_metadata_cache
            (song_id, source, status, name, author_id, author_name, size_mb, expires_at)
            VALUES (:id, :source, :status, :name, :author_id, :author_name, :size_mb, :expires)';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql .= ' ON CONFLICT(song_id, source) DO UPDATE SET
                status=excluded.status, name=excluded.name, author_id=excluded.author_id,
                author_name=excluded.author_name, size_mb=excluded.size_mb, expires_at=excluded.expires_at';
        } else {
            $sql .= ' ON DUPLICATE KEY UPDATE
                status=VALUES(status), name=VALUES(name), author_id=VALUES(author_id),
                author_name=VALUES(author_name), size_mb=VALUES(size_mb), expires_at=VALUES(expires_at)';
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'id' => $songId,
            'source' => $source,
            'status' => $status,
            'name' => $metadata['name'] ?? null,
            'author_id' => $metadata['author_id'] ?? 0,
            'author_name' => $metadata['author_name'] ?? null,
            'size_mb' => $metadata['size_mb'] ?? null,
            'expires' => time() + $ttl,
        ]);
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && random_int(1, 64) === 1) {
            $prune = $this->pdo->prepare('DELETE FROM song_metadata_cache WHERE expires_at <= :now ORDER BY expires_at LIMIT 256');
            $prune->execute(['now' => time()]);
        }
    }
}

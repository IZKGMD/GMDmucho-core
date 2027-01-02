<?php

declare(strict_types=1);

namespace MuchoCore\Music;

use PDO;

final class SongMetadataCatalog
{
    const MAX_LIMIT = 50;
    private $pdo;
    private $upsert;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function find(int $songId)
    {
        if ($songId <= 0 || $songId >= NewgroundsMetadata::CUSTOM_ID_START) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT song_id, name, author_id, author_name, size_mb FROM song_metadata_catalog WHERE song_id = :id');
        $stmt->execute(['id' => $songId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $this->format($row) : null;
    }

    public function search(string $query, int $after, int $limit): array
    {
        if ($after < 0 || $after >= NewgroundsMetadata::CUSTOM_ID_START
            || $limit < 1 || $limit > self::MAX_LIMIT
            || preg_match('/^[^\x00-\x1f\x7f]{0,128}$/uD', $query) !== 1) {
            throw new \InvalidArgumentException('Invalid catalog search.');
        }
        $query = trim($query);
        $sql = 'SELECT song_id, name, author_id, author_name, size_mb FROM song_metadata_catalog WHERE song_id > :after AND song_id < 5000000';
        $params = ['after' => $after];
        if ($query !== '') {
            if (ctype_digit($query)) {
                if (strlen($query) > 7 || (int) $query <= 0 || (int) $query >= NewgroundsMetadata::CUSTOM_ID_START) {
                    throw new \InvalidArgumentException('Invalid song ID.');
                }
                $sql .= ' AND song_id = :exact';
                $params['exact'] = (int) $query;
            } else {
                $term = strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $sql .= " AND (name LIKE :title ESCAPE '!' OR author_name LIKE :artist ESCAPE '!')";
                $params['title'] = $term;
                $params['artist'] = $term;
            }
        }
        $sql .= ' ORDER BY song_id LIMIT ' . ($limit + 1);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        $items = array_map([$this, 'format'], $rows);
        return [
            'items' => $items,
            'next_after' => $hasMore ? (int) $rows[count($rows) - 1]['song_id'] : null,
        ];
    }

    public static function normalizeAuthorized(array $entry): array
    {
        $allowed = ['song_id', 'name', 'author_id', 'author_name', 'size_mb'];
        if (array_diff(array_keys($entry), $allowed) !== []
            || !isset($entry['song_id']) || !is_int($entry['song_id'])
            || $entry['song_id'] <= 0 || $entry['song_id'] >= NewgroundsMetadata::CUSTOM_ID_START) {
            throw new \InvalidArgumentException('Invalid metadata import fields or song ID.');
        }
        $metadata = self::validateMetadata($entry);
        if ($metadata === null) {
            throw new \InvalidArgumentException('Invalid metadata labels, author ID or size.');
        }
        return $metadata + ['song_id' => $entry['song_id']];
    }

    public function importAuthorized(array $entry)
    {
        $metadata = self::normalizeAuthorized($entry);
        if ($this->upsert === null) {
            $sql = 'INSERT INTO song_metadata_catalog (song_id, name, author_id, author_name, size_mb, updated_at)
                VALUES (:song_id, :name, :author_id, :author_name, :size_mb, :updated_at)';
            if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $sql .= ' ON CONFLICT(song_id) DO UPDATE SET name=excluded.name, author_id=excluded.author_id,
                    author_name=excluded.author_name, size_mb=excluded.size_mb, updated_at=excluded.updated_at';
            } else {
                $sql .= ' ON DUPLICATE KEY UPDATE name=VALUES(name), author_id=VALUES(author_id),
                    author_name=VALUES(author_name), size_mb=VALUES(size_mb), updated_at=VALUES(updated_at)';
            }
            $this->upsert = $this->pdo->prepare($sql);
        }
        $this->upsert->execute($metadata + ['updated_at' => time()]);
    }

    private function format(array $row): array
    {
        return [
            'song_id' => (int) $row['song_id'],
            'name' => (string) $row['name'],
            'author_id' => (int) $row['author_id'],
            'author_name' => (string) $row['author_name'],
            'size_mb' => $row['size_mb'] === null ? null : (float) $row['size_mb'],
            'page_url' => 'https://www.newgrounds.com/audio/listen/' . $row['song_id'],
            'source' => 'authorized_import',
            'permission_status' => 'pending',
            'playable' => false,
        ];
    }

    public static function validateMetadata(array $entry)
    {
        $name = $entry['name'] ?? null;
        $author = $entry['author_name'] ?? null;
        $authorId = $entry['author_id'] ?? 0;
        $size = $entry['size_mb'] ?? null;
        foreach ([$name, $author] as $label) {
            if (!is_string($label) || trim($label) === ''
                || preg_match('/^[^\x00-\x1f\x7f]{1,128}$/uD', $label) !== 1) {
                return null;
            }
        }
        if (!is_int($authorId) || $authorId < 0 || $authorId > 2147483647
            || ($size !== null && ((!is_int($size) && !is_float($size))
                || !is_finite((float) $size) || $size < 0 || $size > 100000))) {
            return null;
        }
        return [
            'name' => trim($name),
            'author_id' => $authorId,
            'author_name' => trim($author),
            'size_mb' => $size,
        ];
    }

}

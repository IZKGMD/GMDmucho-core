<?php

declare(strict_types=1);

namespace MuchoCore\Music;

use PDO;
use PDOException;

final class AuthorizedSongAlias
{
    const CUSTOM_ID_START = 5000000;
    const MAX_AUDIO_BYTES = 20 * 1024 * 1024;

    private $pdo;
    private $baseUrl;
    private $directory;

    public function __construct(PDO $pdo, string $baseUrl, string $directory)
    {
        $this->pdo = $pdo;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->directory = $directory;
    }

    public static function configured(PDO $pdo): self
    {
        $root = defined('MUCHO7_PROJECT_ROOT') ? constant('MUCHO7_PROJECT_ROOT') : dirname(__DIR__, 2);
        $base = getenv('MUCHO_PUBLIC_URL') ?: getenv('MUCHO_ACCOUNT_URL') ?: '';
        $directory = getenv('MUCHO_LEGACY_SONGS_DIR') ?: $root . '/storage/music-public';
        return new self($pdo, $base, $directory);
    }

    public function find(int $songId)
    {
        $songs = $this->findMany([$songId]);
        return $songs[$songId] ?? null;
    }

    public function findMany(array $songIds): array
    {
        if (!$this->configuredOrigin()) {
            return [];
        }
        $ids = array_values(array_unique(array_filter($songIds, static function ($id) {
            return is_int($id) && $id > 0 && $id < self::CUSTOM_ID_START;
        })));
        $result = [];
        foreach (array_chunk($ids, 250) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            try {
                $stmt = $this->pdo->prepare(
                    "SELECT s.*, g.newgrounds_id AS alias_id, g.audio_sha256 AS grant_sha256,
                            g.download_url AS grant_url
                     FROM newgrounds_song_grants g JOIN songs s ON s.id=g.local_song_id
                     WHERE g.revoked_at IS NULL AND s.is_verified=1
                       AND s.newgrounds_id=g.newgrounds_id AND s.id>=5000000
                       AND g.newgrounds_id IN ($marks)
                       AND NOT EXISTS (SELECT 1 FROM songs existing WHERE existing.id=g.newgrounds_id)"
                );
                $stmt->execute($chunk);
            } catch (PDOException $error) {
                // Older installations must continue to serve their existing local songs.
                if ((string) $error->getCode() === '42S02'
                    || strpos($error->getMessage(), 'no such table: newgrounds_song_grants') !== false) {
                    return [];
                }
                throw $error;
            }
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (!empty($row['is_disabled']) || !hash_equals((string) $row['grant_url'], (string) $row['download_url'])) {
                    continue;
                }
                $digest = $this->fingerprint((string) $row['download_url']);
                if ($digest === null || !hash_equals((string) $row['grant_sha256'], $digest)) {
                    continue;
                }
                $id = (int) $row['alias_id'];
                $row['id'] = $id;
                $row['author_id'] = 0;
                $row['youtube_video_id'] = '';
                $row['youtube_channel_id'] = '';
                $row['is_disabled'] = 0;
                unset($row['grant_sha256'], $row['grant_url'], $row['alias_id']);
                $result[$id] = $row;
            }
        }
        return $result;
    }

    // Only the operator's explicit rights attestation may call this method.
    public function grant(int $songId, int $localId)
    {
        if ($songId <= 0 || $songId >= self::CUSTOM_ID_START || $localId < self::CUSTOM_ID_START
            || $localId > 2147483647) {
            throw new \InvalidArgumentException('Invalid alias or local song ID.');
        }
        $existing = $this->pdo->prepare('SELECT 1 FROM songs WHERE id=?');
        $existing->execute([$songId]);
        if ($existing->fetchColumn() !== false) {
            throw new \InvalidArgumentException('Song ID is already occupied.');
        }
        $stmt = $this->pdo->prepare('SELECT * FROM songs WHERE id=? AND newgrounds_id=? AND is_verified=1');
        $stmt->execute([$localId, $songId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $digest = !is_array($row) || !empty($row['is_disabled'])
            ? null : $this->fingerprint((string) $row['download_url']);
        if ($digest === null) {
            throw new \InvalidArgumentException('Grant requires a verified attributed recording stored locally.');
        }
        $sql = 'INSERT INTO newgrounds_song_grants
            (newgrounds_id, local_song_id, download_url, audio_sha256, granted_at, revoked_at)
            VALUES (?, ?, ?, ?, ?, NULL)';
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql .= ' ON CONFLICT(newgrounds_id) DO UPDATE SET local_song_id=excluded.local_song_id,
                download_url=excluded.download_url, audio_sha256=excluded.audio_sha256,
                granted_at=excluded.granted_at, revoked_at=NULL';
        } else {
            $sql .= ' ON DUPLICATE KEY UPDATE local_song_id=VALUES(local_song_id),
                download_url=VALUES(download_url), audio_sha256=VALUES(audio_sha256),
                granted_at=VALUES(granted_at), revoked_at=NULL';
        }
        $this->pdo->prepare($sql)->execute([$songId, $localId, $row['download_url'], $digest, time()]);
    }

    public function revoke(int $songId)
    {
        if ($songId <= 0 || $songId >= self::CUSTOM_ID_START) {
            throw new \InvalidArgumentException('Invalid alias ID.');
        }
        $this->pdo->prepare('UPDATE newgrounds_song_grants SET revoked_at=? WHERE newgrounds_id=? AND revoked_at IS NULL')
            ->execute([time(), $songId]);
    }

    private function configuredOrigin(): bool
    {
        return preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]{1,5})?$~D', $this->baseUrl) === 1;
    }

    private function fingerprint(string $url)
    {
        if (!$this->configuredOrigin()) {
            return null;
        }
        $prefix = $this->baseUrl . '/music/';
        if (strpos($url, $prefix) !== 0) {
            return null;
        }
        $name = substr($url, strlen($prefix));
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}\.mp3$/D', $name) !== 1) {
            return null;
        }
        $root = realpath($this->directory);
        if ($root === false) {
            return null;
        }
        $candidate = $root . DIRECTORY_SEPARATOR . $name;
        clearstatcache(true, $candidate);
        $file = realpath($candidate);
        if ($file === false || is_link($candidate) || dirname($file) !== $root || !is_file($file) || !is_readable($file)) {
            return null;
        }
        $size = filesize($file);
        if ($size === false || $size < 1 || $size > self::MAX_AUDIO_BYTES) {
            return null;
        }
        $digest = hash_file('sha256', $file);
        return is_string($digest) ? $digest : null;
    }
}

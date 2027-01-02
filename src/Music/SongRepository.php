<?php

declare(strict_types=1);

namespace MuchoCore\Music;

use PDO;

final readonly class SongRepository
{
    public function __construct(
        private PDO $pdo
    ) {}

    public function findSong(int $songId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM songs
            WHERE id = :id
              AND is_verified = 1
            LIMIT 1');
        $stmt->execute(['id' => $songId]);
        
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function externalSongInfo(int $songId, NewgroundsMetadata $provider = null): string
    {
        return (new SongMetadataCache($this->pdo, $provider))->lookupForClient($songId);
    }

    public function findAuthorizedAlias(int $songId)
    {
        return AuthorizedSongAlias::configured($this->pdo)->find($songId);
    }

    public function hasSong(int $songId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM songs WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $songId]);
        return $stmt->fetchColumn() !== false;
    }
}

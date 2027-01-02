<?php

declare (strict_types=1);
namespace MuchoCore\Music;

use MuchoCore\Protocol\GdSongEncoder;
final class SongService
{
    public function __construct(SongRepository $repository, GdSongEncoder $encoder, NewgroundsMetadata $metadata = null)
    {
        $this->repository = $repository;
        $this->encoder = $encoder;
        $this->metadata = $metadata;
    }
    public function getSongInfo(int $songId): string
    {
        if ($songId <= 0) {
            return '-1';
        }
        $song = $this->repository->findSong($songId);
        if ($song !== null) {
            return $this->encoder->encode($song);
        }
        if ($songId >= NewgroundsMetadata::CUSTOM_ID_START || $this->repository->hasSong($songId)) {
            return '-1';
        }
        $alias = $this->repository->findAuthorizedAlias($songId);
        if ($alias !== null) {
            return $this->encoder->encode($alias);
        }
        return $this->repository->externalSongInfo($songId, $this->metadata);
    }
    private $repository;
    private $encoder;
    private $metadata;
}

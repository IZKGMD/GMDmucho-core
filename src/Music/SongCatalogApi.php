<?php

declare(strict_types=1);

namespace MuchoCore\Music;

use InvalidArgumentException;
use PDO;

final readonly class SongCatalogApi
{
    public function __construct(private PDO $pdo)
    {
    }

    public function handle(array $query): array
    {
        $catalog = new SongMetadataCatalog($this->pdo);
        if (array_key_exists('id', $query)) {
            $id = $query['id'];
            if (array_key_exists('q', $query) || array_key_exists('after', $query)
                || array_key_exists('limit', $query) || !is_string($id)
                || preg_match('/^[1-9][0-9]{0,6}$/D', $id) !== 1
                || (int) $id >= NewgroundsMetadata::CUSTOM_ID_START) {
                return [400, ['error' => 'invalid_song_id']];
            }
            $entry = $catalog->find((int) $id);
            return $entry === null
                ? [404, ['error' => 'song_not_found']]
                : [200, ['metadata' => $entry]];
        }
        $text = $query['q'] ?? '';
        $after = $query['after'] ?? '0';
        $limit = $query['limit'] ?? '25';
        if (!is_string($text) || !is_string($after) || !is_string($limit)
            || preg_match('/^[0-9]{1,7}$/D', $after) !== 1
            || preg_match('/^[0-9]{1,2}$/D', $limit) !== 1) {
            return [400, ['error' => 'invalid_catalog_query']];
        }
        try {
            return [200, $catalog->search($text, (int) $after, (int) $limit)];
        } catch (InvalidArgumentException $error) {
            return [400, ['error' => 'invalid_catalog_query']];
        }
    }
}

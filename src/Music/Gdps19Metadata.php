<?php

declare(strict_types=1);

namespace MuchoCore\Music;

final class Gdps19Metadata
{
    const ENDPOINT = 'https://19gdps.com/gdapi/v2/songs/';
    const MAX_RESPONSE_BYTES = 16384;

    private $transport;

    public function __construct(callable $transport = null)
    {
        $this->transport = $transport;
    }

    public function lookup(int $songId)
    {
        if ($songId <= 0 || $songId >= NewgroundsMetadata::CUSTOM_ID_START) {
            return null;
        }
        $body = $this->transport === null
            ? $this->request($songId)
            : call_user_func($this->transport, $songId);
        if (!is_string($body) || strlen($body) > self::MAX_RESPONSE_BYTES) {
            return null;
        }
        $response = json_decode($body, true, 16);
        if (!is_array($response) || ($response['success'] ?? false) !== true
            || !isset($response['data']) || !is_array($response['data'])) {
            return null;
        }
        $data = $response['data'];
        if (($data['id'] ?? null) !== $songId
            || ($data['artist_approved'] ?? false) !== true
            || ($data['ingame_song_source'] ?? null) !== 0
            || !isset($data['title'], $data['artist_name'], $data['artist_id'], $data['size'])
            || !is_int($data['artist_id'])) {
            return null;
        }
        // The catalog's approval flag is not an audio redistribution grant.
        return [
            'name' => $data['title'] ?? null,
            'author_id' => $data['artist_id'] ?? null,
            'author_name' => $data['artist_name'] ?? null,
            'size_mb' => $data['size'] ?? null,
        ];
    }

    private function request(int $songId)
    {
        if (!function_exists('curl_init')) {
            return null;
        }
        $handle = curl_init(self::ENDPOINT . $songId);
        if ($handle === false) {
            return null;
        }
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'MuchoCore metadata client (+https://github.com/IZKGMD/GMDmucho-core)',
            CURLOPT_CONNECTTIMEOUT_MS => 1000,
            CURLOPT_TIMEOUT_MS => 2500,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$body) {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        return $ok !== false && $status === 200 ? $body : null;
    }
}

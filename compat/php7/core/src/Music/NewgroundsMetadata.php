<?php

declare(strict_types=1);

namespace MuchoCore\Music;

final class NewgroundsMetadata
{
    const CUSTOM_ID_START = 5000000;
    const MAX_RESPONSE_BYTES = 8192;
    const ENDPOINT = 'https://www.boomlings.com/database/getGJSongInfo.php';

    private $transport;

    public function __construct(callable $transport = null)
    {
        $this->transport = $transport;
    }

    public function lookup(int $songId): string
    {
        if ($songId <= 0 || $songId >= self::CUSTOM_ID_START) {
            return '-1';
        }
        $wire = $this->transport !== null
            ? call_user_func($this->transport, $songId)
            : $this->request($songId);
        if (!is_string($wire) || strlen($wire) > self::MAX_RESPONSE_BYTES) {
            return '-1';
        }
        $wire = trim($wire);
        if ($wire === '-2') {
            return '-2';
        }
        if ($wire === '' || preg_match('/[\x00-\x1f\x7f#]/', $wire)) {
            return '-1';
        }
        $parts = explode('~|~', $wire);
        if (count($parts) % 2 !== 0 || count($parts) > 40) {
            return '-1';
        }
        $fields = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            if (!ctype_digit($parts[$i]) || isset($fields[$parts[$i]])) {
                return '-1';
            }
            $fields[$parts[$i]] = $parts[$i + 1];
        }
        if (!isset($fields[1], $fields[2], $fields[4], $fields[10])
            || $fields[1] !== (string) $songId
            || $fields[2] === '' || $fields[4] === '') {
            return '-1';
        }
        $url = rawurldecode($fields[10]);
        $parsed = parse_url($url);
        if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])
            || !in_array(strtolower($parsed['scheme']), ['http', 'https'], true)
            || isset($parsed['user']) || isset($parsed['pass'])
            || preg_match('/[\x00-\x20\x7f#~|]/', $url)) {
            return '-1';
        }
        return $wire;
    }

    /**
     * GD 2.209 includes these public version fields in getBasePostString().
     * Account credentials and device identifiers are deliberately not forwarded.
     */
    public static function requestFields(int $songId): array
    {
        return [
            'gameVersion' => 22,
            'binaryVersion' => 51,
            'dvs' => 0,
            'songID' => $songId,
            'secret' => 'Wmfd2893gb7',
        ];
    }

    // Only metadata is requested; the server never retrieves audio.
    private function request(int $songId): string
    {
        if (!function_exists('curl_init')) {
            return '-1';
        }
        $handle = curl_init(self::ENDPOINT);
        if ($handle === false) {
            return '-1';
        }
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(self::requestFields($songId)),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_USERAGENT => 'MuchoCore metadata client',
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
        return $ok !== false && $status === 200 ? $body : '-1';
    }
}

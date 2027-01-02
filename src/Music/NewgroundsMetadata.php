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
        return $this->lookupResult($songId)['wire'];
    }

    public function lookupResult(int $songId): array
    {
        if ($songId <= 0 || $songId >= self::CUSTOM_ID_START) {
            return $this->result('not_found', 0, '-1');
        }
        $response = $this->transport !== null
            ? call_user_func($this->transport, $songId)
            : $this->request($songId);
        if (is_string($response)) {
            $response = ['http_code' => 200, 'body' => $response];
        }
        if (!is_array($response)) {
            return $this->result('error', 0, '-1');
        }
        $code = (int) ($response['http_code'] ?? 0);
        $retryAfter = max(0, min(86400, (int) ($response['retry_after'] ?? 0)));
        if ($code === 403 || $code === 429) {
            return $this->result($code === 403 ? 'blocked' : 'rate_limited', $code, '-1', $retryAfter);
        }
        if ($code === 404) {
            return $this->result('not_found', $code, '-1');
        }
        if ($code !== 200 || !empty($response['transport_error'])) {
            return $this->result('error', $code, '-1');
        }
        $wire = $response['body'] ?? null;
        if (!is_string($wire) || strlen($wire) > self::MAX_RESPONSE_BYTES) {
            return $this->result('error', $code, '-1');
        }
        $wire = trim($wire);
        if ($wire === '-1') {
            return $this->result('not_found', $code, '-1');
        }
        if ($wire === '-2') {
            return $this->result('denied', $code, '-2');
        }
        if ($wire === '' || preg_match('/[\x00-\x1f\x7f#]/', $wire)) {
            return $this->result('error', $code, '-1');
        }
        $parts = explode('~|~', $wire);
        if (count($parts) % 2 !== 0 || count($parts) > 40) {
            return $this->result('error', $code, '-1');
        }
        $fields = [];
        for ($i = 0; $i < count($parts); $i += 2) {
            if (!ctype_digit($parts[$i]) || isset($fields[$parts[$i]])) {
                return $this->result('error', $code, '-1');
            }
            $fields[$parts[$i]] = $parts[$i + 1];
        }
        if (!isset($fields[1], $fields[2], $fields[4], $fields[10])
            || $fields[1] !== (string) $songId
            || $fields[2] === '' || $fields[4] === '') {
            return $this->result('error', $code, '-1');
        }
        $url = rawurldecode($fields[10]);
        $parsed = parse_url($url);
        if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])
            || !in_array(strtolower($parsed['scheme']), ['http', 'https'], true)
            || isset($parsed['user']) || isset($parsed['pass'])
            || preg_match('/[\x00-\x20\x7f#~|]/', $url)) {
            return $this->result('error', $code, '-1');
        }
        return $this->result('metadata', $code, $wire);
    }

    private function result(string $status, int $code, string $wire, int $retryAfter = 0): array
    {
        return ['status' => $status, 'http_code' => $code, 'wire' => $wire, 'retry_after' => $retryAfter];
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
    private function request(int $songId): array
    {
        if (!function_exists('curl_init')) {
            return ['http_code' => 0, 'body' => '', 'transport_error' => true];
        }
        $handle = curl_init(self::ENDPOINT);
        if ($handle === false) {
            return ['http_code' => 0, 'body' => '', 'transport_error' => true];
        }
        $body = '';
        $retryAfter = 0;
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
            CURLOPT_HEADERFUNCTION => static function ($handle, $header) use (&$retryAfter) {
                if (stripos($header, 'Retry-After:') === 0) {
                    $value = trim(substr($header, 12));
                    if (ctype_digit($value)) {
                        $retryAfter = (int) min(86400, (float) $value);
                    } else {
                        $when = strtotime($value);
                        $retryAfter = $when === false ? 0 : max(0, min(86400, $when - time()));
                    }
                }
                return strlen($header);
            },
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
        return ['http_code' => $status, 'body' => $body, 'retry_after' => $retryAfter, 'transport_error' => $ok === false];
    }
}

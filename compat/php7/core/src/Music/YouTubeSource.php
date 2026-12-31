<?php

declare (strict_types=1);
namespace MuchoCore\Music;

use InvalidArgumentException;
final class YouTubeSource
{
    public static function parse($value)
    {
        if ($value === null || is_string($value) && trim($value) === '') {
            return null;
        }
        if (!is_string($value) || strlen($value) > 512) {
            throw new InvalidArgumentException('Invalid YouTube source.');
        }
        $value = trim($value);
        if (preg_match('/^[A-Za-z0-9_-]{11}$/D', $value)) {
            return $value;
        }
        $u = parse_url($value);
        if ($u === false || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass']) || isset($u['port'])) {
            throw new InvalidArgumentException('Enter a valid HTTPS YouTube video link.');
        }
        $host = strtolower($u['host'] ?? '');
        $path = $u['path'] ?? '';
        $id = null;
        if ($host === 'youtu.be') {
            if (preg_match('~^/([A-Za-z0-9_-]{11})/?$~D', $path, $m)) {
                $id = $m[1];
            }
        } elseif (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com'], true)) {
            if ($path === '/watch') {
                parse_str($u['query'] ?? '', $query);
                $id = $query['v'] ?? null;
            } elseif (preg_match('~^/(?:shorts|live)/([A-Za-z0-9_-]{11})/?$~D', $path, $m)) {
                $id = $m[1];
            }
        }
        if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{11}$/D', $id)) {
            throw new InvalidArgumentException('Enter a valid YouTube video link.');
        }
        return $id;
    }
    public static function url(string $id): string
    {
        return 'https://www.youtube.com/watch?v=' . $id;
    }
}

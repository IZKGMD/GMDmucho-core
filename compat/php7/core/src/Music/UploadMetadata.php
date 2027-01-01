<?php

declare (strict_types=1);
namespace MuchoCore\Music;

use InvalidArgumentException;
/** Shared metadata rules for the PHP 8 browser and API uploads. */
final class UploadMetadata
{
    /** @return array{title: string, artist: string, newgroundsId: ?int, youtubeId: ?string} */
    public static function parse(array $input, string $defaultArtist = ''): array
    {
        $title = self::text($input['title'] ?? null, 'invalid_title');
        $artist = self::text($input['artist'] ?? $defaultArtist, 'invalid_artist');
        try {
            $newgroundsId = NewgroundsSource::parse($input['newgrounds_source'] ?? null);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('invalid_newgrounds_source', 0, $error);
        }
        try {
            $youtubeId = YouTubeSource::parse($input['youtube_source'] ?? null);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('invalid_youtube_source', 0, $error);
        }
        if ($newgroundsId !== null && $youtubeId !== null) {
            throw new InvalidArgumentException('choose_one_source');
        }
        if ($youtubeId !== null && ($input['redistribution_allowed'] ?? '') !== '1') {
            throw new InvalidArgumentException('redistribution_permission_required');
        }
        return compact('title', 'artist', 'newgroundsId', 'youtubeId');
    }
    public static function message(string $code): string
    {
        return (function () use (&$code) {
            $__mcMatch1 = $code;
            if ($__mcMatch1 === 'invalid_title') {
                return 'Song title is required and must be 128 characters or less.';
            }
            if ($__mcMatch1 === 'invalid_artist') {
                return 'Artist is required and must be 128 characters or less.';
            }
            if ($__mcMatch1 === 'invalid_newgrounds_source') {
                return 'Enter a valid Newgrounds Audio ID or track URL.';
            }
            if ($__mcMatch1 === 'invalid_youtube_source') {
                return 'Enter a valid HTTPS YouTube video link.';
            }
            if ($__mcMatch1 === 'choose_one_source') {
                return 'Choose one source for this recording.';
            }
            if ($__mcMatch1 === 'redistribution_permission_required') {
                return 'Confirm permission to redistribute the uploaded audio.';
            }
            return 'Invalid music metadata.';
        })();
    }
    private static function text($value, string $error): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException($error);
        }
        $value = trim($value);
        // Match Unicode code points, not bytes; invalid UTF-8 is rejected.
        if (preg_match('/\A.{1,128}\z/us', $value) !== 1) {
            throw new InvalidArgumentException($error);
        }
        return $value;
    }
}

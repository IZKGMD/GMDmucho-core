<?php

declare(strict_types=1);

namespace MuchoCore\Music;

use MuchoCore\Http\Request;
use MuchoCore\Http\Response;
use Throwable;

/** GD 2.209 public statistics for usage of Newgrounds songs. */
final readonly class SongUsageController
{
    public function __construct(private SongUsageService $service) {}

    public function get(Request $request): Response
    {
        $songId = $request->postInt('songID');
        if (strtoupper($request->method) !== 'POST' || $songId <= 0) {
            return Response::text('-1');
        }
        try {
            $accountId = array_key_exists('accountID', $request->post)
                ? $request->postInt('accountID') : null;
            return Response::text($this->service->usage($songId, $accountId, $request->gdCredential()));
        } catch (Throwable $e) {
            error_log('[MuchoCore] getGJSongUsage: ' . $e::class);
            return Response::text('-1');
        }
    }
}

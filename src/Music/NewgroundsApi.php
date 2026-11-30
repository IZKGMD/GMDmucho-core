<?php
declare(strict_types=1);
namespace MuchoCore\Music;

use InvalidArgumentException;

/** Independent, read-only NG ID resolver. Media comes only from the approved catalog. */
final class NewgroundsApi
{
    private \Closure $resolve;
    public function __construct(callable $resolve)
    {
        $this->resolve = \Closure::fromCallable($resolve);
    }

    public function handle(string $op, array $query): array
    {
        if ($op === 'health') {
            return [200, ['version'=>1, 'service'=>'MuchoNewgrounds', 'mode'=>'approved_catalog',
                'external_provider'=>'not_configured', 'status'=>'ok']];
        }
        if ($op !== 'resolve') return [404, ['version'=>1,'error'=>'unknown_operation']];
        try { $id = NewgroundsSource::parse($query['id'] ?? null); }
        catch (InvalidArgumentException) { $id = null; }
        if ($id === null) return [400, ['version'=>1,'error'=>'invalid_newgrounds_id']];
        [$status,$body] = ($this->resolve)($id);
        if ($status === 404) return [404, ['version'=>1,'error'=>'track_unavailable',
            'reason'=>'not_in_approved_catalog','newgrounds_id'=>$id]];
        if ($status !== 200 || !isset($body['track']) ||
            ($body['track']['source']['provider'] ?? null) !== 'newgrounds' ||
            ($body['track']['source']['id'] ?? null) !== $id) {
            return [503, ['version'=>1,'error'=>'catalog_unavailable']];
        }
        return [200, $body];
    }
}

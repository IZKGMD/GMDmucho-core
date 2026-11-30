<?php
declare(strict_types=1);
namespace MuchoCore\Music;

use InvalidArgumentException;

/** Independent, read-only NG ID resolver. Media comes only from the approved catalog. */
final class NewgroundsApi
{
    private \Closure $resolve;
    public function __construct(callable $resolve, private ?NewgroundsProvider $provider = null, private ?NewgroundsMetadataIndex $index = null, private ?NewgroundsAutoImport $importer = null)
    {
        $this->resolve = \Closure::fromCallable($resolve);
    }

    public function handle(string $op, array $query): array
    {
        if ($op === 'health') {
            return [200, ['version'=>1, 'service'=>'MuchoNewgrounds', 'mode'=>'approved_catalog_and_metadata_index',
                'external_provider'=>$this->provider===null?'not_configured':'configured', 'auto_import'=>$this->importer!==null,'status'=>'ok']];
        }
        if (!in_array($op,['resolve','metadata'],true)) return [404, ['version'=>1,'error'=>'unknown_operation']];
        try { $id = NewgroundsSource::parse($query['id'] ?? null); }
        catch (InvalidArgumentException) { $id = null; }
        if ($id === null) return [400, ['version'=>1,'error'=>'invalid_newgrounds_id']];
        [$status,$body] = ($this->resolve)($id);
        if ($status === 404 && $op==='resolve' && $this->importer!==null && $this->provider!==null) {
            [$providerStatus,$record]=$this->provider->record($id);
            if ($providerStatus===200 && $this->importer->import($id,$record))
                [$status,$body]=($this->resolve)($id);
        }
        if ($status === 404) {
            $known=$this->index?->lookup($id);
            if ($known!==null) {
                if ($op==='metadata') return [200,['version'=>1,'metadata'=>$known]];
                return [404,['version'=>1,'error'=>'track_unavailable','reason'=>'metadata_only','newgrounds_id'=>$id,'metadata'=>$known]];
            }
            if ($this->provider !== null) {
                [$externalStatus,$external] = $this->provider->lookup($id);
                if ($op === 'metadata' || $externalStatus !== 200) return [$externalStatus,$external];
                return [404,['version'=>1,'error'=>'track_unavailable','reason'=>'metadata_only','newgrounds_id'=>$id,'metadata'=>$external['metadata']]];
            }
            return [404,['version'=>1,'error'=>'track_unavailable','reason'=>'not_in_approved_catalog','newgrounds_id'=>$id]];
        }
        if ($status !== 200 || !isset($body['track']) ||
            ($body['track']['source']['provider'] ?? null) !== 'newgrounds' ||
            ($body['track']['source']['id'] ?? null) !== $id) {
            return [503, ['version'=>1,'error'=>'catalog_unavailable']];
        }
        return [200, $body];
    }
}

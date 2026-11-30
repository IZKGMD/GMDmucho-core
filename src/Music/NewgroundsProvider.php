<?php
declare(strict_types=1);
namespace MuchoCore\Music;

/** Adapter for an operator-authorized JSON metadata feed, never for scraping or audio proxying. */
final class NewgroundsProvider
{
    private \Closure $fetch;
    public function __construct(callable $fetch) { $this->fetch = \Closure::fromCallable($fetch); }

    public static function http(string $endpoint, string $token, string $cacheDir, string $format='json'): self
    {
        if (!in_array($format,['json','gd','gdps19'],true)) throw new \InvalidArgumentException('Invalid provider format');
        $u = parse_url($endpoint);
        if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) ||
            isset($u['user']) || isset($u['pass']) || isset($u['fragment']) || isset($u['query']) ||
            preg_match('/[\r\n]/', $endpoint.$token)) throw new \InvalidArgumentException('Invalid provider configuration');
        return new self(static function(int $id) use ($endpoint,$token,$cacheDir,$format): array {
            // Bounded cache: 256 slots. Collisions are checked against the full ID and provider.
            if (!is_dir($cacheDir) && !@mkdir($cacheDir,0700,true) && !is_dir($cacheDir)) return [503,null];
            $key=hash('sha256',$format."\0".$endpoint."\0".$token."\0".$id);
            $slot=$cacheDir.'/'.substr($key,0,2).'.json';
            $lock=@fopen($cacheDir.'/provider.lock','c');
            if (!$lock) return [503,null];
            try {
                if (!flock($lock,LOCK_EX|LOCK_NB)) return [503,null];
                $cached=json_decode((string)@file_get_contents($slot,false,null,0,32768),true);
                if (is_array($cached) && ($cached['key']??null)===$key && ($cached['expires']??0)>time()) return [$cached['status'],$cached['body']];
                // Global outbound limit across IDs; no retries after denial.
                $last=(int)@file_get_contents($cacheDir.'/last-request');
                if (time()-$last<($format==='gdps19'?60:2)) return [429,null];
                if (file_put_contents($cacheDir.'/last-request',(string)time())===false) return [503,null];
                $headers="Accept: application/json\r\nUser-Agent: MuchoNewgrounds/1.1\r\n";
                if ($token!=='') $headers.="Authorization: Bearer ".$token."\r\n";
                $http=['method'=>'GET','header'=>$headers,'timeout'=>5,'follow_location'=>0,'ignore_errors'=>true];
                $url=$format==='gdps19'?rtrim($endpoint,'/').'/'.$id:$endpoint.'?id='.$id;
                if ($format==='gd') {
                    $http['method']='POST';
                    $http['header'].="Content-Type: application/x-www-form-urlencoded\r\n";
                    $http['content']=http_build_query(['songID'=>$id]);
                    $url=$endpoint;
                }
                $ctx=stream_context_create(['http'=>$http,
                    'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
                $raw=@file_get_contents($url,false,$ctx,0,16385);
                $status=0;
                foreach ($http_response_header??[] as $line) if (preg_match('~^HTTP/\S+ (\d{3})~',$line,$m)) $status=(int)$m[1];
                if ($status===403 || $status===401) return [403,null];
                if ($status===429) return [429,null];
                if ($status===404) { $body=null; $ttl=60; }
                elseif ($status===200 && is_string($raw) && strlen($raw)<=16384) {
                    if ($format==='gd') {
                        [$status,$body]=GdSongMetadata::parse($id,$raw);
                        if ($status===503) return [503,null];
                    } elseif ($format==='gdps19') {
                        [$status,$body]=Gdps19SongMetadata::parse($id,$raw);
                        if ($status===503) return [503,null];
                    } else $body=json_decode($raw,true);
                    if ($status===200 && !self::valid($body,$id)) return [503,null];
                    $ttl=$status===404?60:300;
                } else return [503,null];
                $tmp=tempnam($cacheDir,'.ng-');
                if ($tmp!==false) {
                    $data=json_encode(['key'=>$key,'expires'=>time()+$ttl,'status'=>$status,'body'=>$body]);
                    if (is_string($data) && file_put_contents($tmp,$data)!==false) @rename($tmp,$slot);
                    @unlink($tmp);
                }
                return [$status,$body];
            } finally { flock($lock,LOCK_UN); fclose($lock); }
        });
    }

    private static function valid(mixed $v,int $id): bool
    {
        return is_array($v) && ($v['id']??null)===$id && ($v['metadata_allowed']??false)===true &&
            is_string($v['title']??null) && trim($v['title'])!=='' && strlen($v['title'])<=512 &&
            is_string($v['artist']??null) && trim($v['artist'])!=='' && strlen($v['artist'])<=512 &&
            !preg_match('/[\x00-\x1f\x7f]/',$v['title'].$v['artist']);
    }

    public function record(int $id): array
    {
        [$status,$v]=($this->fetch)($id);
        if ($status===200 && !self::valid($v,$id)) return [503,null];
        return [$status,$v];
    }

    public function lookup(int $id): array
    {
        [$status,$v]=$this->record($id);
        if ($status===404) return [404,['version'=>1,'error'=>'track_unavailable','reason'=>'provider_not_found','newgrounds_id'=>$id]];
        if ($status!==200) return [503,['version'=>1,'error'=>'provider_unavailable','reason'=>$status===403?'provider_denied':($status===429?'provider_rate_limited':'provider_error'),'newgrounds_id'=>$id]];
        if (!self::valid($v,$id)) return [503,['version'=>1,'error'=>'invalid_provider_metadata']];
        return [200,['version'=>1,'metadata'=>['id'=>$id,'title'=>$v['title'],'artist'=>$v['artist'],
            'source'=>['provider'=>'newgrounds','id'=>$id,'url'=>NewgroundsSource::url($id)],'playable'=>false]]];
    }
}

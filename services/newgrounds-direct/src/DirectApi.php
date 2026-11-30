<?php
declare(strict_types=1);
namespace Mucho\NewgroundsDirect;

final class DirectApi
{
    public function __construct(private AudioPortal $portal, private string $cacheDir){}
    public function handle(array $query):array
    {
        $op=$query['op']??'metadata';
        if($op==='health')return [200,['version'=>2,'service'=>'MuchoNewgroundsDirect','mode'=>'direct_audio_portal','status'=>'ok']];
        if($op!=='metadata')return [404,['version'=>2,'error'=>'unknown_operation']];
        $id=AudioPortal::id($query['id']??null);
        if($id===null)return [400,['version'=>2,'error'=>'invalid_newgrounds_id']];
        if(!is_dir($this->cacheDir)&&!@mkdir($this->cacheDir,0700,true)&&!is_dir($this->cacheDir))
            return [503,['version'=>2,'error'=>'cache_unavailable']];
        $lock=@fopen($this->cacheDir.'/lookup.lock','c');
        if(!$lock)return [503,['version'=>2,'error'=>'cache_unavailable']];
        try{
            if(!flock($lock,LOCK_EX|LOCK_NB))return [429,['version'=>2,'error'=>'lookup_busy']];
            // Bounded disk cache: 256 slots and one upstream request at a time.
            $slot=$this->cacheDir.'/'.sprintf('%02x',$id%256).'.json';
            $entry=json_decode((string)@file_get_contents($slot,false,null,0,8192),true);
            if(is_array($entry)&&($entry['id']??null)===$id&&($entry['expires']??0)>time())
                return [$entry['status'],$entry['body']];
            $until=(int)@file_get_contents($this->cacheDir.'/next-request');
            if($until>time())return [429,['version'=>2,'error'=>'upstream_cooldown','retry_after_seconds'=>$until-time()]];
            // Conservative pace even for uncached IDs. No alternate transport or retry on denial.
            if(file_put_contents($this->cacheDir.'/next-request',(string)(time()+10))===false)
                return [503,['version'=>2,'error'=>'cache_unavailable']];
            [$status,$body]=$this->portal->lookup($id);
            $ttl=$status===200?300:60;
            if(in_array($body['upstream_status']??0,[401,403,429],true)){
                $ttl=300;
                file_put_contents($this->cacheDir.'/next-request',(string)(time()+300));
            }
            $data=json_encode(['id'=>$id,'expires'=>time()+$ttl,'status'=>$status,'body'=>$body],JSON_THROW_ON_ERROR);
            $tmp=tempnam($this->cacheDir,'.cache-');
            if(is_string($tmp)){
                if(file_put_contents($tmp,$data)!==false)@rename($tmp,$slot);
                @unlink($tmp);
            }
            return [$status,$body];
        }finally{flock($lock,LOCK_UN);fclose($lock);}
    }
}

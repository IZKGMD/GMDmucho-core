<?php
declare(strict_types=1);
namespace MuchoCore\Music;

/** Operator-maintained factual metadata, not proof of audio redistribution rights. */
final class NewgroundsMetadataIndex
{
    public function __construct(private string $directory) {}
    public function lookup(int $id): ?array
    {
        if ($id < 1 || $id > 2147483647) return null;
        $file = $this->directory.'/'.intdiv($id,1000).'/'.$id.'.json';
        if (!is_file($file) || is_link($file)) return null;
        $raw = file_get_contents($file,false,null,0,8193);
        if (!is_string($raw) || strlen($raw)>8192) return null;
        $v = json_decode($raw,true);
        if (!is_array($v) || ($v['id']??null)!==$id ||
            ($v['source_url']??null)!==NewgroundsSource::url($id) ||
            !is_string($v['title']??null) || trim($v['title'])==='' || strlen($v['title'])>512 ||
            !is_string($v['artist']??null) || trim($v['artist'])==='' || strlen($v['artist'])>512 ||
            !is_string($v['verified_on']??null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v['verified_on'])) return null;
        return ['id'=>$id,'title'=>$v['title'],'artist'=>$v['artist'],
            'source'=>['provider'=>'newgrounds','id'=>$id,'url'=>$v['source_url']],
            'metadata_origin'=>'verified_public_record','verified_on'=>$v['verified_on'],'playable'=>false];
    }
}

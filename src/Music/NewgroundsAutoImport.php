<?php
declare(strict_types=1);
namespace MuchoCore\Music;

use PDO;

/** Import from an explicitly authorized catalog with verified MP3 assets. */
final class NewgroundsAutoImport
{
    private \Closure $open;
    private \Closure $inspect;
    public function __construct(private PDO $db, private string $musicDir, private string $privateDir,
        private string $mediaBase, private string $publicBase, ?callable $open=null, ?callable $inspect=null)
    {
        foreach ([$mediaBase,$publicBase] as $base) {
            if (!preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]+)?(?:/[A-Za-z0-9_-]+)*$~D',$base))
                throw new \InvalidArgumentException('Invalid configured media origin');
        }
        $this->open=$open===null?static function(string $url) {
            $ctx=stream_context_create(['http'=>['method'=>'GET','timeout'=>8,'follow_location'=>0,
                'header'=>"Accept: audio/mpeg\r\nUser-Agent: MuchoNewgrounds/1.2\r\n"],
                'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
            $stream=@fopen($url,'rb',false,$ctx);
            if (!$stream) return null;
            $headers=stream_get_meta_data($stream)['wrapper_data']??[];
            if (!preg_match('~^HTTP/\S+ 200(?: |$)~',$headers[0]??'')) {fclose($stream);return null;}
            return $stream;
        }:\Closure::fromCallable($open);
        $this->inspect=$inspect===null?static fn(string $file):bool=>in_array(
            (new \finfo(FILEINFO_MIME_TYPE))->file($file),['audio/mpeg','audio/mp3','audio/x-mpeg'],true
        ):\Closure::fromCallable($inspect);
    }

    /** Accept only an ID-bound path plus explicit permission, exact size and hash. */
    public static function grant(int $id, array $record): ?array
    {
        $a=$record['audio']??null;
        if (($record['id']??null)!==$id || ($record['metadata_allowed']??false)!==true ||
            !is_array($a) || ($a['redistribution_allowed']??false)!==true ||
            !is_string($a['license']??null) || trim($a['license'])==='' || strlen($a['license'])>128 ||
            ($a['file']??null)!==$id.'.mp3' ||
            !is_int($a['bytes']??null) || $a['bytes']<1 || $a['bytes']>20*1024*1024 ||
            !is_string($a['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$a['sha256'])) return null;
        foreach (['title','artist'] as $field) {
            $v=$record[$field]??null;
            if (!is_string($v) || trim($v)==='' || !preg_match('//u',$v) ||
                mb_strlen($v,'UTF-8')>128 || preg_match('/[\x00-\x1f\x7f]/',$v)) return null;
        }
        return $a;
    }

    public function import(int $id,array $record): bool
    {
        $grant=self::grant($id,$record);
        if (!$grant) return false;
        foreach ([$this->privateDir,$this->musicDir] as $dir)
            if (!is_dir($dir) && !@mkdir($dir,0770,true) && !is_dir($dir)) return false;
        $lock=@fopen($this->privateDir.'/import.lock','c');
        if (!$lock) return false;
        $tmp=null;$dest=null;$in=null;$out=null;$published=false;
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) return false;
            // Do not re-import disabled/pending tracks or override moderation.
            $q=$this->db->prepare('SELECT id FROM songs WHERE newgrounds_id=? LIMIT 1');
            $q->execute([$id]);
            if ($q->fetchColumn()!==false) return false;
            // Bound total automatic imports and frequency independently of lookup requests.
            $q=$this->db->query("SELECT COUNT(*) FROM songs WHERE download_url LIKE '%/music/ngauto-%'");
            if ((int)$q->fetchColumn()>=100) return false;
            $last=(int)@file_get_contents($this->privateDir.'/last-import');
            if (time()-$last<10) return false;
            if (file_put_contents($this->privateDir.'/last-import',(string)time())===false) return false;
            $tmp=tempnam($this->privateDir,'ng-');
            if ($tmp===false) return false;
            $in=($this->open)(rtrim($this->mediaBase,'/').'/'.$grant['file']);
            if (!is_resource($in)) return false;
            $out=fopen($tmp,'wb');
            if (!$out) return false;
            $n=stream_copy_to_stream($in,$out,$grant['bytes']+1);
            fclose($out);$out=null;
            fclose($in);$in=null;
            if ($n!==$grant['bytes'] || !hash_equals($grant['sha256'],(string)hash_file('sha256',$tmp)) ||
                !($this->inspect)($tmp)) return false;
            $name='ngauto-'.$id.'-'.bin2hex(random_bytes(8)).'.mp3';
            $dest=$this->musicDir.'/'.$name;
            if (!chmod($tmp,0640) || !rename($tmp,$dest)) return false;
            $tmp=null;
            $q=$this->db->prepare('INSERT INTO songs (name,author_id,author_name,size,download_url,is_verified,newgrounds_id)
                VALUES (?,0,?,?,?,1,?)');
            $q->execute([$record['title'],$record['artist'],round($grant['bytes']/1048576,2),
                rtrim($this->publicBase,'/').'/music/'.$name,$id]);
            $published=true;
            return true;
        } finally {
            if (is_resource($in)) fclose($in);
            if (is_resource($out)) fclose($out);
            if (is_string($tmp)) @unlink($tmp);
            if (!$published && is_string($dest)) @unlink($dest);
            flock($lock,LOCK_UN);fclose($lock);
        }
    }
}

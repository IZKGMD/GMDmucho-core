<?php
declare(strict_types=1);

namespace Mucho\NewgroundsDirect;

/**
 * Independent Audio Portal metadata client. No GDPS database, alternate host,
 * authentication impersonation, hidden media extraction, or audio mirroring.
 */
final class AudioPortal
{
    private const LIMIT = 2097152;
    private \Closure $fetch;

    /** Test transport returns [HTTP status, HTML]. */
    public function __construct(?callable $fetch = null)
    {
        $this->fetch = $fetch === null ? self::request(...) : \Closure::fromCallable($fetch);
    }

    public static function id(mixed $input): ?int
    {
        if (!is_string($input) || !preg_match(
            '~\A(?:https://(?:www\.)?newgrounds\.com/audio/listen/)?([1-9][0-9]{0,9})/?\z~D',
            trim($input), $m
        ) || (float)$m[1]>2147483647) return null;
        return (int)$m[1];
    }

    public static function page(int $id): string
    {
        return 'https://www.newgrounds.com/audio/listen/'.$id;
    }

    private static function request(int $id): array
    {
        $body='';
        $curl=curl_init(self::page($id));
        curl_setopt_array($curl,[
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>4,
            CURLOPT_TIMEOUT=>10,
            CURLOPT_SSL_VERIFYPEER=>true,
            CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_USERAGENT=>'MuchoNewgrounds/2.0 (+https://github.com/IZKGMD/MuchoSDK)',
            CURLOPT_HTTPHEADER=>['Accept: text/html'],
            CURLOPT_WRITEFUNCTION=>static function($ch,string $data) use (&$body): int {
                if (strlen($body)+strlen($data)>self::LIMIT) return 0;
                $body.=$data;
                return strlen($data);
            },
        ]);
        $ok=curl_exec($curl);
        $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return [$ok===false && $status===200?0:$status,$body];
    }

    /** Scan a complete JSON object, honoring escapes and braces in strings. */
    private static function objectAt(string $text,int $start): ?array
    {
        $depth=0;$quoted=false;$escaped=false;
        $end=min(strlen($text),$start+65536);
        for($i=$start;$i<$end;$i++){
            $c=$text[$i];
            if($quoted){
                if($escaped){$escaped=false;continue;}
                if($c==='\\'){$escaped=true;continue;}
                if($c==='"')$quoted=false;
                continue;
            }
            if($c==='"'){$quoted=true;continue;}
            if($c==='{')++$depth;
            if($c==='}' && --$depth===0){
                $v=json_decode(substr($text,$start,$i-$start+1),true,32);
                return is_array($v)?$v:null;
            }
        }
        return null;
    }

    private static function clean(mixed $s,bool $encoded=false): ?string
    {
        if(!is_string($s))return null;
        if($encoded)$s=rawurldecode($s);
        $s=trim($s);
        return $s!=='' && strlen($s)<=512 && preg_match('//u',$s) &&
            !preg_match('/[\x00-\x1f\x7f]/',$s)?$s:null;
    }

    private static function samePage(string $url,int $id): bool
    {
        return $url===self::page($id)||$url==='https://newgrounds.com/audio/listen/'.$id;
    }

    /** Interpret public page metadata only, never treat a player URL as a license. */
    public static function parse(int $id,string $html): ?array
    {
        if($html===''||strlen($html)>self::LIMIT)return null;
        $doc=new \DOMDocument();
        if(!@$doc->loadHTML($html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))return null;
        $x=new \DOMXPath($doc);
        $identity=false;
        foreach($x->query('//link[@rel="canonical"]/@href | //meta[@property="og:url"]/@content') as $node){
            if(!self::samePage($node->nodeValue,$id))return null;
            $identity=true;
        }
        if(!$identity)return null;
        $title=self::clean($x->evaluate('string((//meta[@property="og:title"]/@content)[1])'));
        if($title===null)return null;
        $artist=null;
        // Inspect public embedded metadata objects independently of property order.
        foreach($x->query('//script[not(@src)]') as $script){
            $js=$script->textContent;
            if(!preg_match_all('/"params"\s*:\s*(\{)/',$js,$m,PREG_OFFSET_CAPTURE))continue;
            foreach(array_slice($m[1],0,32) as $match){
                $p=self::objectAt($js,$match[1]);
                if($p===null)continue;
                $name=self::clean($p['name']??null,true);
                $author=self::clean($p['artist']??null,true);
                if($name!==$title||$author===null)continue;
                if(isset($p['id']) && (string)$p['id']!==(string)$id)continue;
                if($artist!==null && $artist!==$author)return null;
                $artist=$author;
            }
        }
        // Some page versions provide author in a standard meta element.
        if($artist===null)$artist=self::clean($x->evaluate('string((//meta[@name="author"]/@content)[1])'));
        if($artist===null)return null;
        $download=false;
        foreach($x->query('//a[@href and not(@hidden) and not(@aria-disabled="true") and not(ancestor-or-self::*[@hidden])]') as $a){
            $href=$a->getAttribute('href');
            if($href==='/audio/download/'.$id||$href==='https://www.newgrounds.com/audio/download/'.$id){
                $download=true;break;
            }
        }
        return ['id'=>$id,'title'=>$title,'artist'=>$artist,'source_url'=>self::page($id),
            'public_download_link_present'=>$download,'game_use_permission'=>'unknown','playable'=>false];
    }

    public function lookup(int $id): array
    {
        if($id<1||$id>2147483647)return [400,['version'=>2,'error'=>'invalid_newgrounds_id']];
        [$status,$html]=($this->fetch)($id);
        if($status===404)return [404,['version'=>2,'error'=>'track_not_found','newgrounds_id'=>$id]];
        if($status!==200)return [503,['version'=>2,'error'=>'newgrounds_unavailable',
            'reason'=>in_array($status,[401,403],true)?'upstream_denied':($status===429?'upstream_rate_limited':'upstream_error'),
            'upstream_status'=>$status,'newgrounds_id'=>$id]];
        $track=self::parse($id,$html);
        return $track===null?[502,['version'=>2,'error'=>'unrecognized_audio_page','newgrounds_id'=>$id]]:
            [200,['version'=>2,'source'=>'newgrounds_direct','metadata'=>$track]];
    }
}

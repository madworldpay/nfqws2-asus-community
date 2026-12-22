<?php
require_once __DIR__.'/platform.php';

/** Discover a Googlevideo edge for this router using the public mapping endpoint. */
final class NfqwsYoutubeMediaDiscovery
{
    public const FALLBACK='manifest.googlevideo.com';
    private const LIMIT=4096;
    private const URLS=[
        'https://redirector.googlevideo.com/report_mapping?di=no',
        'https://redirector.gvt1.com/report_mapping?di=no',
    ];
    // Public cluster-name substitution, also used in Zapret GUI's
    // src/blockcheck/googlevideo_discovery.py (6edcbd1caba8548fb7977fca2ebb18753026cc3b).
    private const CLUSTER_FROM='uzpkfa50vqlgb61wrmhc72xsnid83ytoje94-';
    private const CLUSTER_TO='0123456789abcdefghijklmnopqrstuvwxyz-';

    public static function validTarget(mixed $host):bool
    {
        return is_string($host)&&($host===self::FALLBACK||
            preg_match('/^rr1---sn-[a-z0-9](?:[a-z0-9-]{0,52}[a-z0-9])?\.googlevideo\.com$/D',$host)===1);
    }

    /** The response includes a source address. Retain only the derived hostname. */
    public static function parse(string $body):?string
    {
        if(strlen($body)>self::LIMIT||!preg_match('/^[ \t]*([0-9a-f:.]+)[ \t]*=>[ \t]*([a-z0-9-]{1,54})(?=[ \t\r\n(]|$)/mi',$body,$m)||
            @inet_pton($m[1])===false)return null;
        $host='rr1---sn-'.strtr(strtolower($m[2]),self::CLUSTER_FROM,self::CLUSTER_TO).'.googlevideo.com';
        return self::validTarget($host)?$host:null;
    }

    private static function fetch(string $url):?string
    {
        $curl=NfqwsPlatform::native()?'/usr/bin/curl':'/opt/bin/curl';
        if(is_executable($curl)){
            $r=NfqwsPlatform::run([$curl,'-q','-4','--silent','--noproxy','*','--proto','=https',
                '--connect-timeout','3','--max-time','5','--max-filesize',(string)self::LIMIT,
                '--write-out',"\n%{http_code}",$url],6,[],self::LIMIT+8);
            $lines=$r['output'];$code=array_pop($lines);
            return $r['status']===0&&$code==='200'?implode("\n",$lines):null;
        }
        if(!function_exists('curl_init'))return null;
        $handle=curl_init($url);if($handle===false)return null;$body='';
        try{
            $options=[CURLOPT_NOPROXY=>'*',CURLOPT_IPRESOLVE=>CURL_IPRESOLVE_V4,
                CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>5,CURLOPT_SSL_VERIFYHOST=>2,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$body):int{
                    if(strlen($body)+strlen($chunk)>self::LIMIT)return 0;
                    $body.=$chunk;return strlen($chunk);
                }];
            if(defined('CURLOPT_PROTOCOLS_STR'))$options[CURLOPT_PROTOCOLS_STR]='https';
            else $options[CURLOPT_PROTOCOLS]=CURLPROTO_HTTPS;
            if(!curl_setopt_array($handle,$options)||curl_exec($handle)===false||curl_getinfo($handle,CURLINFO_RESPONSE_CODE)!==200)return null;
            return $body;
        }finally{curl_close($handle);}
    }

    public static function discover(?callable $fetch=null):?string
    {
        $fetch??=[self::class,'fetch'];
        foreach(self::URLS as $url){
            try{$body=$fetch($url);}catch(Throwable $e){continue;}
            if(is_string($body)&&($host=self::parse($body))!==null)return $host;
        }
        return null;
    }

    /** The reserved target keeps the agreed probe budget unchanged. */
    public static function replaceSlot(array $domains,?string $host):array
    {
        $index=array_search(self::FALLBACK,$domains,true);
        if($index===false)throw new RuntimeException('invalid_request');
        $target=self::validTarget($host)&&!in_array($host,$domains,true)?$host:self::FALLBACK;
        $domains[$index]=$target;
        return ['domains'=>$domains,'target'=>$target];
    }
}

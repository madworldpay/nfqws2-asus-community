<?php
require_once __DIR__.'/support-json-schema.php';
require_once __DIR__.'/dpi-options.php';
final class AsusDpiNative
{
    public const KEYS=['network_info','dns_availability','domain_inspection','tcp16','whitelist_sni','telegram','fingerprint_burst'];
    public static function version(mixed $value): ?string
    {
        if(!is_string($value)||!preg_match('/^v?(5\.0\.0-alpha\.2[12])$/D',$value,$m))return null;
        return 'v'.$m[1];
    }
    /** Test 0 carries optional mapping metadata in .22. One probe per job step still applies. */
    public static function result(mixed $v,int $group): mixed
    {
        if(!isset(self::KEYS[$group])||!is_object($v)||($v->schema_version??null)!==1||!is_object($v->results??null))
            throw new RuntimeException('invalid_dpi');
        $results=get_object_vars($v->results);
        $key=self::KEYS[$group];
        if(!array_key_exists($key,$results))throw new RuntimeException('invalid_dpi');
        $r=$results[$key];unset($results[$key]);
        if($results){
            if($group!==0||self::version($v->version??null)!=='v5.0.0-alpha.22'||!is_object($results['ggc']??null)||
               array_diff(array_keys($results),['ggc','ggc_control','ggc_ip_mismatch'])||
               (array_key_exists('ggc_control',$results)&&!is_object($results['ggc_control']))||
               (array_key_exists('ggc_ip_mismatch',$results)&&!is_bool($results['ggc_ip_mismatch'])))
                throw new RuntimeException('invalid_dpi');
        }
        if(in_array($group,[2,3],true)?!is_array($r):!is_object($r))throw new RuntimeException('invalid_dpi');
        return $r;
    }
    /** Keep .22's mapped cache nodes in the private document, outside the fixed comparison set.
     * Never discard an explicit target, forgive a missing row or accept unrelated extras. */
    public static function domainSample(array $rows,mixed $requested,mixed $version,bool $strict=false): array
    {
        if(self::version($version)!=='v5.0.0-alpha.22'||!is_array($requested)||!array_is_list($requested)||
           !$requested||(!$strict&&count($rows)<=count($requested)))return $rows;
        $invalid=$strict?[]:$rows;
        $expected=[];$seen=[];$sample=[];
        foreach($requested as $host){
            // The upstream file reader applies clean_domain, including to stock URL paths.
            if(!is_string($host))return $invalid;
            $host=preg_replace('~^https?://~','',strtolower(trim($host)));
            $host=preg_split('~[/?#]~',$host,2)[0];
            if(preg_match('/^\[([^]]+)\](?::[0-9]+)?$/D',$host,$m))$host=$m[1];
            elseif(substr_count($host,':')<2)$host=trim(preg_replace('/:[0-9]+$/D','',$host),'.');
            if($host===''||isset($expected[$host]))return $invalid;
            $expected[$host]=true;
        }
        foreach($rows as $row){
            if(!is_string($row['domain']??null))return $invalid;
            $host=strtolower($row['domain']);
            if(isset($seen[$host]))return $invalid;
            $seen[$host]=true;
            if(isset($expected[$host]))$sample[]=$row;
            elseif(!preg_match('/^r1\.[a-z0-9][a-z0-9-]{0,62}\.googlevideo\.com$/D',$host))return $invalid;
        }
        return count($sample)===count($expected)?$sample:$invalid;
    }
    public static function group(string $raw,int $group): array
    {
        $v=AsusSupportSchema::decode($raw,1048576,'invalid_dpi');
        self::result($v,$group);
        return ['group'=>$group,'document'=>json_decode($raw,true,32,JSON_THROW_ON_ERROR)];
    }
    public static function document(array $job,array $groups,array $context,array $settings,array $coverage,array $messages,int $limit=1048576): string
    {
        $version=null;
        foreach($groups as $g){
            $source=self::version($g['document']['version']??null);
            if($source===null)continue;
            if($version!==null&&$version!==$source)throw new RuntimeException('invalid_dpi');
            $version=$source;
        }
        $doc=['type'=>'nfqws2_dpi_native','schema_version'=>1,'detector_version'=>$version??AsusDpiOptions::metadata()['version'],'origin'=>'router',
            'started_at'=>gmdate('Y-m-d\TH:i:s\Z',$job['started_at']),'finished_at'=>gmdate('Y-m-d\TH:i:s\Z',$job['finished_at']),
            'state'=>$job['state'],'selected_tests'=>$job['tests'],'settings'=>$settings,'coverage'=>$coverage,'context'=>$context,'groups'=>array_values($groups),'messages'=>$messages];
        if($job['messages_truncated']??false)$doc['messages_truncated']=true;
        $raw=json_encode($doc,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
        if(strlen($raw)>min($limit,1048576))throw new RuntimeException('output_limit');return $raw;
    }
}

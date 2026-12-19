<?php
require_once __DIR__.'/smartdns-profile.php';
require_once __DIR__.'/resource-paths.php';

/** Compile extra profiles for the active TCP strategy. No writes or shell evaluation.
 * Insert after the existing IP profile, immediately before the normal host/AUTO
 * fallback. Each name gets its own IP file so a group's addresses never form a
 * Cartesian product with its names. Files must exist before the service starts.
 */
final class NfqwsSmartDnsLinkPlan
{
    private const ROOT='/opt/var/lib/nfqws2-asus/smartdns-link';
    private const HOST_EXCLUDES=['hostlist-exclude','hostlist-exclude-domains'];
    private const IP_EXCLUDES=['ipset-exclude','ipset-exclude-ip'];
    private const ACTIONS=['filter-l3','filter-l7','payload','in-range','out-range','lua-desync'];
    private const BASE=['lua-init','blob','fastpath-workaround','ipcache-lifetime','lua-gc','debug'];
    private const TCP_FUNCTIONS=['pass','send','fake','multisplit','multidisorder','multidisorder_legacy',
        'hostfakesplit','fakedsplit','fakeddisorder','tcpseg','oob','http_domcase','http_hostcase',
        'http_methodeol','http_unixeol','circular','wsize','wssize','wssize_fixer','tls_client_hello_clone'];

    private static function supported(bool $ok):void
    {
        if(!$ok)throw new UnexpectedValueException('unsupported_smartdns_link');
    }

    /** Only full, canonical options. In particular getopt_long_only aliases can
     * otherwise introduce a split profile or enable process-wide hostname caching.
     */
    private static function options(mixed $value,array $allowed,string $platform):array
    {
        self::supported(is_string($value)&&strlen($value)<=65536&&!preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value));
        $config=NfqwsPlatform::settings($platform)['config'];
        $log=NfqwsPlatform::translate('/opt/var/log/nfqws2.log',$platform);
        $out=[];
        foreach(explode("\n",$value)as $line){
            $line=trim($line);
            if($line===''||str_starts_with($line,'#')){
                // The startup shell splits a quoted setting without evaluating
                // comments. Never hide an option inside a descriptive line.
                self::supported(!preg_match('/(?:^|\s)-/',$line));
                continue;
            }
            foreach(preg_split('/[ \t]+/',$line)as $word){
                if($word==='--new'&&in_array('new',$allowed,true)){$out[]=['new',''];continue;}
                self::supported(preg_match('~^--([a-z][a-z0-9-]*)=([A-Za-z0-9_.:/@+,=^<\-]+)$~D',$word,$m)===1);
                [, $key,$arg]=$m;
                self::supported(in_array($key,$allowed,true)&&strlen($arg)<=4096);
                if($key==='in-range'||$key==='out-range'){
                    // A numeric position by itself is not a range in nfq2.
                    self::supported(preg_match('/^(?:[ax]|(?:[ndspb]\d{1,9})?[-<][ndspb]\d{1,9}|[ndspb]\d{1,9}-)$/D',$arg)===1);
                }else self::supported(!str_contains($arg,'<'));
                if(in_array($key,['ipset','ipset-exclude','hostlist','hostlist-auto','hostlist-exclude'],true)){
                    $canonical=NfqwsResourcePaths::canonical($arg);
                    self::supported(str_starts_with($arg,$config.'/lists/')&&$canonical!==null&&
                        NfqwsPlatform::translate($canonical,$platform)===$arg);
                }elseif($key==='hostlist-domains'||$key==='hostlist-exclude-domains'){
                    foreach(explode(',',$arg)as $domain){
                        if(str_starts_with($domain,'^'))$domain=substr($domain,1);
                        AsusSmartDnsProfile::domain($domain,'domains');
                    }
                }elseif($key==='ipset-exclude-ip'||$key==='ipset-ip'){
                    foreach(explode(',',$arg)as $item){
                        [$address,$prefix]=array_pad(explode('/',$item,2),2,null);
                        $packed=@inet_pton($address);
                        self::supported($packed!==false&&($prefix===null||
                            (preg_match('/^[0-9]{1,3}$/D',$prefix)===1&&(int)$prefix<=strlen($packed)*8)));
                    }
                }elseif($key==='hostlist-auto-debug'){
                    self::supported(preg_match('~^'.preg_quote(substr($log,0,-4),'~').'(?:[-.][A-Za-z0-9_-]+)?\.log$~D',$arg)===1);
                }elseif($key==='lua-init'){
                    $canonical=NfqwsResourcePaths::canonical(substr($arg,1));
                    self::supported(str_starts_with($arg,'@'.$config.'/lua/')&&str_ends_with($arg,'.lua')&&
                        $canonical!==null&&NfqwsPlatform::translate($canonical,$platform)===substr($arg,1));
                }elseif($key==='blob'){
                    self::supported(preg_match('~^[A-Za-z_][A-Za-z_0-9]*:(?:0x[0-9a-fA-F]+|@('.preg_quote($config,'~').'/blobs/.+))$~D',$arg,$blob)===1);
                    if(isset($blob[1])){
                        $canonical=NfqwsResourcePaths::canonical($blob[1]);
                        self::supported($canonical!==null&&NfqwsPlatform::translate($canonical,$platform)===$blob[1]);
                    }
                }elseif($key==='fastpath-workaround'){
                    self::supported(in_array($arg,['0','1','auto'],true));
                }elseif(in_array($key,['ipcache-lifetime','lua-gc','debug'],true)){
                    self::supported(preg_match('/^[0-9]+$/D',$arg)===1);
                }
                $out[]=[$key,$arg];
            }
        }
        return $out;
    }

    private static function tcp(array $options):array
    {
        $seen=[];$action=false;$out=[];
        foreach($options as [$key,$arg]){
            if(str_starts_with($key,'filter-')){
                self::supported(!isset($seen[$key]));
                $seen[$key]=true;
            }
            if($key==='filter-tcp'){
                foreach(explode(',',$arg)as $range){
                    self::supported(preg_match('/^([1-9]\d{0,4})(?:-([1-9]\d{0,4}))?$/D',$range,$v)===1);
                    $end=(int)($v[2]??$v[1]);
                    self::supported($end<=65535&&$end>=(int)$v[1]);
                }
            }elseif($key==='filter-l3'){
                self::supported(!array_diff(explode(',',$arg),['ipv4','ipv6']));
            }elseif($key==='filter-l7'){
                $protocols=explode(',',$arg);
                self::supported(!array_diff($protocols,['tls','http','mtproto'])&&count(array_intersect($protocols,['tls','http']))>0);
            }elseif($key==='payload'){
                self::supported(!array_diff(explode(',',$arg),['tls_client_hello','tls_server_hello','http_req','http_reply','mtproto_initial','all','known']));
            }elseif($key==='lua-desync'){
                $params=explode(':',$arg);
                self::supported(in_array(array_shift($params),self::TCP_FUNCTIONS,true));
                foreach($params as $p)self::supported(preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:=[A-Za-z0-9_.+,=\-]+)?$/D',$p)===1);
                $action=true;
            }
            $out[]="--$key=$arg";
        }
        self::supported(isset($seen['filter-tcp'])&&$action);
        return $out;
    }

    public static function arguments(array $config,array $domains,string $runtimeRoot=self::ROOT,?string $platform=null):?string
    {
        try{
            $platform??=NfqwsPlatform::current();
            self::supported(array_is_list($domains)&&count($domains)>=1&&count($domains)<=AsusSmartDnsProfile::MAX_CATEGORY_DOMAINS);
            self::supported($runtimeRoot===self::ROOT||(strlen($runtimeRoot)<=256&&preg_match('~^/tmp(?:/[A-Za-z0-9_-][A-Za-z0-9_.-]*)+$~D',$runtimeRoot)===1));
            // Earlier profiles stay in front. Their local actions never enter the
            // linked profile. Check their flags for process-wide side effects.
            self::options($config['NFQWS_BASE_ARGS']??'',self::BASE,$platform);
            $excludes=[...self::HOST_EXCLUDES,...self::IP_EXCLUDES];
            $previous=[...self::ACTIONS,...$excludes,'filter-udp','hostlist','hostlist-domains','ipset','ipset-ip'];
            self::options($config['NFQWS_ARGS_UDP']??'',$previous,$platform);
            self::options($config['NFQWS_ARGS_QUIC']??'',$previous,$platform);
            self::options($config['NFQWS_ARGS_CUSTOM']??'',[...$previous,'filter-tcp','new'],$platform);
            $tcp=self::tcp(self::options($config['NFQWS_ARGS']??'',[...self::ACTIONS,...$excludes,'filter-tcp'],$platform));
            $hosts=self::options($config['NFQWS_EXTRA_ARGS']??'',[...$excludes,'hostlist','hostlist-domains','hostlist-auto','hostlist-auto-debug'],$platform);
            $scope=array_column($hosts,0);
            self::supported(count(array_intersect($scope,['hostlist','hostlist-domains','hostlist-auto']))>0);
            self::supported(!in_array('hostlist-auto-debug',$scope,true)||in_array('hostlist-auto',$scope,true));
            $all=self::options($config['MODE_ALL']??'',$excludes,$platform);
            $ip=self::options($config['NFQWS_ARGS_IPSET']??'',[...self::IP_EXCLUDES,'ipset','ipset-ip'],$platform);
            foreach([...$hosts,...$all,...$ip]as [$key,$arg]){
                if(in_array($key,$excludes,true)&&!in_array("--$key=$arg",$tcp,true))$tcp[]="--$key=$arg";
            }
            // No --hostlist-auto or second positive list. Blank ipsets in zapret2
            // normally match all, hence the same sentinel as the stock IP profile.
            $profiles=[];
            $tcpArguments=implode(' ',$tcp);
            // The upstream template copies the TCP actions, filters and exclusions
            // into each branch. Larger groups use a single template to keep the
            // startup argument budget bounded without merging names and addresses.
            $template=count($domains)>4;
            $prefix=$template ? $tcpArguments.' --template=nfqws_smartdns_tcp --new ' : '';
            $branch=$template ? '--import=nfqws_smartdns_tcp' : $tcpArguments;
            foreach($domains as $name){
                self::supported(AsusSmartDnsProfile::domain($name,'domains')===$name&&str_contains($name,'.')
                    &&!preg_match('/^[0-9.]+$/D',$name)&&!isset($profiles[$name]));
                $path=$runtimeRoot.'/'.hash('sha256',$name).'.list';
                $profiles[$name]=$branch." --hostlist-domains=^$name --ipset=$path --ipset-ip=0.0.0.0 --new";
            }
            $result=$prefix.implode(' ',$profiles);
            return strlen($result)<=32768?$result:null;
        }catch(UnexpectedValueException|AsusSmartDnsProfileError $unsupported){
            return null;
        }
    }
}

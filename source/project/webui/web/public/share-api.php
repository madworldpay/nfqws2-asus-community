<?php
require_once __DIR__.'/share-bundle.php';
require_once __DIR__.'/share-source.php';
require_once __DIR__.'/share-strategy.php';
require_once __DIR__.'/share-contributions.php';
require_once __DIR__.'/dpi-saved-store.php';
require_once __DIR__.'/dpi-saved-projector.php';
require_once __DIR__.'/dpi-jobs.php';
require_once __DIR__.'/support-mail.php';
require_once __DIR__.'/support-mail-proof.php';
require_once __DIR__.'/support-channel-setup.php';
/** Fixed commands and saved config path; a draft is data, never a shell command. */
final class AsusShareApi
{
    private const FIELDS=['sharestates'=>[],'sharesavedrefresh'=>[],'sharesavedread'=>['id'],'sharesaveddelete'=>['id'],
        'strategyexport'=>[],'strategyexportinfo'=>[],'sharestrategydraft'=>[],'shareinventory'=>[],'sharednssources'=>[],'shareresourceread'=>['id','source_sha256'],'shareanalyze'=>['selection'],'shareprepare'=>['selection'],'sharesend'=>['envelope','proof','consent','submission_id'],'sharelocation'=>[],'sharechannelconnect'=>[]];
    public function __construct(private ?AsusDpiSavedStore $saved=null,private ?AsusDpiStore $legacy=null,private ?AsusSupportMail $mail=null,
        private string $configPath='/opt/etc/nfqws2/nfqws2.conf',private ?array $versions=null,private ?AsusShareSource $source=null,private ?AsusShareResources $resourceStore=null,private ?AsusShareDns $dnsStore=null)
    {$this->configPath=NfqwsPlatform::translate($this->configPath);}
    public static function validate(array $post): void
    {
        $cmd=$post['cmd']??null;if(!is_string($cmd)||!array_key_exists($cmd,self::FIELDS))throw new RuntimeException('invalid_request');
        if($cmd==='strategyexport'&&array_key_exists('smartdns',$post)){
            if($post['smartdns']!=='1')throw new RuntimeException('invalid_request');
            unset($post['smartdns']);
            if (isset($post['dns_source']) || isset($post['dns_sha256'])) {
                if (!in_array($post['dns_source']??null,['active','draft','legacy'],true) ||
                    !is_string($post['dns_sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$post['dns_sha256']))
                    throw new RuntimeException('invalid_request');
                unset($post['dns_source'],$post['dns_sha256']);
            }
        }
        $keys=array_keys($post);sort($keys);$expected=array_merge(['cmd','csrf_token'],self::FIELDS[$cmd]);sort($expected);
        if($keys!==$expected)throw new RuntimeException('invalid_request');
        foreach($post as $key=>$v)if(!is_string($v)||strlen($v)>(in_array($key,['selection','envelope'],true)?4194304:256))throw new RuntimeException('invalid_request');
        if(isset($post['id'])&&!preg_match('/^[a-f0-9]{32}$/D',$post['id']))throw new RuntimeException('invalid_request');
        if(isset($post['source_sha256'])&&!preg_match('/^[a-f0-9]{64}$/D',$post['source_sha256']))throw new RuntimeException('invalid_request');
        if($cmd==='sharesend'&&($post['consent']!=='send'||!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$post['submission_id'])))throw new RuntimeException('invalid_request');
    }
    private function resources(): AsusShareResources {return $this->resourceStore??=new AsusShareResources();}
    private function dns(): AsusShareDns {return $this->dnsStore??=new AsusShareDns();}
    private function saved(): AsusDpiSavedStore {return $this->saved??=new AsusDpiSavedStore();}
    private function legacy(): AsusDpiStore {return $this->legacy??=new AsusDpiStore();}
    private function mail(): AsusSupportMail {return $this->mail??=new AsusSupportMail();}
    private function config(): string
    {
        if(NfqwsPlatform::native())NfqwsPlatform::guardFile(dirname($this->configPath),basename($this->configPath));
        $raw=@file_get_contents($this->configPath,false,null,0,262145);
        if(!is_string($raw)||strlen($raw)>262144)throw new RuntimeException('strategy_unavailable');return $raw;
    }
    private function versions(): array
    {
        if($this->versions!==null)return $this->versions;
        $path=NfqwsPlatform::sharedFile('report-baseline.json',__DIR__.'/missing-baseline.json');
        $raw=@file_get_contents($path,false,null,0,131073);$v=is_string($raw)&&strlen($raw)<=131072?json_decode($raw,true):null;
        $out=[];foreach(['package_version'=>'core','web_version'=>'web'] as $key=>$name)$out[$name]=is_array($v)&&is_string($v[$key]??null)&&preg_match('/^[A-Za-z0-9.+_-]{1,64}$/D',$v[$key])?$v[$key]:'unknown';
        return $out;
    }
    /** A local download is never a support submission. Only saved strategy
     * fields, ports and their dependencies are eligible, on every platform. */
    private function exportStrategy(int $now,bool $includeDns,array $request):array
    {
        require_once __DIR__.'/import-document.php';
        $original=$this->config();
        $values=AsusImportConfig::parse($original);
        $blocks=array_intersect_key($values,array_flip(AsusImportConfig::BLOCKS));
        if(!array_filter($blocks,static fn($v)=>trim($v)!==''))throw new RuntimeException('strategy_unavailable');
        $config=AsusImportConfig::replace('',$values);
        // Keep the existing portable v4 schema, even on older receivers.
        $context=['purpose'=>'NFQWS2','operator'=>'Unknown','comment'=>''];
        $selection=['strategy'=>['mode'=>'config','config'=>$config,'context'=>$context],
            'context'=>$context,'analysis_config_sha256'=>hash('sha256',$config)];
        if($includeDns){
            $selection['dns']=$this->dns()->strategySelection();
            $dns=$selection['dns'][0];
            if(isset($request['dns_source']) && ($request['dns_source']!==$dns['source_id']
                || !hash_equals($request['dns_sha256'],$dns['source_sha256'])))throw new RuntimeException('source_changed');
        }
        $builder=new AsusShareContributions($this->resources()->forStrategy($config),$this->dns());
        $documents=$builder->prepare($selection,$config,$this->versions(),true);
        if($original!==$this->config())throw new RuntimeException('source_changed');
        $files=[];
        foreach($documents as $type=>$bytes){
            $files[]=AsusShareBundle::file($type,'NFQWS2_'.strtoupper($type).'_'.gmdate('Y-m-d_H-i-s',$now).'Z.json',$bytes);
        }
        // v4 needs a fresh file UUID. It is not a router or installation ID.
        $id=bin2hex(random_bytes(16));
        $id[12]='4';
        $id[16]=dechex(8|(hexdec($id[16])&3));
        $uuid=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split($id,4));
        $document=['version'=>4,'submission_id'=>$uuid,'files'=>$files];
        $check=AsusImportDocument::read([json_encode($document,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)]);
        foreach($check['values'] as $v)if(preg_match('/\b(?:VARIABLE|NETWORK)_[1-9][0-9]*\b/',$v))
            throw new RuntimeException('strategy_scope_incomplete');
        return $document;
    }
    private static function keys(array $value,array $allowed,array $required=[]): void
    {if(array_diff(array_keys($value),$allowed)||array_diff($required,array_keys($value)))throw new RuntimeException('invalid_request');}
    public function handle(array $post,string $sessionKey,int $now): array
    {
        self::validate($post);
        switch($post['cmd']) {
            case 'shareinventory':return $this->resources()->inventory();
            case 'sharednssources':return $this->dns()->sources();
            case 'shareresourceread':return $this->resources()->read($post['id'],$post['source_sha256']);
            case 'shareanalyze':
                $a=AsusSupportSchema::decode($post['selection'],4194304,'invalid_request');if(!is_object($a))throw new RuntimeException('invalid_request');
                $a=AsusSupportSchema::toArray($a);
                return (new AsusShareContributions($this->resources(),$this->dns()))->analyze($a,isset($a['strategy'])?$this->config():'');
            case 'sharesend':
                $envelope=AsusShareBundle::envelope($post['envelope'],$post['submission_id']);
                if(!AsusShareBundle::verify($post['proof'],$envelope['files'],$sessionKey,$now,$envelope['source']??null,$envelope['comment']??null))throw new RuntimeException('invalid_proof');
                return $this->mail()->sendShare($post['envelope'],$post['submission_id']);
            case 'sharelocation':return $this->mail()->location();
            case 'sharechannelconnect':return (new AsusSupportChannelSetup())->connect();
            case 'sharestates':
                return ['mail'=>$this->mail()->shareAvailability()+['public_setup_available'=>(new AsusSupportChannelSetup())->available()],'dpi'=>(new AsusDpiJobs())->status(),'saved'=>$this->saved()->list()];
            case 'sharesavedrefresh':return $this->saved()->refresh();
            case 'sharesavedread':return $this->saved()->read($post['id']);
            case 'sharesaveddelete':$this->saved()->delete($post['id']);return ['deleted'=>true];
            case 'strategyexportinfo':
                $dns=$this->dns()->strategySelection()[0];
                return ['origin'=>$dns['source_id'],'sha256'=>$dns['source_sha256']];
            case 'strategyexport':return $this->exportStrategy($now,isset($post['smartdns']),$post);
            case 'sharestrategydraft':
                $config=$this->config();$draft=AsusShareStrategy::discover($config);$draft['config']=$config;return $draft;
            case 'shareprepare':
                $v=AsusSupportSchema::decode($post['selection'],4194304,'invalid_request');
                if(!is_object($v))throw new RuntimeException('invalid_request');$v=AsusSupportSchema::toArray($v);
                $version=$v['version']??3;if(!in_array($version,[3,4],true))throw new RuntimeException('invalid_request');
                if($version===3){self::keys($v,['report','dpi','strategy','link_installation']);if(strlen($post['selection'])>2097152)throw new RuntimeException('invalid_request');}
                else self::keys($v,['version','report','dpi','strategy','resources','dns','artifact','context','analysis_config_sha256','link_installation','comment'],['version']);$files=[];
                if(array_key_exists('comment',$v)&&!is_string($v['comment']))throw new RuntimeException('invalid_request');
                if(isset($v['link_installation'])&&!is_bool($v['link_installation']))throw new RuntimeException('invalid_request');
                if(isset($v['artifact'])) {
                    self::keys($v,['version','artifact','comment'],['version','artifact']);
                    if($version!==4||!is_array($v['artifact']))throw new RuntimeException('invalid_request');
                    $input=$v['artifact'];self::keys($input,['filename','media_type','data_base64'],['filename','media_type','data_base64']);
                    if(!is_string($input['filename'])||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D',$input['filename'])||
                        !in_array($input['media_type'],['application/json','text/plain','text/yaml','text/x-shellscript','application/zip','application/octet-stream'],true)||
                        !is_string($input['data_base64'])||strlen($input['data_base64'])>1398104)throw new RuntimeException('invalid_request');
                    $bytes=base64_decode($input['data_base64'],true);
                    if(!is_string($bytes)||strlen($bytes)<1||strlen($bytes)>1048576||base64_encode($bytes)!==$input['data_base64'])throw new RuntimeException('output_limit');
                    $files[]=AsusShareBundle::file('artifact',$input['filename'],$bytes);
                }
                if(isset($v['report'])) {
                    $r=$v['report'];if(!is_array($r))throw new RuntimeException('invalid_request');self::keys($r,['raw','filename','proof'],['raw','filename','proof']);
                    foreach($r as $s)if(!is_string($s))throw new RuntimeException('invalid_request');
                    if(!AsusReportProof::verify($r['proof'],$r['raw'],$r['filename'],$sessionKey,$now))throw new RuntimeException('invalid_proof');
                    $files[]=AsusShareBundle::file('report',$r['filename'],$r['raw']);
                }
                if(isset($v['dpi'])) {
                    $d=$v['dpi'];if(!is_array($d))throw new RuntimeException('invalid_request');self::keys($d,['kind','id'],['kind','id']);
                    if(!is_string($d['id'])||!preg_match('/^[a-f0-9]{32}$/D',$d['id']))throw new RuntimeException('invalid_request');
                    if($d['kind']==='saved'){$src=$this->saved()->read($d['id']);$raw=json_encode(AsusDpiSavedProjector::project($src['raw'],$src['sha256']),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";}
                    elseif($d['kind']==='legacy')$raw=$this->legacy()->readResult($d['id']);
                    else throw new RuntimeException('invalid_request');
                    $stamp=gmdate('Y-m-d_H-i-s',$now);
                    if($d['kind']==='legacy'){$legacy=AsusSupportSchema::decode($raw,262144,'invalid_dpi');if(!is_object($legacy)||!is_string($legacy->started_at??null)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D',$legacy->started_at))throw new RuntimeException('invalid_dpi');$stamp=str_replace(['T',':'],['_','-'],substr($legacy->started_at,0,-1));}
                    $files[]=AsusShareBundle::file('dpi','NFQWS2_DPI_'.$stamp.'Z.json',$raw);
                }
                if($version===4&&!isset($v['artifact'])) {
                    $extra=(new AsusShareContributions($this->resources(),$this->dns()))->prepare($v,isset($v['strategy'])?$this->config():'',$this->versions());
                    foreach($extra as $type=>$raw)$files[]=AsusShareBundle::file($type,'NFQWS2_'.strtoupper($type).'_'.gmdate('Y-m-d_H-i-s',$now).'Z.json',$raw);
                }elseif(isset($v['strategy'])) {
                    $s=$v['strategy'];if(!is_array($s)||!is_string($s['mode']??null)||!is_array($s['context']??null))throw new RuntimeException('invalid_request');
                    if($s['mode']==='blocks') {
                        self::keys($s,['mode','draft','context'],['mode','draft','context']);if(!is_array($s['draft']))throw new RuntimeException('invalid_request');
                        $raw=AsusShareStrategy::prepare($s['draft'],$s['context'],$this->versions());
                    }elseif($s['mode']==='config') {
                        self::keys($s,['mode','config','context'],['mode','config','context']);if(!is_string($s['config']))throw new RuntimeException('invalid_request');
                        $raw=AsusShareStrategy::fullConfig($s['config'],$s['context'],$this->versions());
                    }else throw new RuntimeException('invalid_request');
                    $files[]=AsusShareBundle::file('strategy','NFQWS2_STRATEGY_'.gmdate('Y-m-d_H-i-s',$now).'Z.json',$raw);
                }
                $source=($this->source??=new AsusShareSource())->capture($v['link_installation']??false,$this->versions());
                return AsusShareBundle::prepare($files,$sessionKey,$now,$source,$version,$v['comment']??null);
        }
        throw new RuntimeException('invalid_request');
    }
}

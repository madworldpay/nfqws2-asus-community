<?php
require_once __DIR__.'/dpi-store.php';
require_once __DIR__.'/share-read.php';
require_once __DIR__.'/resource-paths.php';
/** Explicit copies from NFQWS2's resource directories. No execution or writes. */
final class AsusShareResources
{
    public const FILE_LIMIT=262144;
    public const TOTAL_LIMIT=524288;
    public const COUNT_LIMIT=128;
    private const PICKER_COUNT_LIMIT=256;
    private const KINDS=['lists','lua','blobs'];
    private string $root;
    private AsusShareRead $reader;
    private int $scanCount=self::COUNT_LIMIT;
    public function __construct(?string $root=null,private int $owner=0,private ?array $bundledLua=null,?AsusShareRead $reader=null,private ?string $factoryLists=null)
    {
        $this->root=$root??AsusDpiStore::optPath('/etc/nfqws2');$this->reader=$reader??($root===null?NfqwsPlatform::reader($owner,true):new AsusShareRead($owner,null,null,true));
        if($root===null)$this->factoryLists=AsusDpiStore::optPath('/share/nfqws2-asus/factory/lists');
        if($this->bundledLua===null)$this->bundledLua=$root===null?self::packageLua('/opt',$owner):[];
        // The trusted build manifest uses singular blob/, the runtime directory
        // is blobs/. This mapping never accepts names from an imported document.
        foreach($this->bundledLua as $name=>$row)if(str_starts_with($name,'blob/'))$this->bundledLua['blobs/'.substr($name,5)]=$row;
    }
    /** Full local inputs for the picker's independently bounded library. */
    public static function forPicker(string $root,int $owner,?array $bundledLua,AsusShareRead $reader):self
    {
        $source=new self($root,$owner,$bundledLua,$reader);
        $source->scanCount=self::PICKER_COUNT_LIMIT;
        return $source;
    }
    /** A pinned firmware-owned /opt alias may resolve to USB or internal storage. */
    public static function packageLua(string $alias='/opt',int $owner=0): array
    {
        try {
            if($alias==='/opt'&&NfqwsPlatform::native()){
                $reader=new AsusShareRead($owner);$path=NfqwsPlatform::sharedFile('report-baseline.json',__DIR__.'/missing-baseline.json');
            }else{
            $base=realpath($alias);if($base===false)return [];
            $reader=new AsusShareRead($owner,$base,$alias);
            $path=rtrim($base,'/').'/share/nfqws2-asus/report-baseline.json';
            }
            $stat=$reader->stat($path);
            if(!$stat || $stat['uid']!==$owner || ($stat['mode']&0022)!==0)return [];
            $v=json_decode($reader->bytes($path,131072),true,32,JSON_THROW_ON_ERROR);
            if(!is_array($v['resources']??null)||!is_array($v['package_lists']??[]))return [];
            $resources=$v['resources'];
            foreach($v['package_lists']??[] as $name=>$pin){
                if(!NfqwsResourcePaths::isPackageListPin($name,$pin)||isset($resources[$name]))return [];
                $resources[$name]=$pin;
            }
            return $resources;
        } catch(Throwable $e) {return [];}
    }
    private function directory(string $path): bool { return $this->reader->directory($path); }
    private static function name(string $name): bool
    {return $name!==''&&$name!=='.'&&$name!=='..'&&strlen($name)<=128&&preg_match('//u',$name)===1&&!preg_match('~[/\\\\\x00-\x1f\x7f]~',$name);}
    private function stat(string $path): ?array { return $this->reader->stat($path); }
    private function bytes(string $path): string
    {
        if(isset($this->learningPaths[$path]))return '';
        return $this->reader->bytes($path,self::FILE_LIMIT);
    }
    /** Only an explicit import may create an active copy of a factory list. */
    public function factoryList(array $file): ?string
    {
        if($this->factoryLists===null||$file['kind']!=='lists')return null;
        $key='lists/'.$file['name'];
        $pin=$this->bundledLua[$key]??null;
        if(!NfqwsResourcePaths::isPackageListPin($key,$pin)||$pin['bytes']!==$file['byte_length']||$pin['sha256']!==$file['sha256'])return null;
        $active=$this->root.'/'.$key;
        clearstatcache(true,$active);
        if(!$this->directory(dirname($active))||@lstat($active)!==false)return null;
        $path=$this->factoryLists.'/'.$file['name'];
        $stat=$this->stat($path);
        if(!$stat||$stat['uid']!==$this->owner||($stat['mode']&0022)!==0||$stat['size']!==$pin['bytes'])return null;
        $bytes=$this->bytes($path);
        return hash_equals($pin['sha256'],hash('sha256',$bytes))?$bytes:null;
    }
    private function entry(string $kind,string $name,string $path,int $size): array
    {
        return ['id'=>substr(hash('sha256',$kind."\0".$name),0,32),'kind'=>$kind,'name'=>$name,'byte_length'=>$size,'path'=>$path];
    }
    private ?array $strategyPaths=null;
    private array $learningPaths=[];
    /** Local export has a closed set of inputs. Unrelated files must not crowd
     * those inputs out of the directory scan or consume its byte budget. */
    public function forStrategy(string $config):self
    {
        $copy=clone $this;
        // A provider can ship an extra blob, or ship identical bytes under
        // another name. A local file must survive re-export on that provider.
        // Leave only the common, pinned Lua and content-addressed list sets
        // eligible for package references. Never change the live inventory.
        $copy->bundledLua=array_filter($this->bundledLua,
            static fn($key)=>str_starts_with($key,'lua/')||str_starts_with($key,'lists/'),ARRAY_FILTER_USE_KEY);
        $copy->strategyPaths=[];
        foreach(AsusShareDependencies::learningTargets($config) as $relative=>$_)
            $copy->learningPaths[$this->root.'/'.$relative]=true;
        foreach(NfqwsResourcePaths::references($config)['valid'] as $ref){
            $copy->strategyPaths[$ref['kind'].'/'.$ref['name']]=$ref;
            if(count($copy->strategyPaths)>self::COUNT_LIMIT)throw new RuntimeException('output_limit');
        }
        return $copy;
    }
    private function strategyEntries():array
    {
        $files=[];
        foreach($this->strategyPaths as $relative=>$ref){
            $path=$this->root.'/'.$relative;
            // Bind each learning target on the receiver, without ever
            // reading or fingerprinting the sender's browsing history.
            if(isset($this->learningPaths[$path])){
                $files[]=$this->entry('lists',$ref['name'],$path,0);
                continue;
            }
            if(!$this->directory(dirname($path)))continue;
            $s=$this->stat($path);
            if($s)$files[]=$this->entry($ref['kind'],$ref['name'],$path,$s['size']);
        }
        return ['files'=>$files,'skipped'=>0,'scan_truncated'=>false];
    }
    private function entries(array $preferred=[]): array
    {
        if($this->strategyPaths!==null)return $this->strategyEntries();
        if(!$this->directory($this->root))throw new RuntimeException('resource_unavailable');
        $priority=[];$files=[];$skipped=0;$truncated=false;
        $requested=array_unique($preferred);
        if(count($requested)>$this->scanCount)$truncated=true;
        foreach(array_slice($requested,0,$this->scanCount) as $relative) {
            $ref=NfqwsResourcePaths::relative($relative);
            if($ref===null)continue;
            // Flat names may only come from the receiver's package inventory.
            // Priority affects scanning order, never the byte or owner checks.
            $stockLua=$ref['kind']==='lua' && isset($this->bundledLua[$relative]);
            if(!$stockLua&&!str_starts_with($ref['name'],'imported/'))continue;
            $path=$this->root.'/'.$relative;
            if(!$this->directory(dirname($path)))continue;
            $s=$this->stat($path);
            if($s)$priority[$relative]=$this->entry($ref['kind'],$ref['name'],$path,$s['size']);
        }
        foreach(self::KINDS as $kind) {
          foreach($kind==='lists'?['']:['','imported/'] as $prefix){
            $dir=$this->root.'/'.$kind.($prefix===''?'':'/imported');
            if(!is_dir($dir)&&!is_link($dir))continue;
            if(!$this->directory($dir)){$skipped++;continue;}
            $handle=@opendir($dir);if(!$handle){$skipped++;continue;}$count=0;
            try {
                while(($name=readdir($handle))!==false) {
                    if($name==='.'||$name==='..')continue;
                    if($prefix===''&&$kind!=='lists'&&$name==='imported')continue;
                    if(++$count>512){$truncated=true;break;}
                    if(!self::name($name)||str_contains($name,'.notactive')||str_contains($name,'-opkg')||str_contains($name,'.opkg-')){$skipped++;continue;}
                    if($prefix!==''&&NfqwsResourcePaths::relative($kind.'/'.$prefix.$name)===null){$skipped++;continue;}
                    $identity=$prefix.$name;$relative=$kind.'/'.$identity;
                    if(isset($priority[$relative]))continue;
                    $path=$dir.'/'.$name;$s=$this->stat($path);if(!$s){$skipped++;continue;}
                    if(count($priority)+count($files)>=$this->scanCount){$truncated=true;break;}
                    $files[$relative]=$this->entry($kind,$identity,$path,$s['size']);
                }
            } finally {closedir($handle);}
          }
        }
        ksort($priority,SORT_STRING);ksort($files,SORT_STRING);
        return ['files'=>array_values($priority+$files),'skipped'=>$skipped,'scan_truncated'=>$truncated];
    }
    public function inventory(array $preferred=[]): array
    {
        $out=$this->entries($preferred);$remaining=2097152;
        foreach($out['files'] as &$row) {
            $path=$row['path'];unset($row['path']);$row['sha256']=null;$row['bundled_lua']=false;$row['bundled_resource']=false;
            if($row['byte_length']>self::FILE_LIMIT){$row['state']='too_large';continue;}
            if($row['byte_length']>$remaining){$row['state']='unavailable';$out['scan_truncated']=true;continue;}
            try{$raw=$this->bytes($path);$row['sha256']=hash('sha256',$raw);$row['state']='available';$remaining-=strlen($raw);}
            catch(RuntimeException $e){$row['state']='unavailable';}
            if($row['kind']==='lists'&&$row['state']==='available'){
                $pin=$this->bundledLua['lists/'.$row['name']]??null;
                if(NfqwsResourcePaths::isPackageListPin('lists/'.$row['name'],$pin)&&
                    ($pin['sha256']??null)===$row['sha256']&&($pin['bytes']??null)===$row['byte_length']){
                    $row['bundled_resource']=true;$row['bundled_name']=$row['name'];
                }
            }
            if(in_array($row['kind'],['lua','blobs'],true)&&$row['state']==='available') {
                if($row['kind']==='lua'){
                    $stat=$this->stat($path);
                    if(!$stat||$stat['uid']!==$this->owner||($stat['mode']&0022)!==0)continue;
                }
                // Prefer the actual package name, then a deterministic exact-byte
                // match for renamed copies. Incoming documents supply no trust.
                $known=$this->bundledLua;ksort($known);$preferred=$row['kind'].'/'.$row['name'];
                if(isset($known[$preferred]))$known=[$preferred=>$known[$preferred]]+$known;
                foreach($known as $name=>$baseline)if(str_starts_with($name,$row['kind'].'/')&&preg_match('~^(lua|blobs)/[A-Za-z0-9_.-]{1,128}$~D',$name)&&is_array($baseline)&&($baseline['bytes']??null)===$row['byte_length']&&($baseline['sha256']??null)===$row['sha256']) {
                    $row['bundled_resource']=true;$row['bundled_lua']=$row['kind']==='lua';$row['bundled_name']=substr($name,strlen($row['kind'])+1);break;
                }
            }
        }
        return $out;
    }
    public function read(string $id,string $sourceSha): array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id)||!preg_match('/^[a-f0-9]{64}$/D',$sourceSha))throw new RuntimeException('invalid_request');
        foreach($this->entries()['files'] as $row)if($row['id']===$id) {
            $emptyLearned=isset($this->learningPaths[$row['path']]);
            if(!$emptyLearned&&!$this->directory(dirname($row['path'])))throw new RuntimeException('source_changed');
            $raw=$this->bytes($row['path']);$hash=hash('sha256',$raw);
            if(!hash_equals($sourceSha,$hash))throw new RuntimeException('source_changed');
            unset($row['path']);$utf8=$row['kind']!=='blobs'&&preg_match('//u',$raw)===1&&!str_contains($raw,"\0");
            $row+=['sha256'=>$hash,'encoding'=>$utf8?'utf8':'base64','data_base64'=>base64_encode($raw)];
            if($utf8)$row['text']=$raw;
            return $row;
        }
        throw new RuntimeException('source_changed');
    }
    public function prepare(array $selections,array $referenceHashes=[]): array
    {
        if(!array_is_list($selections)||count($selections)>self::COUNT_LIMIT)throw new RuntimeException('invalid_request');
        $out=[];$seen=[];$total=0;
        foreach($selections as $v) {
            if(!is_array($v)||array_diff(array_keys($v),['id','source_sha256','text'])||!is_string($v['id']??null)||!is_string($v['source_sha256']??null)||isset($seen[$v['id']]))throw new RuntimeException('invalid_request');
            $seen[$v['id']]=true;$row=$this->read($v['id'],$v['source_sha256']);$raw=base64_decode($row['data_base64'],true);
            if(array_key_exists('text',$v)) {
                if($row['encoding']!=='utf8'||!is_string($v['text'])||strlen($v['text'])>self::FILE_LIMIT||preg_match('//u',$v['text'])!==1||str_contains($v['text'],"\0"))throw new RuntimeException('invalid_resource');
                $raw=$v['text'];
            }
            $sha=hash('sha256',$raw);
            if(($referenceHashes[$row['id']]??null)!==$sha){
                $total+=strlen($raw);if($total>self::TOTAL_LIMIT)throw new RuntimeException('output_limit');
            }
            $out[]=['id'=>$row['id'],'kind'=>$row['kind'],'name'=>basename($row['name']),'encoding'=>$row['encoding'],
                'source_sha256'=>$row['sha256'],'byte_length'=>strlen($raw),'sha256'=>$sha,'data_base64'=>base64_encode($raw)];
        }
        return $out;
    }
}

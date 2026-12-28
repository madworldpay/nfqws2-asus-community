<?php
require_once __DIR__.'/import-transaction.php';
require_once __DIR__.'/import-keenetic.php';
require_once __DIR__.'/update-guard.php';
require_once __DIR__.'/profile-catalog-transport.php';
require_once __DIR__.'/import-addon-catalog-transport.php';
/** Session proof contains hashes only; input documents never reach disk. */
final class AsusImportProof
{
    public static function issue(string $kind,string $digest,string $payload,string $key,int $now): string
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('invalid_state');$head='im1.'.$now.'.'.bin2hex(random_bytes(16)).'.'.$digest;
        return $head.'.'.hash_hmac('sha256',"NFQWS2-IMPORT\0".$kind."\0".$payload."\0".$head,hex2bin($key));
    }
    public static function verify(string $proof,string $kind,string $payload,string $key,int $now): ?string
    {
        if(!preg_match('/^[a-f0-9]{64}$/D',$key)||!preg_match('/^im1\.([1-9][0-9]{0,9})\.([a-f0-9]{32})\.([a-f0-9]{64})\.([a-f0-9]{64})$/D',$proof,$m))return null;
        $issued=(int)$m[1];if((string)$issued!==$m[1]||$issued>$now||$now-$issued>600)return null;$head=substr($proof,0,strrpos($proof,'.'));
        return hash_equals(hash_hmac('sha256',"NFQWS2-IMPORT\0".$kind."\0".$payload."\0".$head,hex2bin($key)),$m[4])?$m[3]:null;
    }
}
final class AsusImportApi
{
    private const FIELDS=['importlocalpack'=>[],'importlocalentry'=>['entry'],'importaddoncatalog'=>[],'importconvert'=>['text'],'importinspect'=>['documents'],'importprepare'=>['documents','selection'],'importapply'=>['documents','selection','proof','request_id'],'importstatus'=>[],'importundo'=>['id','proof'],'importsupplementstate'=>[],'importsupplementpreview'=>['recipe','domains','config_sha256','resources_sha256']];
    private AsusImportTransaction $tx;
    public function __construct(?AsusImportTransaction $tx=null,private mixed $lease=null,private ?AsusSmartDnsStore $dns=null,private ?AsusProfileCatalogTransport $catalog=null,private ?AsusImportAddonCatalogTransport $addons=null)
    {$this->tx=$tx??new AsusImportTransaction();$this->dns??=new AsusSmartDnsStore();}
    public static function validate(array $post): void
    {
        $cmd=$post['cmd']??null;if(!is_string($cmd)||!isset(self::FIELDS[$cmd]))throw new RuntimeException('invalid_request');$keys=array_keys($post);sort($keys);$want=array_merge(['cmd','csrf_token'],self::FIELDS[$cmd]);sort($want);if($keys!==$want)throw new RuntimeException('invalid_request');
        foreach($post as $key=>$value)if(!is_string($value)||strlen($value)>($key==='recipe'?8192:($key==='domains'?4096:($key==='text'?65536:(in_array($key,['documents','selection'],true)?8388608:512)))))throw new RuntimeException('invalid_request');
        foreach(['config_sha256','resources_sha256']as $key)if(isset($post[$key])&&!preg_match('/^[a-f0-9]{64}$/D',$post[$key]))throw new RuntimeException('invalid_request');
        foreach(['id','request_id']as $k)if(isset($post[$k])&&!preg_match('/^[a-f0-9]{32}$/D',$post[$k]))throw new RuntimeException('invalid_request');
    }
    private static function decoded(string $raw,bool $list): array
    {
        $v=AsusSupportSchema::decode($raw,8388608,'invalid_import');if($list?!is_array($v):!is_object($v))throw new RuntimeException('invalid_import');if(!$list&&property_exists($v,'addons')&&!is_array($v->addons))throw new RuntimeException('invalid_import_selection');return AsusSupportSchema::toArray($v);
    }
    private function catalogScope(array $documents,array $selection): ?array
    {
        $option=AsusImportTorrentSites::requested($selection);if($option===null)return null;
        if(count($documents)!==1||!is_string($documents[0])||!hash_equals($option['sha256'],hash('sha256',$documents[0])))throw new RuntimeException('invalid_torrent_sites_source');
        $source=$this->catalog??new AsusProfileCatalogTransport();
        foreach([true,false]as $packaged){
            try{$index=$source->catalog($packaged);}catch(Throwable $e){continue;}
            foreach($index['profiles']as $entry)if($entry['id']===$option['catalog_id']&&$entry['category']==='global'&&
                hash_equals($entry['sha256'],$option['sha256'])&&$entry['size']===strlen($documents[0])&&$entry['min_build']<=$source->build())return $entry;
        }
        throw new RuntimeException('invalid_torrent_sites_source');
    }
    /** A local resource bundle or a partial import must not rename the active strategy.
     * The browser never supplies a trusted title. Only match the signed package
     * index or the exact two generated offline documents after proof validation. */
    private function packagedStrategy(array $documents,array $selection): ?array
    {
        if (!$selection['blocks'] || !in_array(count($documents),[1,2],true)) return null;
        try {
            $doc=$this->tx->inspect($documents);
            $selected=array_column(array_merge($selection['blocks'],$selection['shared']),'value','key');
            $ports=array_column($selection['ports'],'value','key');
            $expected=$doc['values'];
            $defaults=$doc['ports'];
            ksort($expected);ksort($selected);ksort($ports);ksort($defaults);
            if ($selected!==$expected || $defaults!==$ports) return null;
            $files=array_column($selection['files'],'id');
            $required=array_column($doc['resources'],'id');
            sort($files);sort($required);
            if ($files!==$required) return null;
            foreach ($selection['files'] as $file) if (array_key_exists('text',$file)) return null;
            if (count($documents)===1) {
                $source=$this->catalog??new AsusProfileCatalogTransport();
                $digest=hash('sha256',$documents[0]);
                foreach ($source->catalog(true)['profiles'] as $entry) {
                    if ($entry['min_build']<=$source->build() && $entry['size']===strlen($documents[0]) &&
                        hash_equals($entry['sha256'],$digest)) return ['title'=>$entry['title'],'ref'=>['source'=>'package','id'=>$entry['id']]];
                }
                return null;
            }
            $name=$doc['context']['purpose']??'';
            if ($name==='') return null;
            require_once __DIR__.'/zapret2-pack.php';
            foreach (AsusZapret2Pack::catalog()['entries'] as $entry) {
                if ($entry['group']!=='presets' || !str_starts_with($entry['title'],$name) ||
                    !empty($entry['unavailable']) || !empty($entry['resident'])) continue;
                if (($entry['collection']??null)==='zemidala' &&
                    !is_file(__DIR__.'/zapret2-pack/zemidala-offline.json')) continue;
                if (AsusZapret2Pack::documents($entry['id'],$this->catalog)===$documents) return ['title'=>$entry['title'],'ref'=>['source'=>'library','id'=>$entry['id']]];
            }
        } catch (Throwable) {
            // Optional display data cannot turn a verified import into a failed update.
        }
        return null;
    }
    private function addonSources(array $selection): array
    {
        $picks=AsusImportAddons::requested($selection);if(!$picks)return [];
        return ($this->addons??new AsusImportAddonCatalogTransport())->resolve($picks);
    }
    private function mutation(callable $fn,bool $includesDns=true): array
    {
        try {
            $lease=$this->lease!==null?($this->lease)():(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        } catch (RuntimeException $error) {
            if ($error->getMessage()==='busy') throw new RuntimeException('import_update');
            throw $error;
        }
        try {
            return $this->tx->writer(function() use ($fn,$includesDns) {
                // A strategy-only import never writes a DNS draft. Keep the
                // guard when recovery may need to finish a previous DNS job.
                if ($includesDns || $this->tx->journalMayWriteDns()) {
                    try {
                        $state=$this->dns->status()['state'];
                    } catch (RuntimeException $error) {
                        if ($error->getMessage()==='busy') throw new RuntimeException('import_dns_lock');
                        throw $error;
                    }
                    $reason=match ($state) {
                        'validating' => 'import_dns_check',
                        'applying' => 'import_dns_apply',
                        'awaiting_confirmation' => 'import_dns_confirm',
                        'rolling_back' => 'import_dns_rollback',
                        'conflict' => 'import_dns_conflict',
                        default => null,
                    };
                    if ($reason!==null) throw new RuntimeException($reason);
                }
                $this->tx->recover();
                return $fn();
            },true);
        } finally {
            if (is_resource($lease)) { flock($lease,LOCK_UN); fclose($lease); }
        }
    }
    /** Internal path for documents sealed by the local picker. */
    public function applyMeasured(array $documents,string $id,callable $before,callable $activate): array
    {
        return $this->mutation(function()use($documents,$id,$before,$activate){
            $before();
            $document=$this->tx->inspect($documents);
            if(!$document['values']||$document['dns_sources']||$document['ignored'])
                throw new RuntimeException('invalid_import');
            $pick=static function(array $values,array $allowed):array{
                $result=[];
                foreach(array_intersect_key($values,array_flip($allowed)) as $key=>$value)
                    $result[]=['key'=>$key,'value'=>$value];
                return $result;
            };
            $selection=[
                'blocks'=>$pick($document['values'],AsusImportConfig::BLOCKS),
                'shared'=>$pick($document['values'],AsusImportConfig::SHARED),
                'ports'=>$pick($document['ports'],AsusImportConfig::PORTS),
                'files'=>array_map(static fn($f)=>['id'=>$f['id']],$document['resources']),
                'dns'=>[],'allow_shared_impact'=>true,'allow_incomplete'=>false,'trusted_lua'=>true,
            ];
            $plan=$this->tx->prepare($documents,$selection);
            // A sealed local run has already used these exact Lua bytes.
            // Resolve this one warning without accepting any missing file or other warning.
            if($plan['problems']===[['code'=>'incomplete_analysis']]&&
                $plan['warnings']===[['source'=>'lua','kind'=>'lua_dependencies_unchecked']]){
                $selection['allow_incomplete']=true;
                $confirmed=$this->tx->prepare($documents,$selection);
                if($confirmed['warnings']===$plan['warnings'])$plan=$confirmed;
            }
            if(!$plan['ready'])throw new RuntimeException('profile_import_incomplete');
            $digest=$document['input_sha256'];
            if($this->tx->receipt($id,$digest)!==null)throw new RuntimeException('stale_state');
            $receipt=$this->tx->apply($plan,$id,$digest);
            try{$activate(true);}
            catch(Throwable $error){
                if($error->getMessage()==='recovery_required')throw $error;
                try{
                    if($this->tx->undo($id)['state']!=='undone')throw new RuntimeException('source_changed');
                    $activate(false);
                }catch(Throwable $recovery){throw new RuntimeException('recovery_required',0,$recovery);}
                throw $error;
            }
            return $receipt;
        });
    }
    public function handle(array $post,string $key,int $now): array
    {
        self::validate($post);$cmd=$post['cmd'];
        if($cmd==='importlocalpack'||$cmd==='importlocalentry'){
            require_once __DIR__.'/zapret2-pack.php';
            if($cmd==='importlocalpack')return AsusZapret2Pack::catalog();
            if(!preg_match('/^[a-f0-9]{24}$/D',$post['entry']))throw new RuntimeException('invalid_request');
            return ['documents'=>AsusZapret2Pack::documents($post['entry'],$this->catalog)];
        }
        if($cmd==='importsupplementstate')return $this->tx->supplementState();
        if($cmd==='importsupplementpreview')return $this->tx->supplementPreview(self::decoded($post['recipe'],false),self::decoded($post['domains'],true),
            ['config_sha256'=>$post['config_sha256'],'resources_sha256'=>$post['resources_sha256']]);
        if($cmd==='importaddoncatalog'){$source=$this->addons??new AsusImportAddonCatalogTransport();return $source->catalog()+['build'=>$source->build()];}
        if($cmd==='importconvert')return ['document'=>AsusImportKeenetic::convert($post['text'])];
        if($cmd==='importstatus'){$s=$this->tx->status();$s['undo_proof']=$s['can_undo']?AsusImportProof::issue('undo',$this->tx->undoDigest(),hash('sha256',$s['id']),$key,$now):null;return $s;}
        if($cmd==='importundo'){
            $digest=AsusImportProof::verify($post['proof'],'undo',hash('sha256',$post['id']),$key,$now);if($digest===null)throw new RuntimeException('invalid_proof');
            return $this->mutation(function()use($post,$digest){$s=$this->tx->status();if($s['state']==='undone'&&$s['id']===$post['id'])return $s;if(!hash_equals($this->tx->undoDigest(),$digest))throw new RuntimeException('stale_preview');return $this->tx->undo($post['id']);});
        }
        $documents=self::decoded($post['documents'],true);if($cmd==='importinspect')return $this->tx->inspect($documents);
        $selection=self::decoded($post['selection'],false);$payload=hash('sha256',json_encode([$documents,$selection],JSON_THROW_ON_ERROR));
        if($cmd==='importprepare'){$p=$this->tx->prepare($documents,$selection,$this->catalogScope($documents,$selection),$this->addonSources($selection));$p['proof']=$p['ready']?AsusImportProof::issue('apply',$p['digest'],$payload,$key,$now):null;return $p;}
        $digest=AsusImportProof::verify($post['proof'],'apply',$payload,$key,$now);if($digest===null)throw new RuntimeException('invalid_proof');
        return $this->mutation(function()use($post,$documents,$selection,$payload,$digest){
            $old=$this->tx->receipt($post['request_id'],$payload);if($old!==null)return $old;
            $p=$this->tx->prepare($documents,$selection,$this->catalogScope($documents,$selection),$this->addonSources($selection));if(!hash_equals($p['digest'],$digest))throw new RuntimeException('stale_preview');
            $strategy=$this->packagedStrategy($documents,$selection);
            $p['strategy_title']=$strategy['title']??null;
            $p['strategy_ref']=$strategy['ref']??null;
            return $this->tx->apply($p,$post['request_id'],$payload);
        },($selection['dns']??null)!==[]);
    }
    public static function error(Throwable $e): string
    {
        $codes=['import_dns_check','import_dns_apply','import_dns_confirm','import_dns_rollback','import_dns_conflict','import_update','import_dns_lock','unsupported_keenetic_strategy','invalid_request','invalid_proof','invalid_import','invalid_import_selection','invalid_import_ports','unsupported_import_version','unsupported_import_config','unsupported_import_argument','duplicate_import_category','no_importable_data','import_limit','import_not_ready','invalid_strategy','unsafe_strategy','unsupported_config','strategy_unavailable','invalid_share','unsupported_report','source_changed','invalid_state','output_limit','insufficient_space','invalid_resource','invalid_dns_resource','private_dns_url','file_too_large','resource_unavailable','busy','request_conflict','stale_preview','stale_state','stale_draft','restore_required','storage_unavailable'];
        $codes=array_merge($codes,['incompatible_lua','port_not_intercepted','supplement_incompatible','supplement_dependencies_incomplete','resource_inventory_incomplete','invalid_torrent_sites_source','invalid_addon_source','addon_scope_incompatible','catalog_invalid','catalog_signature','catalog_unavailable','catalog_runtime','catalog_dns','catalog_tls','catalog_connect','catalog_http','catalog_timeout','catalog_limit','catalog_changed','catalog_version']);return in_array($e->getMessage(),$codes,true)?$e->getMessage():'invalid_import';
    }
}

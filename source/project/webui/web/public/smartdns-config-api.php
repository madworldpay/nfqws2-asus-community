<?php
require_once __DIR__.'/smartdns-profile.php';
require_once __DIR__.'/smartdns-config-jobs.php';
require_once __DIR__.'/router-checkup.php';
require_once __DIR__.'/smartdns-lifecycle.php';
require_once __DIR__.'/router-wan.php';
require_once __DIR__.'/import-transaction.php';

/** Local adapter for a verified native guardian that supports hot profile edits. */
interface AsusSmartDnsLiveApi
{
    public function activeBase(): ?string;
    public function validateDraft(string $id,string $profileHash,string $activeHash): array;
    public function preview(string $previewId,string $activeHash): array;
    public function apply(string $id,string $previewId,string $profileHash,string $baselineHash,string $activeHash): array;
}

interface AsusSmartDnsRetryableLiveApi extends AsusSmartDnsLiveApi
{
    public function retryableRequest(): ?string;
    public function retry(string $id): array;
}

/** Closed request grammar. Session/CSRF/same-origin checks stay in index.php. */
final class AsusSmartDnsConfigApi
{
    private const INPUTS=[
        'routercheckup'=>[], 'wanaddresses'=>[], 'smartdnsconfigstatus'=>[], 'smartdnsipv6status'=>[],
        'smartdnsdraft'=>['profile'], 'smartdnslayout'=>['layout'],
        'smartdnslinkstatus'=>[], 'smartdnslinksave'=>['group_id','profile_hash'],
        'smartdnscachewarmup'=>['active_profile_hash','runtime_request_id','domains'],
        'smartdnskeeneticstart'=>['profile_hash'], 'smartdnskeeneticstop'=>[],
        'smartdnsvalidate'=>['request_id','profile_hash'],
        'smartdnspreview'=>['preview_id'],
        'smartdnsapply'=>['request_id','preview_id','profile_hash','baseline_hash'],
        'smartdnslivevalidate'=>['request_id','profile_hash','active_profile_hash'],
        'smartdnslivepreview'=>['preview_id','active_profile_hash'],
        'smartdnsliveapply'=>['request_id','preview_id','profile_hash','baseline_hash','active_profile_hash'],
        'smartdnsliveretry'=>['request_id'],
        'smartdnsconfirm'=>['request_id'], 'smartdnsrollback'=>['request_id'],
        'smartdnsrepairhook'=>[],
    ];
    public static function profile(string $raw): array
    {
        if (strlen($raw)>65536) throw new RuntimeException('invalid_request');
        try {$profile=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}
        catch (Throwable $e) {throw new RuntimeException('invalid_request');}
        if (!is_array($profile) || array_is_list($profile)) throw new RuntimeException('invalid_request');
        return AsusSmartDnsProfile::normalize($profile);
    }
    public static function layout(string $raw): array
    {
        if (strlen($raw)>AsusSmartDnsStore::LAYOUT_LIMIT) throw new RuntimeException('invalid_request');
        try {$decoded=json_decode($raw,false,8,JSON_THROW_ON_ERROR);}
        catch (Throwable $e) {throw new RuntimeException('invalid_request');}
        if (!$decoded instanceof stdClass || !is_array($decoded->groups??null)) throw new RuntimeException('invalid_request');
        $layout=get_object_vars($decoded);$layout['groups']=[];
        foreach ($decoded->groups as $group) {
            if (!$group instanceof stdClass || !is_array($group->upstreams??null)) throw new RuntimeException('invalid_request');
            $layout['groups'][]=get_object_vars($group);
        }
        return AsusSmartDnsStore::normalizeLayout($layout);
    }
    private static function warmupNames(string $raw): array
    {
        if (strlen($raw)>8192) throw new RuntimeException('invalid_request');
        try {$names=json_decode($raw,false,4,JSON_THROW_ON_ERROR);}
        catch (JsonException $error) {throw new RuntimeException('invalid_request');}
        if (!is_array($names)) throw new RuntimeException('invalid_request');
        return AsusSmartDnsProfile::warmupDomains($names);
    }
    public static function validate(array $post): void
    {
        $cmd=$post['cmd']??null;
        if (!is_string($cmd) || !array_key_exists($cmd,self::INPUTS)) throw new RuntimeException('invalid_request');
        $expected=array_merge(['cmd','csrf_token'],self::INPUTS[$cmd]);$keys=array_keys($post);sort($expected);sort($keys);
        if ($keys!==$expected) throw new RuntimeException('invalid_request');
        foreach ($post as $value) if (!is_string($value)) throw new RuntimeException('invalid_request');
        if (strlen($post['csrf_token'])>1024) throw new RuntimeException('invalid_request');
        foreach (['request_id','preview_id','runtime_request_id'] as $key) if (isset($post[$key]) && !preg_match('/^[a-f0-9]{32}$/D',$post[$key])) throw new RuntimeException('invalid_request');
        foreach (['profile_hash','baseline_hash','active_profile_hash'] as $key) if (isset($post[$key]) && !preg_match('/^[a-f0-9]{64}$/D',$post[$key])) throw new RuntimeException('invalid_request');
        if ($cmd==='smartdnslinksave' && $post['group_id']!=='' &&
            !preg_match('/^[a-f0-9]{32}$/D',$post['group_id'])) throw new RuntimeException('invalid_request');
        if ($cmd==='smartdnsdraft') self::profile($post['profile']);
        if ($cmd==='smartdnslayout') self::layout($post['layout']);
        if ($cmd==='smartdnscachewarmup') self::warmupNames($post['domains']);
    }
    /** Current generated router/DHCP configuration, separate from an edited profile.
     * Native paths come only from the verified primary instance; no DNS queries.
     */
    private static function dnsContext(AsusReportIO $io,?array $managedState=null,?AsusDpiDnsFiles $managedFiles=null): array
    {
        $out=['state'=>'unknown','default_servers'=>[],'conditional_servers'=>[],'dhcp_dns'=>[],
            'client_overrides_observed'=>false,'connectivity_tested'=>false];
        $unknown=$out;$native=NfqwsPlatform::native();
        if ($native) {
            require_once __DIR__.'/dpi-dns-context.php';
            require_once __DIR__.'/openwrt-smartdns-resolver.php';
            try {
                $resolver=new NfqwsOpenWrtDnsmasqResolver();$primary=$resolver->primary();
                $identity=AsusDpiRuntime::identity($primary['pid']);
                if ($identity===null) return $unknown;
                $files=new AsusDpiDnsFiles();
                $read=['state'=>'available','value'=>$files->read($primary['config'])];
            } catch (Throwable $e) {return $unknown;}
        } else $read=$io->read('dnsmasq_config',262144);
        if ($read['state']!=='available') return $out;
        $out['state']='available';$sources=[];$noResolve=(bool)preg_match('/^\s*no-resolv\s*(?:#.*)?$/m',$read['value']);
        $known=$native?['/tmp/resolv.conf.d/resolv.conf.auto'=>'/tmp/resolv.conf.d/resolv.conf.auto','/etc/resolv.conf'=>'/etc/resolv.conf']:
            ['/tmp/resolv.dnsmasq'=>'dns_forwarders','/tmp/resolv.conf'=>'dns_resolv'];
        foreach (explode("\n",$read['value']) as $line) {
            $line=trim($line);if ($line==='' || str_starts_with($line,'#')) continue;
            if (preg_match('/^server\s*=\s*([^\s]{1,512})$/D',$line,$m)) {
                $key=str_starts_with($m[1],'/')?'conditional_servers':'default_servers';
                if (count($out[$key])<32) $out[$key][]=$m[1];else $out['state']='partial';
            } elseif (preg_match('/^(servers-file|resolv-file)\s*=\s*(.+)$/D',$line,$m)) {
                if (!$native && $m[1]==='servers-file' && $m[2]===AsusSmartDnsHook::LIVE_SERVERS_FILE &&
                    ($managedState['schema']??null)==='2' &&
                    in_array($managedState['phase']??null,['confirmed','awaiting_confirmation'],true) &&
                    in_array($managedState['runtime_port']??null,['6054','6055'],true) &&
                    is_string($managedState['runtime_pointer']??null)) {
                    try {
                        require_once __DIR__.'/dpi-dns-context.php';
                        $managedFiles??=new AsusDpiDnsFiles();
                        $pointer=$managedFiles->asusLivePointer($managedState['runtime_port'],$managedState['runtime_pointer']);
                        if (!AsusSmartDnsHook::isForwarded($read['value'],$pointer)) throw new RuntimeException('dns_context_unknown');
                        $managedFiles->verify();
                        if (count($out['default_servers'])<32) $out['default_servers'][]='127.0.0.1#'.$managedState['runtime_port'];
                        else $out['state']='partial';
                    } catch (Throwable $e) {$out['state']='partial';}
                    continue;
                }
                if (!isset($known[$m[2]])) {$out['state']='partial';continue;}
                $sources[$m[1].':'.$known[$m[2]]]=[$m[1],$known[$m[2]]];
            } elseif (preg_match('/^(conf-file|conf-dir|conf-script|rev-server)\s*(?:=|$)/',$line,$m)) {
                $out['state']='partial';
                // Report only the same directive names rejected by the ASUS
                // forwarding guard. Never follow, evaluate or echo arguments.
                if (NfqwsPlatform::current()==='asus-entware' && in_array($m[1],['conf-dir','conf-script'],true)
                    && !in_array($m[1],$out['blocked_includes']??[],true)) $out['blocked_includes'][]=$m[1];
            }
            elseif (preg_match('/^dhcp-option(?:-force)?\s*=\s*(.+)$/D',$line,$m)) {
                $parts=array_map('trim',explode(',',$m[1]));
                foreach ($parts as $i=>$part) if (in_array($part,['6','option:dns-server'],true)) {
                    $servers=array_slice($parts,$i+1);$valid=$servers!==[];
                    foreach ($servers as $ip) if (@inet_pton($ip)===false) $valid=false;
                    if ($valid && count($out['dhcp_dns'])<32) $out['dhcp_dns'][]=['scope'=>implode(',',array_slice($parts,0,$i)),'servers'=>$servers];
                    else $out['state']='partial';break;
                }
            }
        }
        foreach ($sources as [$kind,$source]) {
            if ($kind==='resolv-file' && $noResolve) continue;
            if ($native) {
                try {$read=['state'=>'available','value'=>$files->read($source,true)];}
                catch (Throwable $e) {$out['state']='partial';continue;}
            } else $read=$io->read($source,262144);
            if ($read['state']!=='available') {$out['state']='partial';continue;}
            foreach (explode("\n",$read['value']) as $line) {
                $line=trim($line);if ($line==='' || str_starts_with($line,'#')) continue;
                $pattern=$kind==='servers-file'?'/^server\s*=\s*([^\s]{1,512})$/D':'/^nameserver\s+([^\s#]{1,512})(?:\s+#.*)?$/D';
                if (!preg_match($pattern,$line,$m)) {if (!preg_match('/^(search|domain|options)\s+/',$line)) $out['state']='partial';continue;}
                $key=$kind==='servers-file'&&str_starts_with($m[1],'/')?'conditional_servers':'default_servers';
                if (count($out[$key])<32) $out[$key][]=$m[1];else $out['state']='partial';
            }
        }
        foreach (['default_servers','conditional_servers'] as $key) $out[$key]=array_values(array_unique($out[$key]));
        if ($out['default_servers']===[]) $out['state']='partial';
        if ($native) {
            try {
                $files->verify();
                if ($resolver->primary()!==$primary || AsusDpiRuntime::identity($primary['pid'])!==$identity) return $unknown;
            } catch (Throwable $e) {return $unknown;}
        }
        return $out;
    }
    private static function supportsIpv6Status(): bool
    {
        return function_exists('proc_open');
    }

    /** Dependencies are trusted local adapters; none can be selected by HTTP. */
    public static function dispatch(array $post,array $deps=[]): array
    {
        self::validate($post);$cmd=$post['cmd'];
        $keenetic=NfqwsPlatform::current()==='keenetic-entware';
        $live=NfqwsPlatform::native()?null:($deps['live']??null);
        if (str_starts_with($cmd,'smartdnslive') && ($keenetic || NfqwsPlatform::native())) {
            throw new RuntimeException('unsupported_runtime');
        }
        if (!$keenetic && str_starts_with($cmd,'smartdnskeenetic')) throw new RuntimeException('unsupported_runtime');
        if ($cmd==='smartdnscachewarmup' && NfqwsPlatform::current()!=='asus-entware') {
            throw new RuntimeException('unsupported_runtime');
        }
        if(NfqwsPlatform::native()&&in_array($cmd,['wanaddresses','routercheckup'],true)){
            require_once __DIR__.'/openwrt-web.php';return $cmd==='wanaddresses'?NfqwsOpenWrtWeb::wan():NfqwsOpenWrtWeb::checkup();
        }
        if ($cmd==='wanaddresses') return (new AsusRouterWan($deps['wan_io']??new AsusReportIO()))->collect();
        if ($cmd==='smartdnsipv6status') {
            if (!self::supportsIpv6Status()) {
                throw new RuntimeException('unsupported_runtime');
            }
            require_once __DIR__.'/smartdns-ipv6-status.php';
            $io=$deps['ipv6_io']??(NfqwsPlatform::native()?new AsusReportIO(['opt'=>'/']):new AsusReportIO());
            return (new NfqwsSmartDnsIpv6Status($io))->read();
        }
        $store=$deps['store']??new AsusSmartDnsStore();
        if ($keenetic) {
            require_once __DIR__.'/keenetic-smartdns.php';
            return NfqwsKeeneticSmartDns::dispatch($post,$store);
        }
        $installer=new AsusSmartDnsInstaller();
        $backend=$deps['backend']??AsusSmartDnsNativeBackend::create($store,$installer);
        if (in_array($cmd,['smartdnslinkstatus','smartdnslinksave'],true)) {
            require_once __DIR__.'/smartdns-link-runtime.php';
            if (!NfqwsSmartDnsLinkRuntime::supported()) {
                throw new RuntimeException('unsupported_runtime');
            }
            $link=new NfqwsSmartDnsLinkRuntime($store,$backend);
            if ($cmd==='smartdnslinkstatus') return $link->state();
            require_once __DIR__.'/update-guard.php';
            $lease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
            try {
                $link->select($post['group_id']===''?null:$post['group_id'],$post['profile_hash']);
                return $link->state();
            } finally {flock($lease,LOCK_UN);fclose($lease);}
        }
        $jobs=new AsusSmartDnsConfigJobs($store,$backend,$deps['jobs_deps']??[]);
        if ($live===null && $backend instanceof AsusSmartDnsNativeBackend && AsusSmartDnsNativeBackend::pilotEnabled()) {
            require_once AsusDpiStore::optPath('/lib/nfqws2-asus/smartdns').'/live-api.php';
            $live=new AsusSmartDnsManagedLiveApi($store,$jobs,new AsusSmartDnsLiveStage($store),
                new AsusSmartDnsLiveRequest(),$installer,fn()=>$backend->state(),
                fn()=>$backend->healthy() && $backend->forwarding()==='managed',fn()=>$backend->liveBusy());
        }
        if (str_starts_with($cmd,'smartdnslive') && !$live instanceof AsusSmartDnsLiveApi) {
            throw new RuntimeException('unsupported_runtime');
        }
        if ($cmd==='smartdnsconfigstatus') {
            $status=$jobs->status();$intent=$store->intent();
            $routing='inactive';$resume=null;
            if (in_array($status['state'],['confirmed','awaiting_confirmation'],true)) {
                $routing=isset($deps['routing'])?($deps['routing'])():$backend->forwarding();
                if (!in_array($routing,['managed','external','unknown'],true)) $routing='unknown';
            }
            if ($intent!==null) {
                if ($status['state']==='confirmed' && $routing!=='managed') $resume=$routing==='external'?'routing_lost':'routing_unknown';
                elseif (!in_array($status['state'],['confirmed','validating','applying','awaiting_confirmation','rolling_back'],true)) $resume='resume_required';
            }
            $managedState=null;
            if ($routing==='managed' && $backend instanceof AsusSmartDnsNativeBackend) {
                try {$managedState=$backend->state();}catch (Throwable $error) {}
            }
            $view=['status'=>$status,'draft'=>AsusImportTransaction::readPortableDraft($store),'active_profile'=>$store->portableActive(),'confirmed_profile'=>$intent['profile']??null,
                'routing'=>$routing,'resume_code'=>$resume,'dns'=>self::dnsContext($deps['dns_io']??new AsusReportIO(),$managedState)];
            if ($live instanceof AsusSmartDnsManagedLiveApi) $view['warmup_supported']=true;
            if (self::supportsIpv6Status()) $view['ipv6_status_supported']=true;
            require_once __DIR__.'/smartdns-link-runtime.php';
            if (NfqwsSmartDnsLinkRuntime::supported()) $view['smartdns_link_supported']=true;
            if ($status['state']==='preview_ready' && ($ticket=$jobs->preparedRollbackId())!==null)
                $view['prepared_rollback_id']=$ticket;
            // An unreadable layout must not hide the status of the DNS service.
            try {$view['layout']=$store->layout();}catch (RuntimeException $e) {}
            if ($live instanceof AsusSmartDnsLiveApi) {
                try {
                    $view['live_operation']=$jobs->liveStatus();
                    if ($live instanceof AsusSmartDnsManagedLiveApi) {
                        $capability=$live->activeCapability();$base=$capability['active_profile_hash']??null;
                    } else {
                        $base=$live->activeBase();$capability=['schema_version'=>1,'active_profile_hash'=>$base];
                    }
                    if ($routing==='managed' && $status['state']==='confirmed' && $resume===null
                        && $base!==null && $base===$status['active_profile_hash']) {
                        $view['live_capability']=$capability;
                        if ($live instanceof AsusSmartDnsRetryableLiveApi &&
                            ($view['live_operation']['state']??null)==='applying') {
                            $retry=$live->retryableRequest();
                            if ($retry!==null && $retry===$view['live_operation']['request_id']) {
                                $view['live_retryable_request_id']=$retry;
                            }
                        }
                    }
                } catch (RuntimeException $error) {}
            }
            return $view;
        }
        if ($cmd==='smartdnspreview') return $store->preview($post['preview_id']);
        if ($cmd==='smartdnslivepreview') return $live->preview($post['preview_id'],$post['active_profile_hash']);
        if ($cmd==='routercheckup') {
            // A second foreign SmartDNS must not be hidden by our own process.
            $managed=false;
            if ($backend->healthy()) {
                try {$managed=!in_array('external_smartdns',$backend->baseline()['conflicts'],true);}catch (Throwable $e) {}
            }
            return (new AsusRouterCheckup(new AsusReportIO(),['managed_identity'=>fn()=>$managed]))->collect();
        }
        $lease=isset($deps['lease'])?($deps['lease'])():(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        try {
          if ($cmd==='smartdnslayout') return ['layout'=>$store->saveLayout(self::layout($post['layout']))];
          $writer=$deps['writer']??function($fn){$tx=new AsusImportTransaction();return $tx->writer(function()use($tx,$fn){$tx->recover();return $fn();});};
          return $writer(function()use($jobs,$cmd,$store,$post,$backend,$live){
            if ($cmd!=='smartdnsdraft') {
                require_once __DIR__.'/smartdns-engine-transition-runtime.php';
                if (AsusSmartDnsEngineTransitionRuntime::pending()) throw new RuntimeException('busy');
            }
            if ($backend instanceof AsusSmartDnsNativeBackend &&
                in_array($cmd,['smartdnsvalidate','smartdnsapply','smartdnsconfirm','smartdnsrollback','smartdnsrepairhook'],true)) {
                if (in_array($cmd,['smartdnsvalidate','smartdnsapply'],true) &&
                    $backend->needsRestoreBeforeNewConfiguration($post['request_id'])) throw new RuntimeException('restore_required');
                $restoreRequestId=$cmd==='smartdnsrollback'?$post['request_id']:null;
                if ($backend->liveBusy($restoreRequestId)) throw new RuntimeException('busy');
            }
            $jobs->reconcile();
            if ($cmd==='smartdnsrepairhook') {
                if (!$backend instanceof AsusSmartDnsNativeBackend) throw new RuntimeException('hook_permissions');
                return $backend->repairHookPermissions();
            }
            if ($cmd==='smartdnsdraft') return ['profile_hash'=>$store->saveDraft(self::profile($post['profile']))];
            if ($cmd==='smartdnscachewarmup') {
                if (!$live instanceof AsusSmartDnsManagedLiveApi) throw new RuntimeException('unsupported_runtime');
                $capability=$live->activeCapability();
                $hash=$post['active_profile_hash'];
                if (($capability['active_profile_hash']??null)!==$hash ||
                    ($capability['runtime_request_id']??null)!==$post['runtime_request_id']) {
                    throw new RuntimeException('stale_state');
                }
                $operation=$jobs->liveStatus();
                if (in_array($operation['state']??null,['validating','applying','conflict'],true)) {
                    throw new RuntimeException('busy');
                }
                $names=self::warmupNames($post['domains']);
                $store->saveApprovedWarmup($hash,$names);
                return ['profile_hash'=>$hash,'domains'=>$names];
            }
            if ($cmd==='smartdnsvalidate') return $jobs->start($post['request_id'],$post['profile_hash']);
            if ($cmd==='smartdnslivevalidate') return $live->validateDraft($post['request_id'],$post['profile_hash'],$post['active_profile_hash']);
            if ($cmd==='smartdnsliveapply') return $live->apply($post['request_id'],$post['preview_id'],$post['profile_hash'],
                $post['baseline_hash'],$post['active_profile_hash']);
            if ($cmd==='smartdnsliveretry') {
                if (!$live instanceof AsusSmartDnsRetryableLiveApi) throw new RuntimeException('unsupported_runtime');
                return $live->retry($post['request_id']);
            }
            if ($cmd==='smartdnsapply') $jobs->awaitValidationRelease($post['preview_id']);
            if ($cmd==='smartdnsrollback' && $backend instanceof AsusSmartDnsNativeBackend &&
                ($store->transaction()['state']??null)==='preview_ready') {
                $backend->finishPreparation($post['request_id']);
                return $store->status();
            }
            $connection=new AsusSmartDnsConnection($store,$backend->dependencies());
            $result=match ($cmd) {
                'smartdnsapply'=>$connection->apply($post['request_id'],$post['preview_id'],$post['profile_hash'],$post['baseline_hash']),
                'smartdnsconfirm'=>$connection->confirm($post['request_id']),
                'smartdnsrollback'=>$connection->rollback($post['request_id']),
            };
            if ($cmd==='smartdnsconfirm' && $result['state']==='confirmed') (new AsusSmartDnsLifecycle($store,$backend))->remember();
            if ($cmd==='smartdnsrollback' && $result['state']==='rolled_back') $store->saveIntent(null);
            return $result;
          });
        } finally {if (is_resource($lease)) {flock($lease,LOCK_UN);fclose($lease);}}
    }
    public static function error(Throwable $e): array
    {
        if ($e instanceof AsusSmartDnsProfileError) return ['error'=>'invalid_profile','field'=>$e->field];
        $codes=['busy','invalid_request','invalid_state','invalid_configuration','invalid_profile','consent_required','request_conflict',
            'invalid_link_group','unsupported_link_strategy','not_installed','unsupported_runtime','unsupported_binary','unsupported_abi','insufficient_memory','insufficient_space','invalid_clock',
            'stale_draft','stale_preview','stale_baseline','stale_state','restore_required','baseline_unavailable','guard_unavailable','recovery_unavailable',
            'native_fallback_unavailable','primary_dns_unverified','existing_dns_rules','hook_permissions','hook_conflict','dns_restart_failed','dns_validation_failed',
            'runtime_stop_failed','port_busy','timed_out','interrupted','output_limit','validation_failed','connection_failed','storage_unavailable','launch_failed'];
        return ['error'=>in_array($e->getMessage(),$codes,true)?$e->getMessage():'internal_error'];
    }
}

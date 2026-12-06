<?php
require_once __DIR__.'/smartdns-candidate.php';
require_once __DIR__.'/smartdns-probe.php';
require_once __DIR__.'/smartdns-baseline.php';

/** Background validation only. Never installs a hook or switches system DNS. */
final class AsusSmartDnsValidationJob
{
    public function __construct(private AsusSmartDnsStore $store,private ?AsusSmartDnsInstaller $installer=null,private array $deps=[])
    { $this->installer??=new AsusSmartDnsInstaller(); }
    private function baseline(bool $live=false): array
    {
        if(($live || NfqwsPlatform::native())&&!isset($this->deps['baseline'])){require_once __DIR__.'/smartdns-native.php';return AsusSmartDnsNativeBackend::create($this->store,$this->installer)->baseline();}
        $value=isset($this->deps['baseline'])?($this->deps['baseline'])():(new AsusSmartDnsBaseline(new AsusReportIO(),$this->installer))->collect();
        if (!is_array($value) || !is_string($value['hash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$value['hash'])) throw new RuntimeException('baseline_unavailable');
        return $value;
    }
    public function work(string $id,bool $bootStandby=false): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('invalid_request');
        $job=$this->store->transaction();
        if (($job['request_id']??null)!==$id) throw new RuntimeException('stale_state');
        if (in_array($job['state'],['preview_ready','failed'],true)) return;
        if ($job['state']!=='validating' || ($job['boot']??null)!==trim(file_get_contents('/proc/sys/kernel/random/boot_id'))) throw new RuntimeException('stale_state');
        $candidate=new AsusSmartDnsCandidate($this->installer,$id);
        $this->authenticate($candidate);
        try {
            $profile=$this->store->candidate($job);
            if (!hash_equals($job['baseline_hash'],$this->baseline()['hash'])) throw new RuntimeException('stale_baseline');
            if ($bootStandby) $this->checkBootStandby($job);
            $preview=$this->probe($candidate,$profile,$id,false,($job['profile_source']??'draft')==='draft',$bootStandby);
            // An automatic WAN refresh, hook edit, or engine replacement while
            // testing invalidates the whole preview, even if DNS answers worked.
            if (!hash_equals($job['baseline_hash'],$preview['baseline_hash']) || !hash_equals($job['baseline_hash'],$this->baseline()['hash'])) throw new RuntimeException('stale_baseline');
            if ($bootStandby) $this->checkBootStandby($job);
            $this->store->savePreview($preview);
            $this->store->transition($id,['validating'],['state'=>'preview_ready','code'=>null,'preview_id'=>$preview['id'],'checks'=>$preview['checks']]);
        } catch (Throwable $error) {
            $code=self::validationCode($error);
            $checks=$error instanceof AsusSmartDnsValidationError?$error->checks:[];
            $this->store->transition($id,['validating'],['state'=>'failed','code'=>$code,'checks'=>$checks]);
        }
    }

    private function checkBootStandby(array $job): void
    {
        $view=$this->store->view();
        if (NfqwsPlatform::current()!=='asus-entware' || ($job['profile_source']??null)!=='confirmed' ||
            $view['job']!==$job || $view['active']!==null ||
            ($this->installer->installedArtifact()['sha256']??null)!==$job['engine_sha'])
            throw new RuntimeException('stale_preview');
        $this->store->candidate($job);
    }

    /** Validate under the existing native owner without replacing the active job. */
    public function workLive(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('invalid_request');
        $view=$this->store->view();$operation=$view['live_operation'];
        if (($operation['request_id']??null)!==$id) throw new RuntimeException('stale_state');
        $diagnostic=$operation['profile_hash']===$operation['active_profile_hash'];
        if (!$diagnostic && ($view['job']['state']??null)!=='confirmed') {
            throw new RuntimeException('stale_state');
        }
        if (in_array($operation['state'],['preview_ready','failed'],true)) return;
        if ($operation['state']!=='validating' || ($diagnostic?$this->store->pendingLiveValidation()!==$operation:
            ($view['active']['profile_hash']??null)!==$operation['active_profile_hash'])) {
            throw new RuntimeException('stale_state');
        }

        $candidate=new AsusSmartDnsCandidate($this->installer,$id);
        $this->authenticate($candidate);
        try {
            $profile=$this->store->liveCandidate($id,$diagnostic?$this->liveRuntime():null);
            $baseline=$this->baseline(true)['hash'];
            $preview=$this->probe($candidate,$profile,$id,true);
            if ($preview['baseline_hash']!==$baseline || $this->baseline(true)['hash']!==$baseline) {
                throw new RuntimeException('stale_baseline');
            }
            $this->store->saveLivePreview($id,$preview,$diagnostic?$this->liveRuntime():null);
        } catch (Throwable $error) {
            $code=self::validationCode($error);
            if ($diagnostic) $this->store->failLiveObservation($operation,$code);
            else $this->store->finishLive($id,'failed',$code);
        }
    }

    private function liveRuntime(): ?array
    {
        if (isset($this->deps['live_runtime'])) return ($this->deps['live_runtime'])();
        require_once __DIR__.'/smartdns-native.php';
        $backend=AsusSmartDnsNativeBackend::create($this->store,$this->installer);
        $state=$backend->state();
        if (($state['schema']??null)!=='2' || ($state['phase']??null)!=='confirmed' ||
            $backend->liveBusy() || !$backend->healthy() || $backend->forwarding()!=='managed' ||
            $backend->state()!==$state || $backend->liveBusy()) return null;
        return $state;
    }

    private function authenticate(AsusSmartDnsCandidate $candidate): void
    {
        if (!isset($this->deps['authenticate'])) {
            $candidate->authenticate();
        } elseif (($this->deps['authenticate'])()!==true) {
            throw new RuntimeException('guard_unavailable');
        }
    }

    private function probe(AsusSmartDnsCandidate $candidate,array $profile,string $id,bool $live=false,bool $observations=true,bool $bootStandby=false): array
    {
        $runner=$this->deps['candidate']??[$candidate,'run'];
        $dependencies=['candidate'=>$bootStandby?fn(array $request)=>$runner($request,true):$runner,'baseline'=>fn()=>$this->baseline($live)];
        if (isset($this->deps['bundle'])) $dependencies['bundle']=$this->deps['bundle'];
        return (new AsusSmartDnsProbe($this->installer,$dependencies))->validate($profile,$id,$observations);
    }

    private static function validationCode(Throwable $error): string
    {
        $known=['stale_draft','stale_state','stale_preview','stale_baseline','baseline_unavailable','guard_unavailable',
            'dns_validation_failed','invalid_configuration','port_busy','timed_out','interrupted','output_limit',
            'unsupported_binary','insufficient_space','insufficient_memory','storage_unavailable'];
        return in_array($error->getMessage(),$known,true) ? $error->getMessage() : 'validation_failed';
    }
}

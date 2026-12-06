<?php
require_once __DIR__.'/live-stage.php';
require_once __DIR__.'/live-request.php';

/** Local adapter; caller owns the panel mutation and configuration serialization. */
final class AsusSmartDnsManagedLiveApi implements AsusSmartDnsRetryableLiveApi
{
    public function __construct(
        private AsusSmartDnsStore $store,
        private AsusSmartDnsConfigJobs $jobs,
        private AsusSmartDnsLiveStage $stage,
        private AsusSmartDnsLiveRequest $requests,
        private AsusSmartDnsInstaller $installer,
        private Closure $observe,
        private Closure $ready,
        private ?Closure $nativeBusy = null,
    ) {}

    private function busy(): bool
    {
        return $this->nativeBusy!==null && ($this->nativeBusy)()!==false;
    }

    private function observation(): ?array
    {
        $native=($this->observe)();
        $boot=trim((string)@file_get_contents('/proc/sys/kernel/random/boot_id'));
        if (!is_array($native) || ($native['schema']??null)!=='2' || ($native['phase']??null)!=='confirmed' ||
            !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$boot) || ($native['boot_id']??null)!==$boot ||
            !in_array($native['runtime_port']??null,['6054','6055'],true)) return null;
        foreach (['request_id'=>32,'runtime_request_id'=>32,'profile_hash'=>64] as $name=>$width) {
            if (!is_string($native[$name]??null) || strlen($native[$name])!==$width ||
                !preg_match('/^[0-9a-f]+$/D',$native[$name])) return null;
        }
        return $native;
    }

    private function base(array $view,?array $native): ?string
    {
        $job=$view['job'];
        $active=$view['active'];
        if ($native===null || ($job['state']??null)!=='confirmed' || ($job['request_id']??null)!==$native['request_id'] ||
            ($job['runtime_request_id']??$job['request_id'])!==$native['runtime_request_id'] ||
            ($job['profile_hash']??null)!==$native['profile_hash'] || ($active['profile_hash']??null)!==$native['profile_hash'] ||
            ($this->ready)($native)!==true || ($this->observe)()!==$native) return null;
        return $native['profile_hash'];
    }

    public function activeBase(): ?string
    {
        return $this->activeCapability()['active_profile_hash']??null;
    }

    public function activeCapability(): ?array
    {
        try {
            if ($this->busy()) return null;
            $native=$this->observation();
            $base=$this->base($this->store->view(),$native);
            if ($base===null) return null;
            $capability=['schema_version'=>1,'active_profile_hash'=>$base];
            if (AsusSmartDnsStore::liveRuntimeKey($native)!==null) $capability['runtime_request_id']=$native['runtime_request_id'];
            return $capability;
        } catch (RuntimeException) { return null; }
    }

    public function validateDraft(string $id,string $profileHash,string $activeHash): array
    {
        if ($this->busy()) throw new RuntimeException('busy');
        $native=$this->observation();
        if ($this->base($this->store->view(),$native)!==$activeHash) throw new RuntimeException('stale_state');
        return $this->jobs->startLive($id,$profileHash,$activeHash,$profileHash===$activeHash?$native:null);
    }

    public function preview(string $previewId,string $activeHash): array
    {
        $view=$this->store->view();$native=$this->observation();
        if ($this->base($view,$native)!==$activeHash) throw new RuntimeException('stale_state');
        $diagnostic=($view['live_operation']['profile_hash']??null)===$activeHash;
        if ($diagnostic && $this->busy()) throw new RuntimeException('stale_state');
        $preview=$this->store->livePreview($previewId,$activeHash,$diagnostic?$native:null);
        if ($diagnostic && ($this->busy() || ($this->ready)($native)!==true || ($this->observe)()!==$native)) {
            throw new RuntimeException('stale_state');
        }
        return $preview;
    }

    private function engine(): array
    {
        $artifact=$this->installer->installedArtifact();
        $bundle=$artifact['sha256']??null;
        $executable=$artifact['files']['smartdns']['sha256']??null;
        if (!is_string($bundle) || !preg_match('/^[a-f0-9]{64}$/D',$bundle) ||
            !is_string($executable) || !preg_match('/^[a-f0-9]{64}$/D',$executable)) throw new RuntimeException('not_installed');
        return [$bundle,$executable];
    }

    private function retryContext(?string $id=null): array
    {
        if ($this->nativeBusy===null) throw new RuntimeException('unsupported_runtime');
        if ($this->busy()) throw new RuntimeException('busy');
        $operation=$this->store->claimedLiveApply($id);
        $native=$this->observation();
        if ($operation===null || $this->base($this->store->view(),$native)!==$operation['active_profile_hash'] ||
            $operation['request_id']===$native['request_id'] || $operation['request_id']===$native['runtime_request_id']) {
            throw new RuntimeException('stale_state');
        }
        [$bundle,$executable]=$this->engine();
        $binding=$this->stage->readBinding($operation['request_id'],$operation['profile_hash']);
        $port=$native['runtime_port']==='6054'?6055:6054;
        if ($binding===null || $binding['port']!==$port || $binding['bundle_digest']!==$bundle) throw new RuntimeException('stale_state');
        if ($this->busy()) throw new RuntimeException('busy');
        return [$operation,$native,$binding,$executable];
    }

    public function retryableRequest(): ?string
    {
        try {return $this->retryContext()[0]['request_id'];}
        catch (RuntimeException) {return null;}
    }

    public function retry(string $id): array
    {
        [$operation,$native,$binding,$executable]=$this->retryContext($id);
        // The publisher invokes this callback while holding state.lock. A
        // guardian that already accepted any request owns its completion.
        $this->requests->publish($native,$binding,$executable,function()use($operation,$native,$binding){
            if ($this->busy()) throw new RuntimeException('busy');
            if (($this->ready)($native)!==true ||
                $this->stage->readBinding($operation['request_id'],$operation['profile_hash'])!==$binding) {
                throw new RuntimeException('stale_state');
            }
            return ($this->observe)();
        });
        return $operation;
    }

    public function apply(string $id,string $previewId,string $profileHash,string $baselineHash,string $activeHash): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$id) || hash_equals($profileHash,$activeHash)) throw new RuntimeException('invalid_request');
        $view=$this->store->view();
        $live=$view['live_operation'];
        $same=($live['request_id']??null)===$id && !in_array($live['state'],['validating','preview_ready'],true);
        if ($same) {
            $operation=$this->store->claimLive($id,$previewId,$profileHash,$baselineHash,$activeHash,true);
            if ($operation['state']!=='applying') return $operation;
        } elseif ($this->busy()) throw new RuntimeException('busy');
        $native=$this->observation();
        if ($same && ($view['job']['state']??null)==='confirmed' &&
            ($view['job']['request_id']??null)===($native['request_id']??null) &&
            ($native['runtime_request_id']??null)===$id && ($native['profile_hash']??null)===$profileHash) return $operation;
        if ($this->base($view,$native)!==$activeHash) throw new RuntimeException('stale_state');

        [$bundle,$executable]=$this->engine();
        $port=$native['runtime_port']==='6054'?6055:6054;
        if (!$same) {
            if (($live['request_id']??null)===$id || $native['request_id']===$id || $native['runtime_request_id']===$id) {
                throw new RuntimeException('request_conflict');
            }
            $preview=$this->store->livePreview($previewId,$activeHash);
            if ($preview['profile_hash']!==$profileHash || $preview['baseline_hash']!==$baselineHash) {
                throw new RuntimeException('stale_preview');
            }
            if ($preview['dns_answered']!==true) throw new RuntimeException('dns_validation_failed');
        }
        $binding=$this->stage->readBinding($id,$profileHash);
        if ($binding===null) {
            if ($same) throw new RuntimeException('stale_state');
            $draft=$this->store->draft();
            if ($draft===null || !hash_equals($profileHash,AsusSmartDnsProfile::hash($draft))) {
                throw new RuntimeException('stale_draft');
            }
            $binding=$this->stage->prepare($id,$profileHash,$draft,$port,$bundle);
        }
        if ($binding['port']!==$port || $binding['bundle_digest']!==$bundle) throw new RuntimeException('stale_state');
        if (!$same) $operation=$this->store->claimLive($id,$previewId,$profileHash,$baselineHash,$activeHash,true);
        $this->requests->publish($native,$binding,$executable,$this->observe);
        return $operation;
    }
}

<?php
require_once __DIR__.'/strategy-picker-runtime.php';
require_once __DIR__.'/strategy-reserve-vpn.php';
require_once __DIR__.'/orchestrator-runtime.php';

/** Persistent scheduled checks run independently from the browser and the live selector. */
final class AsusStrategyAutomation
{
    private const DEFAULT_INTERVAL_DAYS = 30;
    private const MAX_INTERVAL_DAYS = 3650;
    private const VPN_EVIDENCE_MAX_AGE = 30*86400;
    private const TERMINAL = ['baseline_saved','healthy','incomparable','proposal','no_improvement','applied','restored','failed','cancelled'];
    private NfqwsDeviceProfilesState $store;
    private AsusStrategyReserveVpn $vpn;

    public static function available(): bool
    {
        return nfqwsStrategyAutomationAvailable();
    }

    public function __construct(?NfqwsDeviceProfilesState $store=null,?AsusStrategyReserveVpn $vpn=null,private array $deps=[])
    {
        $this->store=$store??new NfqwsDeviceProfilesState(NfqwsPlatform::settings()['web_config'].'/strategy-automation');
        $this->vpn=$vpn??new AsusStrategyReserveVpn();
    }

    private function now(): int {return isset($this->deps['now'])?($this->deps['now'])():time();}

    private static function selectionId(mixed $id): bool
    {
        return $id===null||(is_string($id)&&preg_match('/^[A-Za-z0-9_.-]{1,15}@[A-Za-z0-9_-]{1,32}$/D',$id)===1);
    }

    private function settings(): array
    {
        $s=$this->store->read('active.json')??['revision'=>str_repeat('0',32),'monthly'=>false,'auto_apply'=>false,'vpn'=>null,'next_at'=>null];
        if(!array_key_exists('interval_days',$s))$s['interval_days']=self::DEFAULT_INTERVAL_DAYS;
        if(!is_string($s['revision']??null)||!preg_match('/^[a-f0-9]{32}$/D',$s['revision'])||
            !is_bool($s['monthly']??null)||!is_bool($s['auto_apply']??null)||!array_key_exists('vpn',$s)||!self::selectionId($s['vpn'])||
            !self::validInterval($s['interval_days'])||
            !array_key_exists('next_at',$s)||!($s['next_at']===null||is_int($s['next_at']))) throw new RuntimeException('invalid_state');
        return $s;
    }

    private static function validInterval(mixed $days): bool
    {
        return is_int($days)&&$days>=1&&$days<=self::MAX_INTERVAL_DAYS;
    }

    private static function active(?array $job): bool
    {
        return $job!==null&&!in_array($job['phase']??null,self::TERMINAL,true);
    }

    private function schedulerReady(): bool
    {
        if(isset($this->deps['scheduler']))return ($this->deps['scheduler'])();
        if(NfqwsPlatform::current()!=='asus-entware'){
            $service=NfqwsPlatform::settings()['library'].'/strategy-automation-service.sh';
            return NfqwsPlatform::run([$service,'status'],3)['status']===0;
        }
        $cron=NfqwsPlatform::run(['cru','l'],3);
        foreach($cron['output'] as $line)if(str_contains($line,'/opt/lib/nfqws2-asus/strategy-automation-runner.sh tick')&&str_contains($line,'nfqws_strategy_automation'))return true;
        return false;
    }

    public function status(): array
    {
        $s=$this->settings();$job=$this->store->read('job.json');$baseline=$this->store->read('last-good.json');
        return ['settings'=>$s,'job'=>$job===null?null:array_intersect_key($job,array_flip([
            'id','phase','started_at','finished_at','code','degraded','generator_id','result','probe_number','mode'])),
            'baseline_at'=>$baseline['at']??null,'scheduler_ready'=>$this->schedulerReady(),'vpn'=>$this->vpn->status($s['vpn'])];
    }

    public function save(string $revision,bool $monthly,bool $autoApply,?string $vpn,?int $intervalDays=null): array
    {
        if(!self::selectionId($vpn)||($intervalDays!==null&&!self::validInterval($intervalDays))) throw new RuntimeException('invalid_request');
        if(($monthly||$vpn!==null)&&!$this->schedulerReady())throw new RuntimeException('unsupported_scheduler');
        $this->store->locked(function()use($revision,$monthly,$autoApply,$vpn,$intervalDays){
            $s=$this->settings();if($s['revision']!==$revision)throw new RuntimeException('source_changed');
            $intervalDays=$intervalDays??$s['interval_days'];
            if($s['vpn']!==$vpn){
                if($vpn!==null&&!in_array($vpn,array_column($this->vpn->connections(),'id'),true)) throw new RuntimeException('vpn_unavailable');
                $this->vpn->clear();
            }
            if([$s['monthly'],$s['auto_apply'],$s['vpn'],$s['interval_days']]===[$monthly,$autoApply,$vpn,$intervalDays]) return;
            $next=$monthly?($s['monthly']?$s['next_at']:$this->now()):null;
            if($monthly&&$s['monthly']&&$s['interval_days']!==$intervalDays){
                $job=$this->store->read('job.json');
                if(!self::active($job)&&is_int($job['finished_at']??null))$next=$job['finished_at']+$intervalDays*86400;
            }
            $this->store->write('active.json',['revision'=>bin2hex(random_bytes(16)),'monthly'=>$monthly,
                'auto_apply'=>$autoApply,'vpn'=>$vpn,'interval_days'=>$intervalDays,'next_at'=>$next]);
        });
        return $this->status();
    }

    private function newJob(string $mode): array
    {
        return ['id'=>bin2hex(random_bytes(16)),'mode'=>$mode,'phase'=>'queued','started_at'=>$this->now(),
            'finished_at'=>null,'code'=>null,'probe_number'=>0,'runs'=>[],'degraded'=>[]];
    }

    public function request(): array
    {
        if(!$this->schedulerReady())throw new RuntimeException('unsupported_scheduler');
        $this->store->locked(function(){
            if(self::active($this->store->read('job.json')))throw new RuntimeException('busy');
            $this->store->write('job.json',$this->newJob('manual'));
        });
        return $this->status();
    }

    public function cancel(): array
    {
        $this->store->locked(function(){
            $job=$this->store->read('job.json');if(!self::active($job))return;
            $job['cancel']=true;$this->store->write('job.json',$job);
        });
        return $this->status();
    }

    private function write(array &$job,array $changes): void
    {
        $next=array_replace($job,$changes);
        if($next!==$job){$job=$next;$this->store->write('job.json',$job);}
    }

    private function finish(array &$job,string $phase,?string $code=null): void
    {
        $this->write($job,['phase'=>$phase,'code'=>$code,'finished_at'=>$this->now()]);
        $settings=$this->settings();
        if($settings['monthly']){$settings['next_at']=$this->now()+$settings['interval_days']*86400;$this->store->write('active.json',$settings);}
    }

    private static function requestUuid(): string
    {
        $h=bin2hex(random_bytes(16));return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-8'.substr($h,17,3).'-'.substr($h,20,12);
    }

    private static function probeOptions(): array
    {
        $stock=array_values(array_filter(array_map('trim',explode("\n",AsusDpiOptions::metadata()['files']['domains.txt'])),
            fn($line)=>$line!==''&&!str_starts_with($line,'#')));
        return ['config'=>['IP_VERSION'=>'ipv4','TLS_FINGERPRINT'=>'rustls','MAX_CONCURRENT'=>20,'TIMEOUT'=>8],
            'targets'=>['domains'=>NfqwsStrategyPickerGoals::probeDomains($stock,'all')],
            'limits'=>['total_seconds'=>600,'group_seconds'=>240]];
    }

    /** Hash the inputs that are meant to stay stable between checks, excluding learned hostnames. */
    private function reference(): array
    {
        if(isset($this->deps['reference']))return ($this->deps['reference'])();
        $s=NfqwsPlatform::settings();$service=NfqwsPlatform::serviceStatus();
        if($service['status']!==0||!$service['service'])throw new RuntimeException('service_stopped');
        $devices=new NfqwsDeviceProfilesState($s['web_config'].'/device-profiles-lab');
        if(($devices->read('active.json')['draft']['mode']??'common')!=='common')throw new RuntimeException('split_mode_active');
        $root=NfqwsDeviceProfilesPaths::readPath($s['config']);$reader=NfqwsDeviceProfilesPaths::reader($root);
        $raw=$reader->bytes($root.'/nfqws2.conf',262144);$learned=AsusShareDependencies::learningTargets($raw);$files=[];$total=0;
        $inputs=AsusShareStrategy::referenceInputs(['mode'=>'config','config'=>$raw],$raw);
        $references=NfqwsResourcePaths::references(implode("\n",$inputs));
        if($references['invalid']!==0)throw new RuntimeException('strategy_scope_incomplete');
        foreach($references['valid'] as $ref){
            $relative=$ref['kind'].'/'.$ref['name'];if(isset($learned[$relative])||isset($files[$relative]))continue;
            if(count($files)>=128)throw new RuntimeException('output_limit');
            $data=$reader->bytes($root.'/'.$relative,1048576);$total+=strlen($data);
            if($total>8388608)throw new RuntimeException('output_limit');
            $files[$relative]=hash('sha256',$data);
        }
        ksort($files,SORT_STRING);
        $detector=(new AsusDpiInstaller())->binary();$engine=NfqwsPlatform::translate('/opt/usr/bin/nfqws2');
        $engineHash=is_file($engine)?hash_file('sha256',$engine):false;
        $detectorHash=hash_file('sha256',$detector);
        if(!is_string($engineHash)||!is_string($detectorHash))throw new RuntimeException('incomparable_result');
        $dns=AsusDpiWorker::context()['dns'];if(($dns['state']??null)!=='known')throw new RuntimeException('incomparable_result');
        $ip=NfqwsPlatform::current()==='keenetic-entware'?'/opt/sbin/ip':'ip';
        $routes=NfqwsPlatform::run([$ip,'-4','route','show','table','main','default'],3);
        if($routes['status']!==0||!$routes['output'])throw new RuntimeException('incomparable_result');
        $orch=(new AsusLiveOrchestrator())->status()['settings'];
        return ['config'=>hash('sha256',$raw),'resources'=>hash('sha256',json_encode($files,JSON_THROW_ON_ERROR)),
            'engine'=>$engineHash,'detector'=>$detectorHash,'dns'=>$dns['sha256'],
            'line'=>hash('sha256',implode("\n",$routes['output'])),'options'=>hash('sha256',json_encode(self::probeOptions(),JSON_THROW_ON_ERROR)),
            'orchestrator'=>$orch['enabled']?hash('sha256',json_encode([$orch['domains'],$orch['choices']],JSON_THROW_ON_ERROR)):null];
    }

    private static function comparable(array $a,array $b): bool
    {
        if(count($a)!==2||count($b)!==2||!is_string($a[0]['targets']??null))return false;
        foreach(array_merge($a,$b)as $run)if(($run['targets']??null)!==$a[0]['targets'])return false;
        return true;
    }

    /** Report only losses reproduced by both independent runs. */
    public static function degradation(array $before,array $after): ?array
    {
        if(!self::comparable($before,$after))return null;
        $lost=[];
        foreach($before[0]['domains']??[] as $host=>$protocols)foreach($protocols as $protocol=>$ok){
            if($ok===true&&($before[1]['domains'][$host][$protocol]??null)===true&&
                ($after[0]['domains'][$host][$protocol]??null)===false&&($after[1]['domains'][$host][$protocol]??null)===false)
                $lost[]=['host'=>$host,'protocol'=>$protocol];
        }
        $old=min($before[0]['metrics']['tcp']['ok'],$before[1]['metrics']['tcp']['ok']);
        $new=max($after[0]['metrics']['tcp']['ok'],$after[1]['metrics']['tcp']['ok']);
        if($new<$old)$lost[]=['host'=>null,'protocol'=>'tcp'];
        return $lost;
    }

    /** Improvement must retain every stable, previously successful site/protocol. */
    public static function acceptable(array $before,array $after): bool
    {
        if(!self::comparable($before,$after)||!NfqwsStrategyPickerScore::compare($before,$after,'all')['eligible'])return false;
        foreach($before[0]['domains']??[] as $host=>$protocols)foreach($protocols as $protocol=>$ok){
            if($ok===true&&($before[1]['domains'][$host][$protocol]??null)===true&&
                (($after[0]['domains'][$host][$protocol]??null)!==true||($after[1]['domains'][$host][$protocol]??null)!==true))return false;
        }
        foreach(NfqwsStrategyPickerScore::PROTOCOLS as $protocol){
            if(min($after[0]['metrics'][$protocol]['ok'],$after[1]['metrics'][$protocol]['ok'])<
                min($before[0]['metrics'][$protocol]['ok'],$before[1]['metrics'][$protocol]['ok']))return false;
        }
        return true;
    }

    private function remember(array $reference,array $runs): void
    {
        $this->store->write('last-good.json',['reference'=>$reference,'runs'=>$runs,'at'=>$this->now()]);
    }

    private function beginProbes(array &$job,string $kind,array $reference): void
    {
        $this->write($job,['phase'=>'probe_start','probe_kind'=>$kind,'reference'=>$reference,'runs'=>[],
            'probe_number'=>1,'dpi_request'=>self::requestUuid(),'dpi_id'=>null,'code'=>null]);
    }

    private function probe(array &$job,AsusDpiJobs $dpi): void
    {
        if($job['phase']==='probe_start'){
            if($this->reference()!==$job['reference'])throw new RuntimeException('source_changed');
            $run=$dpi->startRun($job['dpi_request'],[2,3],[],self::probeOptions());
            $this->write($job,['phase'=>'probe_wait','dpi_id'=>$run['id'],'code'=>null]);return;
        }
        $active=$dpi->active();if(($active['id']??null)===$job['dpi_id'])return;
        $native=json_decode($dpi->native($job['dpi_id']),true,64,JSON_THROW_ON_ERROR);
        $run=NfqwsStrategyPickerScore::measure($native);
        if($this->reference()!==$job['reference'])throw new RuntimeException('source_changed');
        $runs=array_merge($job['runs'],[$run]);
        if(count($runs)<2){$this->write($job,['phase'=>'probe_start','runs'=>$runs,'probe_number'=>2,
            'dpi_request'=>self::requestUuid(),'dpi_id'=>null]);return;}
        $blocked=[];
        foreach($runs[0]['domains']??[] as $host=>$protocols)foreach(['tls12','tls13'] as $protocol)
            if(($protocols[$protocol]??null)===false&&($runs[1]['domains'][$host][$protocol]??null)===false)$blocked[$host]=true;
        $this->write($job,['runs'=>$runs,'dpi_id'=>null,'blocked'=>array_keys($blocked)]);
        if($job['probe_kind']==='post'){
            if(self::acceptable($job['before_apply'],$runs)){
                $this->remember($job['reference'],$runs);$this->finish($job,'applied');
            }else{$this->rollback($job);$this->finish($job,'restored','post_check_regression');}
            return;
        }
        if($job['probe_kind']==='before_generator'){
            $this->write($job,['phase'=>'generator_start','before_apply'=>$runs,'original_reference'=>$job['reference'],'generator_request'=>bin2hex(random_bytes(16))]);return;
        }
        $previous=$this->store->read('last-good.json');
        if(!self::comparable($runs,$runs)){$this->finish($job,'incomparable','incomparable_result');return;}
        if($previous===null||$previous['reference']!==$job['reference']){
            $this->remember($job['reference'],$runs);$this->finish($job,'baseline_saved');return;
        }
        $lost=self::degradation($previous['runs'],$runs);
        if($lost===null){$this->finish($job,'incomparable','incomparable_result');return;}
        if(!$lost){$this->finish($job,'healthy');return;}
        $this->write($job,['phase'=>'waiting_for_generator','degraded'=>$lost,'before_apply'=>$runs,'original_reference'=>$job['reference'],
            'generator_request'=>bin2hex(random_bytes(16))]);
    }

    private function rollback(array $job): void
    {
        $id=$job['result']??null;if(!is_string($id))return;
        $tx=new AsusImportTransaction();$state=$tx->status();
        if(($state['id']??null)!==$id)throw new RuntimeException('source_changed');
        if(($state['state']??null)==='committed'){
            if($tx->undo($id)['state']!=='undone')throw new RuntimeException('recovery_required');
        }elseif(($state['state']??null)!=='undone')throw new RuntimeException('recovery_required');
        $service=NfqwsPlatform::run(NfqwsPlatform::serviceCommand('restart'),45);
        if($service['status']!==0||!NfqwsPlatform::serviceStatus()['service']||
            ($this->reference()['config']??null)!==($job['original_reference']['config']??null))throw new RuntimeException('recovery_required');
    }

    private function cancelOwn(array &$job,AsusDpiJobs $dpi,NfqwsStrategyPickerRuntime $picker): void
    {
        $active=$dpi->active();
        $intent=$job['dpi_request']??null;
        if($active!==null&&(isset($job['dpi_id'])&&$active['id']===$job['dpi_id']||
            $intent!==null&&($this->deps['dpi']??null)===null&&((new AsusDpiStore())->status(false)['active']['request_id']??null)===$intent)){
            $dpi->stop($active['id']);return;
        }
        $current=$picker->status();if($current['active']&&isset($job['generator_request'])&&($current['job']['request_id']??null)===$job['generator_request']){
            $picker->cancel($current['job']['id']);return;
        }
        if(isset($job['result'])){
            $status=(new AsusImportTransaction())->status();
            if(($status['id']??null)===$job['result']&&in_array($status['state']??null,['committed','undone'],true))$this->rollback($job);
        }
        $this->finish($job,'cancelled');
    }

    private function advance(array &$job,AsusDpiJobs $dpi,NfqwsStrategyPickerRuntime $picker): void
    {
        if($job['cancel']??false){$this->cancelOwn($job,$dpi,$picker);return;}
        if(in_array($job['phase'],['queued','probe_start'],true)&&$picker->active()){
            $this->write($job,['code'=>'busy']);return;
        }
        switch($job['phase']){
            case 'queued':
                $this->beginProbes($job,'baseline',$this->reference());return;
            case 'probe_start':case 'probe_wait':
                $this->probe($job,$dpi);return;
            case 'waiting_for_generator':
                $reference=$this->reference();
                $old=$job['original_reference'];
                if($reference['orchestrator']!==null){$this->write($job,['code'=>'orchestrator_active']);return;}
                $old['orchestrator']=null;
                if($old!==$reference)throw new RuntimeException('source_changed');
                if($job['original_reference']['orchestrator']!==null){$this->beginProbes($job,'before_generator',$reference);return;}
                $this->write($job,['phase'=>'generator_start','code'=>null]);return;
            case 'generator_start':
                if($this->reference()!==$job['original_reference'])throw new RuntimeException('source_changed');
                $status=$picker->start($job['generator_request'],false,'all',true,null,'auto',null,'2');
                if(($status['job']['request_id']??null)!==$job['generator_request'])throw new RuntimeException('source_changed');
                $this->write($job,['phase'=>'generator_wait','generator_id'=>$status['job']['id'],'code'=>null]);return;
            case 'generator_wait':
                $status=$picker->status();$current=$status['job'];
                if(($current['id']??null)!==$job['generator_id']||($current['request_id']??null)!==$job['generator_request'])throw new RuntimeException('source_changed');
                if($status['active'])return;
                if($current['state']!=='completed'||!$current['restored'])throw new RuntimeException($current['code']??'generator_failed');
                if(!$current['can_apply']){$this->finish($job,'no_improvement');return;}
                $winner=$picker->automationWinner($job['generator_id']);
                if($winner===null||!self::acceptable($winner['baseline'],$winner['candidate'])){$this->finish($job,'proposal','manual_review');return;}
                if(!$this->settings()['auto_apply']){$this->finish($job,'proposal');return;}
                if($this->reference()!==$job['original_reference'])throw new RuntimeException('source_changed');
                $this->write($job,['phase'=>'applying','result'=>$winner['result']]);return;
            case 'applying':
                // Recover a commit interrupted between import and the receipt in this journal.
                $receipt=(new AsusImportTransaction())->status();$now=$picker->status()['job'];
                if(($receipt['id']??null)===$job['result']){
                    if(($now['applied_result']??null)===$job['result']&&($now['state']??null)==='applied'){
                        $this->beginProbes($job,'post',$this->reference());return;
                    }
                    $this->rollback($job);$this->finish($job,'restored','interrupted');return;
                }
                if(!$this->settings()['auto_apply']){$this->finish($job,'proposal');return;}
                if($this->reference()!==$job['original_reference'])throw new RuntimeException('source_changed');
                $picker->dispatch(['cmd'=>'pickerapply','csrf_token'=>'automation','id'=>$job['generator_id'],'result'=>$job['result']]);
                $this->beginProbes($job,'post',$this->reference());return;
            default:throw new RuntimeException('invalid_state');
        }
    }

    private function monthly(): void
    {
        $this->store->locked(function(){
            $settings=$this->settings();$job=$this->store->read('job.json');$now=$this->now();
            if($now<1577836800)return;
            if(!self::active($job)){
                if(!$settings['monthly']||$settings['next_at']===null||$settings['next_at']>$now)return;
                if(isset($job['finished_at'])&&$job['finished_at']>=$settings['next_at']){
                    $settings['next_at']=$job['finished_at']+$settings['interval_days']*86400;$this->store->write('active.json',$settings);return;
                }
                $job=$this->newJob('monthly');$this->store->write('job.json',$job);
            }
            try{$this->advance($job,$this->deps['dpi']??new AsusDpiJobs(),$this->deps['picker']??new NfqwsStrategyPickerRuntime());}
            catch(Throwable $e){
                $code=$e->getMessage();
                if($code==='busy'||($job['mode']==='monthly'&&in_array($code,['service_stopped','split_mode_active'],true))){$this->write($job,['code'=>$code]);return;}
                if(isset($job['result'])){
                    try{
                        $receipt=(new AsusImportTransaction())->status();
                        if(($receipt['id']??null)===$job['result']&&in_array($receipt['state']??null,['committed','undone'],true)){
                            $this->rollback($job);$this->finish($job,'restored',$code==='source_changed'?'source_changed':'post_check_failed');return;
                        }
                    }catch(Throwable $recovery){$code=$recovery->getMessage();}
                }
                $this->finish($job,'failed',preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$code)?$code:'check_failed');
            }
        });
    }

    private function vpnCandidates(): array
    {
        $job=$this->store->read('job.json');$now=$this->now();$candidates=[];$known=[];
        if(($job['started_at']??0)>$now-self::VPN_EVIDENCE_MAX_AGE){
            foreach($job['degraded']??[] as $row)if(is_string($row['host']??null)&&in_array($row['protocol']??null,['tls12','tls13'],true))$candidates[]=$row['host'];
            foreach($job['blocked']??[] as $host)if(is_string($host))$candidates[]=$host;
            $known=array_keys($job['runs'][0]['domains']??[]);
        }
        $orchestrator=(new AsusLiveOrchestrator())->status();
        if(($orchestrator['running']??false)===true){
            $known=array_merge($known,$orchestrator['settings']['domains']);$events=[];
            foreach($orchestrator['events'] as $event)if($event['pool']==='tls'&&$event['at']>=$now-300)$events[$event['host']][]=$event['result'];
            foreach($events as $host=>$outcomes)if(array_slice($outcomes,-2)===['fail','fail'])$candidates[]=$host;
        }
        $serviceDomains=array_merge(...array_values(NfqwsStrategyPickerGoals::DOMAINS));
        $known=array_values(array_unique(array_merge($known,$serviceDomains)));
        // A selected reserve must also be useful with monthly checks and the
        // live orchestrator off. Rotate the standard service hosts as well.
        $candidates=array_merge($candidates,$serviceDomains);
        return [array_values(array_unique($candidates)),$known];
    }

    public function tick(): void
    {
        $lease=(new AsusUpdateGuard(new AsusUpdateStore()))->mutationLease();
        try{
            $this->monthly();$settings=$this->settings();
            if($settings['vpn']!==null){
                $devices=new NfqwsDeviceProfilesState(NfqwsPlatform::settings()['web_config'].'/device-profiles-lab');
                if(($devices->read('active.json')['draft']['mode']??'common')!=='common'){$this->vpn->clear();return;}
                $picker=new NfqwsStrategyPickerRuntime();
                [$candidates,$known]=$this->vpnCandidates();
                $this->vpn->tick($settings['vpn'],$picker->active()?[]:$candidates,$known);
            } else $this->vpn->clear();
        }finally{flock($lease,LOCK_UN);fclose($lease);}
    }

    public function clearVpn(): void {$this->vpn->clear();}
}

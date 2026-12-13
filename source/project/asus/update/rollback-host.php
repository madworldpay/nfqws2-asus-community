<?php
require_once __DIR__.'/rollback-runtime.php';

/** Package-owned ASUS service and predecessor adapter. No route invokes it yet. */
final class AsusPackageManualRestoreHost implements AsusManualRestoreHost
{
    public function __construct(private AsusUpdatePrepare $environment, private AsusUpdateLifecycle $lifecycle,
        private readonly array $trusted = []) {}

    private function opt(): string { return $this->environment->rollbackEnvironment()['opt']; }

    private function read(string $path,int $limit,int $mode):string
    {
        AsusUpdateStore::noLinks($path);clearstatcache(true,$path);$named=@lstat($path);
        $owner=$this->trusted['owner']??0;
        if(!$named||($named['mode']&0177777)!==(0100000|$mode)||$named['nlink']!==1||
            $named['uid']!==$owner||$named['size']>$limit)throw new RuntimeException('invalid_state');
        $fd=@fopen($path,'rb');if(!$fd)throw new RuntimeException('invalid_state');
        try {
            $opened=fstat($fd);$keys=array_fill_keys(['dev','ino','mode','uid','nlink','size','mtime','ctime'],true);
            $stamp=array_intersect_key($named,$keys);$raw=stream_get_contents($fd,$limit+1);
            clearstatcache(true,$path);$current=@lstat($path);$end=fstat($fd);
            if(!$opened||!$current||!$end||array_intersect_key($opened,$keys)!==$stamp||
                array_intersect_key($end,$keys)!==$stamp||array_intersect_key($current,$keys)!==$stamp||
                !is_string($raw)||strlen($raw)!==$named['size'])throw new RuntimeException('invalid_state');
            return $raw;
        } finally {fclose($fd);}
    }

    public function admit(array $request,string $operation):void
    {
        $opt=$this->opt();$owner=$this->trusted['owner']??0;
        // Confirm the predecessor can honor the same process-bound protocol.
        AsusUpdatePackage::manualRestorePayload($operation.'/restore-candidate.ipk',$opt,$owner);
        try {
            if($this->read($opt.'/share/nfqws2-asus/manual-restore-protocol',2,0644)!=="1\n"||
                $this->read($opt.'/share/nfqws-asus-web/update-manual-restore-guard.php',32768,0644)===''){
                throw new RuntimeException('rollback_target_unsupported');
            }
        } catch (RuntimeException $error) {
            throw new RuntimeException('rollback_current_unsupported',0,$error);
        }
    }

    private function dns(string $mode):array
    {
        $path=$this->opt().'/lib/nfqws2-asus/smartdns/control.sh';
        $this->read($path,16384,0755);
        $p=@proc_open(['/bin/sh',$path,$mode],[0=>['file','/dev/null','r'],1=>['pipe','w'],
            2=>['file','/dev/null','a']],$fds,'/',['PATH'=>'/opt/bin:/usr/bin:/bin','LANG'=>'C','LC_ALL'=>'C']);
        if(!is_resource($p))throw new RuntimeException('launch_failed');
        $deadline=AsusUpdateStore::uptime()+($mode==='resume'?210:45);$out='';$exit=null;
        stream_set_blocking($fds[1],false);
        try {
            do {
                $chunk=fread($fds[1],16385-strlen($out));
                if($chunk===false)throw new RuntimeException('dns_restore_failed');
                $out.=$chunk;if(strlen($out)>16384)throw new RuntimeException('output_limit');
                $status=proc_get_status($p);
                if(!$status['running']){
                    $exit=$status['exitcode'];$tail=stream_get_contents($fds[1],16385-strlen($out));
                    if(!is_string($tail))throw new RuntimeException('dns_restore_failed');
                    $out.=$tail;break;
                }
                if(AsusUpdateStore::uptime()>=$deadline)throw new RuntimeException('timed_out');
                usleep(20000);
            } while(true);
        } finally {
            fclose($fds[1]);
            if($exit===null){
                proc_terminate($p,15);usleep(100000);
                if(proc_get_status($p)['running'])proc_terminate($p,9);
            }
            $closed=proc_close($p);
        }
        if($exit<0)$exit=$closed;
        $result=json_decode($out,true,16);
        if($exit!==0||strlen($out)>16384||!is_array($result))throw new RuntimeException('dns_restore_failed');
        return $result;
    }

    private function dnsState():array
    {
        $status=$this->dns('status')['status']??null;
        if(!is_array($status)||!array_key_exists('active_profile_hash',$status))throw new RuntimeException('invalid_state');
        $digest=$status['active_profile_hash'];
        if(($status['state']??null)==='confirmed'&&is_string($digest)&&preg_match('/^[a-f0-9]{64}$/D',$digest))
            return ['smartdns',$digest];
        if($digest===null&&in_array($status['state']??null,['idle','rolled_back','preview_ready','failed'],true))
            return ['native',null];
        throw new RuntimeException('dns_restore_failed');
    }

    public function services():array
    {
        [$dns,$profile]=$this->dnsState();
        return ['dns'=>$dns,'core'=>$this->lifecycle->intent()['mode'],'web'=>$this->lifecycle->webRunning(),
            'dns_profile_hash'=>$profile];
    }

    public function quiesce():void
    {
        require_once $this->app().'/update-smartdns-resume.php';
        (new AsusUpdateSmartDnsResume($this->trusted['dns_resume']??[]))->quiesce();
        $this->dns('upgrade');
        if($this->dnsState()!==['native',null])throw new RuntimeException('dns_restore_failed');
        $this->lifecycle->stop(true);
        if($this->lifecycle->webRunning())$this->lifecycle->webStop();
    }

    public function quiesced():bool
    {
        return $this->services()===['dns'=>'native','core'=>'stopped','web'=>false,'dns_profile_hash'=>null];
    }

    public function restoreServices(array $services,string $serviceCheckpoint):void
    {
        $before=$this->lifecycle->checkpointState($serviceCheckpoint);
        if($before['intent']['mode']!==$services['core'])throw new RuntimeException('intent_mismatch');
        if($services['web']&&!$this->lifecycle->webRunning())$this->lifecycle->web();
        $now=$this->lifecycle->intent();
        if($now['mode']==='stopped'){
            if($this->lifecycle->restoreCheckpoint($serviceCheckpoint)!==$services['core'])
                throw new RuntimeException('intent_mismatch');
        } elseif($now!==$before['intent'])throw new RuntimeException('intent_mismatch');
        $expected=[$services['dns'],$services['dns_profile_hash']];
        if($this->dnsState()===$expected)return;
        if($services['dns']!=='smartdns'||$this->dnsState()!==['native',null])throw new RuntimeException('dns_restore_failed');
        $intent=json_decode($this->read($this->opt().'/etc/nfqws-asus-web/smartdns/resume-intent.json',131072,0600),true,16);
        if(($intent['profile_hash']??null)!==$services['dns_profile_hash'])throw new RuntimeException('dns_restore_failed');
        if(($this->dns('resume')['state']??null)!=='confirmed'||$this->dnsState()!==$expected)
            throw new RuntimeException('dns_restore_failed');
    }

    public function healthy():bool
    {
        if(!$this->lifecycle->webRunning())return true;
        if(isset($this->trusted['web_health']))return (bool)($this->trusted['web_health'])();
        return $this->lifecycle->webHealthy();
    }

    public function finalizeTarget(array $request,string $operation,string $settings):void
    {
        $runtime=AsusUpdateRuntime::load($operation.'/runtime',$this->trusted['owner']??0);
        $argv=[...$runtime['argv'],'--','restore-finalize',$request['id']];
        $postinst="#!/bin/sh\nexec ".implode(' ',array_map('escapeshellarg',$argv))."\n";
        AsusUpdateRollback::finalizeManualTarget($this->environment->rollbackEnvironment(),$request,$operation,$settings,$postinst);
    }

    public function verifyTarget(array $request,string $operation):void
    {
        AsusUpdateRollback::verifyManualTarget($this->environment->environment(),$request,$operation,$operation.'/capture/settings');
    }

    private function app():string
    {
        return AsusManualRestoreApplication::path();
    }
}

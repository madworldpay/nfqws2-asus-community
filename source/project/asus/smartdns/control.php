<?php
if (!in_array(PHP_SAPI,['cli','cgi-fcgi'],true) || isset($_SERVER['REQUEST_METHOD'])) exit(1);
$uid=@file_get_contents('/proc/self/status');
if (!is_string($uid) || !preg_match('/^Uid:\s+0\s+0\s+0\s+0\s*$/m',$uid)) exit(1);
$args=$argv;array_shift($args);if (($args[0]??null)==='--') array_shift($args);
if (count($args)!==1 || !in_array($args[0],['status','rollback','upgrade','remove','resume','boot-resume'],true)) exit(2);
$lease=null;$resumeLock=null;$considerPrefill=false;$priorRequest=null;
try {
    $mode=$args[0];$resume=in_array($mode,['resume','boot-resume'],true);
    // A clean install has no consent to resume and must remain entirely inert.
    $intent='/opt/etc/nfqws-asus-web/smartdns/resume-intent.json';
    if ($resume && !file_exists($intent) && !is_link($intent)) exit(0);
    if ($mode!=='status') {
        require_once '/opt/share/nfqws-asus-web/update-guard.php';
        $updateStore=new AsusUpdateStore();
        $updates=new AsusUpdateGuard($updateStore);
        $authorized=in_array($mode,['upgrade','remove'],true) && $updates->authorize('dns-restore')
            || $mode==='resume' && $updates->authorize('dns-resume');
        if (!$authorized) {
            $end=hrtime(true)+($resume?60000000000:1000000000);
            do {
                try {$lease=$updates->mutationLease();break;}
                catch (Throwable $e) {if ($e->getMessage()!=='busy' || hrtime(true)>=$end) throw $e;usleep(100000);}
            } while (true);
        }
    }
    // An update may replace or roll back these classes while resume waits.
    // Load them only after acquiring the lease, and hold it through the action.
    require_once '/opt/share/nfqws-asus-web/smartdns-lifecycle.php';
    $store=new AsusSmartDnsStore();$backend=AsusSmartDnsNativeBackend::create($store,new AsusSmartDnsInstaller());$jobs=new AsusSmartDnsConfigJobs($store,$backend);
    if ($mode==='status') {echo json_encode(['status'=>$jobs->status(),'resume_saved'=>$store->intent()!==null],JSON_THROW_ON_ERROR)."\n";exit(0);}
    // Fresh package installation/startup is entirely inert without prior consent.
    $intentRecord=$resume?$store->intent():null;
    if ($resume && $intentRecord===null) exit(0);
    $lifecycle=new AsusSmartDnsLifecycle($store,$backend);
    if ($resume) {
        $path=$store->directory(false).'/resume.lock';$s=@lstat($path);
        if ($s && (($s['mode']&0170000)!==0100000 || $s['uid']!==0 || $s['nlink']!==1 || ($s['mode']&0777)!==0600)) throw new RuntimeException('invalid_state');
        $mask=umask(0077);try {$resumeLock=@fopen($path,'c');}finally {umask($mask);}
        if (!is_resource($resumeLock) || !flock($resumeLock,LOCK_EX|LOCK_NB)) throw new RuntimeException('busy');
        $binding=null;
        if ($mode==='boot-resume') {
            try {
                $priorRequest=$store->transaction()['request_id']??null;
                $considerPrefill=true;
            } catch (Throwable $e) { /* Prefill is optional. */ }
            $dispatch=getenv('NFQWS2_SMARTDNS_UPDATE_DISPATCH',true);
            if (is_string($dispatch) && $dispatch!=='') {
                try {
                    require_once '/opt/share/nfqws-asus-web/update-smartdns-resume.php';
                    $binding=AsusUpdateSmartDnsResume::acceptDispatch($updateStore,$updates,$dispatch,AsusSmartDnsStore::resumeReceipt($intentRecord));
                } catch (Throwable $ignored) { /* Reporting cannot prevent approved DNS resume. */ }
            }
        }
        try {$result=$mode==='boot-resume'?$lifecycle->resumeBoot():$lifecycle->resume();}
        finally {
            if ($binding!==null) {
                try {AsusUpdateSmartDnsResume::finishDispatch($updateStore,$binding,($result['state']??null)==='confirmed'?'restored':'failed');}
                catch (Throwable $ignored) { /* The DNS result is already independent of reporting. */ }
            }
        }
    } elseif (in_array($mode,['upgrade','remove'],true)) $result=$lifecycle->stop($mode);
    else {
        $jobs->reconcile();$job=$store->transaction();
        if ($job===null) {$result=$jobs->status();if ($jobs->blocksUpdate()) throw new RuntimeException('invalid_state');}
        else $result=(new AsusSmartDnsConnection($store,$backend->dependencies()))->rollback($job['request_id']);
        if (in_array($result['state'],['rolled_back','idle'],true)) $store->saveIntent(null);
    }
    echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
    $ok=$mode==='boot-resume'?in_array($result['state'],['idle','confirmed'],true):in_array($result['state'],['idle','rolled_back','confirmed','preview_ready','failed'],true);
    if (!$ok) exit(1);
    $restoredRequest=$result['request_id']??null;
    if ($considerPrefill && $result['state']==='confirmed' && is_string($restoredRequest) &&
        $restoredRequest!==$priorRequest && $backend instanceof AsusSmartDnsNativeBackend) {
        try {
            // Approved preferences become actionable only after the restored profile is confirmed.
            if ($store->approvedWarmup($intentRecord['profile_hash'])!==[]) {
                $backend->prefillRestoredCache($restoredRequest);
            }
        } catch (Throwable $e) { /* The DNS route is already confirmed. */ }
    }
} catch (Throwable $e) {
    $allowed=['busy','invalid_state','dns_restore_failed','dns_permissions_changed','storage_unavailable','guard_unavailable','timed_out','stale_baseline','baseline_unavailable'];
    echo json_encode(['error'=>in_array($e->getMessage(),$allowed,true)?$e->getMessage():'unavailable'])."\n";exit(1);
} finally {foreach ([$resumeLock,$lease] as $f) if (is_resource($f)) {flock($f,LOCK_UN);fclose($f);}}

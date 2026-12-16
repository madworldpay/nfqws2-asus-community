<?php
require_once __DIR__.'/update-dispatch.php';
require_once __DIR__.'/update-check.php';

/** Closed commands; channel credentials, paths and processes never cross HTTP. */
final class AsusUpdateApi
{
    private const FIELDS=[
        'packageupdatecheck'=>['force'],
        'packageupdateprepare'=>['revision','request_id'],
        'packageupdateapply'=>['operation_id','revision','request_id','consent'],
        'packageupdatestatus'=>['operation_id'],
    ];
    public static function validate(array $post): void
    {
        $cmd=$post['cmd']??null;if(!is_string($cmd)||!isset(self::FIELDS[$cmd]))throw new RuntimeException('invalid_request');
        $keys=array_keys($post);sort($keys);$expected=array_merge(['cmd','csrf_token'],self::FIELDS[$cmd]);sort($expected);
        if($keys!==$expected)throw new RuntimeException('invalid_request');foreach($post as $v)if(!is_string($v)||strlen($v)>128)throw new RuntimeException('invalid_request');
        foreach(['revision'=>64,'request_id'=>32,'operation_id'=>32] as $key=>$length)if(isset($post[$key])&&!($key==='operation_id'&&$cmd==='packageupdatestatus'&&$post[$key]==='')&&!preg_match('/^[a-f0-9]{'.$length.'}$/D',$post[$key]))throw new RuntimeException('invalid_request');
        if($cmd==='packageupdatecheck'&&!in_array($post['force'],['0','1'],true))throw new RuntimeException('invalid_request');
        if($cmd==='packageupdateapply'&&$post['consent']!=='install')throw new RuntimeException('consent_required');
    }
    public static function operation(?array $job): ?array
    {
        if($job===null)return null;$out=[];
        foreach(['id','revision','state','phase','package_version','installed_version','core_state','settings_verified','failure_phase'] as $field)if(array_key_exists($field,$job))$out[$field]=$job[$field];
        $out['code']=isset($job['code'])?AsusUpdatePrepare::code(new RuntimeException($job['code'])):null;
        if(isset($job['failure_code']))$out['failure_code']=AsusUpdatePrepare::code(new RuntimeException($job['failure_code']));
        $out['service_intent']=in_array($job['intent']['mode']??null,['running','waiting_for_wan','stopped'],true)?$job['intent']['mode']:null;return $out;
    }
    private static function checkResult(array $value):array
    {
        if (($value['candidate']['format'] ?? null) === 'keenetic-pair-v2') {
            $candidate = $value['candidate'];
            $candidate['core_version'] = explode('+', $candidate['core_version'], 2)[0];
            $value['candidate'] = array_intersect_key($candidate, array_flip([
                'revision', 'package_version', 'core_version', 'web_version', 'build', 'notes', 'package',
            ]));
        }
        // Native preparation keeps manager-only metadata internally. Older
        // frontends require this exact shared four-field package projection.
        if(is_array($value['candidate']['package']??null))$value['candidate']['package']=array_intersect_key($value['candidate']['package'],array_flip(['family','filename','size','sha256']));
        return $value;
    }
    /** A pre-upgrade tab treats a cache miss as a failed operation. Only
     * acknowledge the exact verified offer within the original check TTL.
     * This is display-only, never an authorization to prepare another job. */
    private static function installedOffer(array $check, array $op, array $cache, string $boot, float $now): array
    {
        $offer=$cache['result']['candidate']??null;
        $version=$check['installed_version']??null;
        $stamp=$cache['uptime']??null;
        if (($check['state']??null)!=='failed' || ($check['code']??null)!=='check_required'
            || ($op['state']??null)!=='succeeded' || ($op['phase']??null)!=='finished'
            || ($op['settings_verified']??null)!==true || !is_string($version) || $version===''
            || ($op['package_version']??null)!==$version || ($op['installed_version']??null)!==$version
            || ($cache['boot_id']??null)!==$boot || (!is_int($stamp) && !is_float($stamp))
            || $stamp>$now || $now-$stamp>=300 || ($cache['pending']??true)!==false
            || ($cache['result']['state']??null)!=='available'
            || !is_string($op['revision']??null) || ($offer['revision']??null)!==$op['revision']
            || ($offer['package_version']??null)!==$version) return $check;
        return ['state'=>'current','code'=>null,'candidate'=>null,'installed_version'=>$version];
    }
    public static function dispatch(array $post): array
    {
        self::validate($post);
        $store=new AsusUpdateStore();$dispatch=new AsusUpdateDispatch($store);
        if (NfqwsPlatform::current() === 'keenetic-entware') {
            require_once __DIR__.'/keenetic-update.php';
            $keenetic = new NfqwsKeeneticUpdate($store);
            if ($post['cmd'] === 'packageupdatecheck') return self::checkResult($keenetic->check());
            if ($post['cmd'] === 'packageupdateprepare') {
                return self::operation($keenetic->prepare($post['revision'], $post['request_id']));
            }
            if ($post['cmd'] === 'packageupdateapply') {
                return self::operation($keenetic->apply($post['operation_id'], $post['revision'], $post['request_id']));
            }
            $status = $store->status();
            $id = $post['operation_id'] ?: ($status['active']['id'] ?? $status['history'][0]['id'] ?? '');
            $job = $id === '' ? null : $dispatch->status($id);
            $check = ['state' => 'checking', 'code' => null, 'candidate' => null, 'installed_version' => null];
            // opkg can report an unpacked package while installation is in progress.
            if (!in_array($job['state'] ?? null, ['preparing', 'applying'], true)) {
                try {
                    $check = $keenetic->check();
                } catch (RuntimeException $error) {
                    $check['state'] = 'failed';
                    $check['code'] = AsusUpdatePrepare::code($error);
                }
            }
            return ['check' => self::checkResult($check), 'operation' => self::operation($job)];
        }
        if($post['cmd']==='packageupdatecheck')return self::checkResult((new AsusUpdateCheck($store))->request($post['force']==='1'));
        if($post['cmd']==='packageupdateprepare')return self::operation($dispatch->prepare($post['revision'],$post['request_id']));
        if($post['cmd']==='packageupdateapply')return self::operation($dispatch->apply($post['operation_id'],$post['revision'],$post['request_id']));
        $job=null;if($post['operation_id']!=='')$job=$dispatch->status($post['operation_id']);else{
            $status=$store->status();$job=$status['active']??($status['history'][0]??null);if($job!==null)$job=$dispatch->status($job['id']);
        }
        $operation=self::operation($job);
        if ($operation!==null && in_array($operation['state'],AsusUpdateStore::TERMINAL,true)
            && NfqwsPlatform::current()==='asus-entware'
            && ($_SERVER['HTTP_X_NFQWS_UPDATE_DNS']??null)==='1') {
            require_once __DIR__.'/update-smartdns-resume.php';
            $dns=AsusUpdateSmartDnsResume::report($store,$operation['id']);
            if ($dns!==null) $operation['smartdns_resume']=$dns;
        }
        if ($operation !== null && NfqwsPlatform::current() === 'asus-entware') {
            // Opkg can temporarily have no installed package during rollback.
            // Keep the operation observable while its manager owns the journal.
            $check = ['state' => 'checking', 'code' => null, 'candidate' => null, 'installed_version' => null];
            if ($operation['state'] !== 'applying') {
                try {
                    $check = (new AsusUpdateCheck($store))->status();
                    if (($check['code']??null)==='check_required' && $operation['state']==='succeeded') {
                        $cached=json_decode($store->readFile('check.json')??'null',true,32);
                        if (is_array($cached)) {
                            $display=self::installedOffer(
                                $check,$operation,$cached,AsusUpdateStore::boot(),AsusUpdateStore::uptime()
                            );
                            if ($display['state']==='current') {
                                $env=(new AsusUpdatePrepare($store))->environment();
                                if (!$env['pending'] && $env['installed']===$display['installed_version']) $check=$display;
                            }
                        }
                    }
                } catch (RuntimeException $error) {
                    $check['state'] = 'failed';
                    $check['code'] = AsusUpdatePrepare::code($error);
                }
            }
        } else {
            $check = (new AsusUpdateCheck($store))->status();
        }
        return ['check'=>self::checkResult($check),'operation'=>$operation];
    }
}

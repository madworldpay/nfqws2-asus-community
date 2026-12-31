"""Old-boot recovery sees DNS data recreated by another service before resume."""
import base64
import json
import os
import stat
import subprocess
import unittest

import test_smartdns_recovery as native
from test_smartdns_boot_recovery import install_cold_stock_fixture
from test_smartdns_profile import profile
from test_dpi_normalize import PHP, PUBLIC


# Only the primary daemon, the cold-stock shell and the next validation are
# substitutes. Actual journal, proof parser, permission checks and backup run.
CASE = r"""
require $argv[1].'/smartdns-lifecycle.php';
$root=$argv[2];$owner=(int)$argv[3];$mode=$argv[4];$old='00000000-0000-0000-0000-000000000000';
$boot=trim(file_get_contents('/proc/sys/kernel/random/boot_id'));
$store=new AsusSmartDnsStore($root.'/dns',$owner,['boot'=>fn()=>$old]);
$profile=json_decode(stream_get_contents(STDIN),true);
$hash=$store->saveDraft($profile);$id=str_repeat('c',32);$engine=str_repeat('e',64);
$leaf=$root.'/include.conf';$cfg=$root.'/dnsmasq.conf';
$baseline=static function()use($cfg,$owner){
    clearstatcache(true,$cfg);$s=lstat($cfg);$text=file_get_contents($cfg);
    $graph=AsusSmartDnsConfig::collect($text,$owner,true);
    $facts=['dnsmasq_config'=>['state'=>'available','sha256'=>hash('sha256',$text),
        'file'=>['mode'=>$s['mode']&07777,'uid'=>$s['uid'],'links'=>1,'device'=>$s['dev'],'inode'=>$s['ino']]],
        'dns_includes'=>$graph['fingerprints']];
    return ['snapshot'=>['fingerprints'=>$facts,'hook'=>['value'=>'']],
        'hash'=>hash('sha256',json_encode($facts,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)),
        'conflicts'=>[],'includes_need_repair'=>!!$graph['repairable']];
};
$before=$baseline();$base=$before['hash'];
$store->savePreview(['id'=>str_repeat('b',32),'profile_hash'=>$hash,'baseline_hash'=>$base,'expires_uptime'=>PHP_FLOAT_MAX]);
$store->begin($id,$hash,$base);
$backup=$store->backup(['baseline'=>$before['snapshot'],'candidate_profile'=>$profile]);
$store->transition($id,['applying'],['state'=>'confirmed','active'=>['profile'=>$profile,'profile_hash'=>$hash,'backup_id'=>$backup]]);
$store->saveIntent(['schema_version'=>1,'profile'=>$profile,'profile_hash'=>$hash,'engine_sha'=>$engine,'source_request_id'=>$id]);
$state=str_replace(str_repeat('d',64),$hash,file_get_contents($root.'/jffs/state'));
file_put_contents($root.'/jffs/state',$state);
$receipt="claim\t-\n";$digest=hash('sha256',$receipt);
file_put_contents($root.'/cold-receipt',$receipt);
file_put_contents($root.'/cold-complete',"1\t$digest\n");
file_put_contents($root.'/cold-proof',implode("\t",['1',$old,$boot,$id,$id,$hash,$digest])."\n");
file_put_contents($root.'/cold-state',str_replace("phase\tconfirmed\n","phase\trolled_back\n",$state));
$store=new AsusSmartDnsStore($root.'/dns',$owner);
mkdir($root.'/engine',0700);mkdir($root.'/engine/'.$engine,0700);mkdir($root.'/engine/'.$engine.'/lib',0700);
symlink($engine,$root.'/engine/current');
$installer=new AsusSmartDnsInstaller($root.'/engine',$owner,['sha256'=>$engine,'version'=>'48.5','files'=>[],'links'=>[]]);
if($mode!=='same'){
    rename($leaf,$leaf.'.old');copy($leaf.'.old',$leaf);
}
if($mode==='changed')file_put_contents($leaf,"server=9.9.9.9\n");
if($mode==='script')file_put_contents($leaf,"dhcp-script=/tmp/forbidden\n");
if($mode==='hardlink')link($leaf,$leaf.'.link');
if($mode==='unknown'){
    copy($leaf,$leaf.'.extra');chmod($leaf.'.extra',0666);
    file_put_contents($cfg,"conf-file=".$leaf.".extra\n",FILE_APPEND);
}
if($mode==='replaced')unlink($root.'/dns/backup-'.$backup.'.json');
if($mode==='backup_bad')symlink($root.'/events',$root.'/dns/upgrade-permission-backups.json');
if($mode==='no_consent')$store->saveIntent(null);
if($mode==='engine_changed')unlink($root.'/engine/current');
if($mode==='wrong_receipt'){
    $path=$root.'/dns/backup-'.$backup.'.json';
    $stale=json_decode(file_get_contents($path),true);
    $stale['baseline']['fingerprints']['dnsmasq_config']['sha256']=str_repeat('f',64);
    file_put_contents($path,json_encode($stale));
}
if($mode==='busy')file_put_contents($root.'/jffs/live-request','occupied');
chmod($leaf,0666);clearstatcache();$start=lstat($leaf);$bytes=hash_file('sha256',$leaf);
$observed=function()use($baseline,$mode,$store) {
    static $round=0;
    $b=$baseline();
    if($mode==='late' && ++$round===1)$b['conflicts']=['native_fallback_unavailable'];
    if($mode==='not_ready' && ++$round===1)throw new RuntimeException('baseline_unavailable');
    if($mode==='conflict')$b['conflicts']=['external_smartdns'];
    if($mode==='revoked')$store->saveIntent(null);
    if($mode==='race'){
        $leaf=array_key_first($b['snapshot']['fingerprints']['dns_includes']);
        $old=$leaf.'.replaced';rename($leaf,$old);copy($old,$leaf);chmod($leaf,0666);
    }
    return $b;
};
$backend=new AsusSmartDnsNativeBackend($store,$installer,[
    'native'=>$root.'/jffs','library'=>$root.'/lib','config'=>$cfg],['owner'=>$owner,'baseline'=>$observed]);
$validated=0;$intent=$store->intent();
$life=new AsusSmartDnsLifecycle($store,$backend,$installer,[
    'jobs_deps'=>['owner'=>$owner],'boot_pause'=>static function(){},
    'validate'=>function($id,$hash,$source)use($store,$base,&$validated){
        ++$validated;$store->beginValidation($id,$hash,$base,$source);
        // Keep the new switch disabled. Recovery must not skip the validator.
        $store->transition($id,['validating'],['state'=>'failed','code'=>'unsupported_binary']);
    }]);
try{$result=$life->resumeBoot();}catch(RuntimeException $e){$result=['code'=>$e->getMessage()];}
clearstatcache();$end=lstat($leaf);
echo json_encode(['validated'=>$validated,'intent'=>$intent===$store->intent(),'mode'=>$end['mode']&0777,
    'preserved'=>$start['ino']===$end['ino']&&$bytes===hash_file('sha256',$leaf),
    'code'=>$result['code']??null,'phase'=>$backend->state()['phase']]);
"""


class SmartDnsColdPermissions(unittest.TestCase):
    def run_case(self, mode):
        fx=native.SmartDnsRecoveryTests()
        fx.setUp()
        self.addCleanup(fx.tearDown)
        root=fx.root
        fx.state(schema='2',phase='confirmed' if mode=='confirmed' else 'rolled_back',
                 boot_id='00000000-0000-0000-0000-000000000000',runtime_port='6054',
                 guard_pid='456' if mode=='confirmed' else '0',guard_ticks='1' if mode=='confirmed' else '0',
                 runtime_request_id='c'*32,runtime_pointer='1:2:'+'f'*64)
        install_cold_stock_fixture(root,fx.jffs)
        recovery=fx.jffs/'recovery.sh'
        text=recovery.read_text().replace('[ ! -e "$root/cold-unready" ]',
            '. "$native/native-common.sh"\nsd_restored_config')
        if mode=='reopen':
            text=text.replace('sd_restored_config || exit 1', 'chmod 666 "$root/include.conf"\nsd_restored_config || exit 1')
        recovery.write_text(text)
        common=fx.jffs/'native-common.sh'
        common.write_text(common.read_text().replace('/tmp/resolv.',str(root)+'/resolv.'))
        primary=fx.library/'primary-dns.sh'
        primary.write_text('#!/bin/sh\nprintf "123 456\\n"\n')
        primary.chmod(0o700)
        content='filter-AAAA\n'+''.join(f'ipset=/host{i}.example/policy4\n' for i in range(187))
        leaf=root/'include.conf'
        leaf.write_text(content)
        leaf.chmod(0o644)
        cfg=root/'dnsmasq.conf'
        cfg.write_text(f'server=9.9.9.9\nconf-file={leaf}\n')
        cfg.chmod(0o644)
        p=subprocess.run([PHP,'-n','-r',CASE,str(PUBLIC),str(root),str(os.getuid()),mode],
                         input=json.dumps(profile()),capture_output=True,text=True,timeout=12)
        self.assertEqual(p.returncode,0,p.stdout+p.stderr)
        self.assertEqual(p.stderr,'')
        out=json.loads(p.stdout)
        if mode!='race':
            self.assertTrue(out['preserved'])
        else:
            self.assertFalse(out['preserved'])
            self.assertEqual(stat.S_IMODE((root/'include.conf.replaced').stat().st_mode),0o666)
        return out,root,content

    def test_same_policy_recreated_after_reboot_is_backed_up_before_tightening(self):
        for mode in ('same','new_inode','confirmed','late','not_ready'):
            with self.subTest(mode=mode):
                out,root,content=self.run_case(mode)
                self.assertEqual(out['mode'],0o644,out)
                self.assertEqual(out['validated'],1,out)
                self.assertTrue(out['intent'])
                self.assertEqual(out['phase'],'rolled_back')
                self.assertEqual((root/'events').read_text(),'cold\n'*(3 if mode in ('late','not_ready') else 2))
                history=json.loads((root/'dns/upgrade-permission-backups.json').read_text())
                self.assertEqual(len(history),1)
                item=history[0]['files'][str(root/'include.conf')]
                self.assertEqual(base64.b64decode(item['base64']),content.encode())
                self.assertEqual(item['fingerprint']['file']['mode'] & 0o777,0o666)

    def test_no_changes_without_bound_approval_stable_graph_and_backup(self):
        for mode in ('changed','script','unknown','hardlink','busy','conflict','replaced',
                     'no_consent','revoked','backup_bad','race','wrong_receipt','engine_changed'):
            with self.subTest(mode=mode):
                out,root,_=self.run_case(mode)
                self.assertEqual((out['mode'],out['validated']),(0o666,0),out)
                if mode in ('changed','unknown','conflict'):
                    self.assertEqual(out['code'],'dns_permissions_changed')
                if mode=='unknown':
                    self.assertEqual(stat.S_IMODE((root/'include.conf.extra').stat().st_mode),0o666)
                if mode=='revoked':
                    self.assertFalse(out['intent'])
                if mode!='backup_bad':
                    self.assertFalse((root/'dns/upgrade-permission-backups.json').exists())

    def test_external_writer_reopening_permissions_does_not_start_a_repair_loop(self):
        out,root,_=self.run_case('reopen')
        self.assertEqual((out['mode'],out['validated']),(0o666,0),out)
        self.assertEqual((root/'events').read_text(),'cold\n'*4)
        self.assertEqual(len(json.loads((root/'dns/upgrade-permission-backups.json').read_text())),1)

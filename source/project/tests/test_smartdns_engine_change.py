"""A standalone ASUS engine switch is an atomic cache selection while DNS is off."""
import hashlib
import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path

from test_dpi_normalize import PHP, PUBLIC
from test_smartdns_install import archive
from test_smartdns_profile import profile


RUN = r'''
require $argv[1].'/smartdns-api.php';
require $argv[1].'/smartdns-config-jobs.php';
umask(0077);
$root=$argv[2];$case=$argv[3];$owner=fileowner($root);
$fixture=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
[$latest,$draft]=$fixture;$previous=$latest['previous'];
$managed=$root.'/managed';mkdir($managed,0700);
$prior=$managed.'/'.$previous['sha256'];mkdir($prior,0700);mkdir($prior.'/lib',0700);
copy($root.'/previous',$prior.'/smartdns');chmod($prior.'/smartdns',0700);
symlink($previous['sha256'],$managed.'/current');
$installer=new AsusSmartDnsInstaller($managed,$owner,$latest,
    static function($artifact,$dest)use($root,$case) {
        copy($root.'/candidate',$dest);
        if ($case==='corrupt') {
            $fd=fopen($dest,'r+b');$first=fread($fd,1);rewind($fd);fwrite($fd,chr(ord($first)^1));fclose($fd);
        }
    },
    static function($args,$dir,$seconds)use($latest,$previous) {
        $hash=hash_file('sha256',$dir.'/smartdns');
        foreach ([$latest,$previous] as $entry) if ($entry['files']['smartdns']['sha256']===$hash)
            return ['exit'=>0,'stdout'=>$entry['version_output']];
        throw new RuntimeException('unexpected_engine');
    }
);
$backend=new class($case,$managed) implements NfqwsSmartDnsBackend {
    public int $probes=0;
    function __construct(private string $case,private string $managed) {}
    function state():?array {return null;}
    function baseline():array {return ['hash'=>str_repeat('c',64)];}
    function resumeStockHealthy(string $hash):bool {
        $this->probes++;
        if ($this->case==='cas') {
            unlink($this->managed.'/current');symlink(str_repeat('7',64),$this->managed.'/current');
        }
        return $this->case!=='dns' && $hash===str_repeat('c',64);
    }
    function healthy():bool {return false;}
    function forwarding():string {return 'external';}
    function lastCode(string $id):?string {return null;}
    function prepare(array $job,array $snapshot):void {throw new LogicException('unexpected_runtime');}
    function guard(array $job,array $profile):array {throw new LogicException('unexpected_runtime');}
    function forward(array $job):array {throw new LogicException('unexpected_runtime');}
    function dns():bool {throw new LogicException('unexpected_runtime');}
    function confirm(array $job):bool {throw new LogicException('unexpected_runtime');}
    function restore(array $job,array $snapshot):bool {throw new LogicException('unexpected_runtime');}
    function stop(array $job):bool {throw new LogicException('unexpected_runtime');}
    function dependencies():array {return [];}
};
$imports=new class($case) {
    public int $locks=0;
    public bool $held=false;
    function __construct(private string $case) {}
    function locked(callable $run):mixed {$this->locks++;$this->held=true;try{return $run();}finally{$this->held=false;}}
    function state():array {
        if (!$this->held) throw new LogicException('writer_not_held');
        return ['current'=>$this->case==='import'?['state'=>'restore_required']:null];
    }
};
$store=new AsusSmartDnsStore($root.'/smartdns',$owner);$store->saveDraft($draft);
$hash=AsusSmartDnsProfile::hash($draft);
if (in_array($case,['active','preview'],true)) {
    $baseline=str_repeat('8',64);
    $store->savePreview(['id'=>str_repeat('7',32),'profile_hash'=>$hash,'baseline_hash'=>$baseline,'expires_uptime'=>PHP_FLOAT_MAX]);
    $req=str_repeat('9',32);$store->begin($req,$hash,$baseline);
    if ($case==='active') {
        $backup=$store->backup(['candidate_profile'=>$draft]);
        $store->transition($req,['applying'],['state'=>'confirmed','active'=>['profile'=>$draft,'profile_hash'=>$hash,'backup_id'=>$backup]]);
    } else {
        $store->transition($req,['applying'],['state'=>'preview_ready','preview_id'=>str_repeat('7',32)]);
    }
}
if ($case==='intent') $store->saveIntent(['schema_version'=>1,'profile'=>$draft,'profile_hash'=>$hash,
    'engine_sha'=>$previous['sha256'],'source_request_id'=>str_repeat('9',32)]);
$original=$store->view();$intent=$store->intent();
$deps=['engine_store'=>$store,'engine_backend'=>$backend,'engine_import_store'=>$imports,'launch'=>fn()=>null,
    'lease'=>static function()use($root) {$f=fopen($root.'/apply.lock','c+');flock($f,LOCK_SH);return $f;}];
$jobs=new AsusSmartDnsJobs($installer,$deps);
$id=str_repeat('a',32);$results=['before'=>$jobs->status(),'anonymous'=>$jobs->status(false)];
try {
    $results['queued']=$jobs->start($id,'upgrade');
    $results['replayed']=$jobs->start($id,'upgrade');
    try {$jobs->start($id,'rollback');} catch (RuntimeException $error) {$results['reuse_error']=$error->getMessage();}
    if ($case==='stale') {
        unlink($managed.'/current');symlink(str_repeat('7',64),$managed.'/current');
    }
    $jobs->work($id);$results['upgraded']=$jobs->status();
    if ($case==='roundtrip' || $case==='bad-previous' || $case==='restart') {
        if ($case==='bad-previous') {
            file_put_contents($prior.'/smartdns',str_repeat('x',$previous['files']['smartdns']['size']));
        } elseif ($case==='restart') {
            // The outgoing process lost its acknowledgement after selecting the new bundle.
            $path=$managed.'/job.json';$row=json_decode(file_get_contents($path),true);
            $row['state']='running';$row['boot']='previous-boot';file_put_contents($path,json_encode($row));
        }
        $reopened=new AsusSmartDnsJobs($installer,$deps);
        $results['reopened']=$reopened->status();
        $rollbackId=str_repeat('b',32);
        $results['rollback']=$reopened->start($rollbackId,'rollback');
        $reopened->work($rollbackId);$results['rolled_back']=$reopened->status();
    }
} catch (RuntimeException $error) {$results['error']=$error->getMessage();}
$results['safe']=$store->view()===$original && $store->intent()===$intent && $store->draft()===$draft;
$results['current']=readlink($managed.'/current');$results['probes']=$backend->probes;$results['writer_locks']=$imports->locks;
$results['temporary']=array_merge(glob($managed.'/.stage-*'),glob($managed.'/.current-*'));
echo json_encode($results,JSON_THROW_ON_ERROR);
'''


def bundle(binary, version, digest):
    return {
        'version': version,
        'version_output': f'smartdns {version}',
        'sha256': digest,
        'files': {'smartdns': {'size': len(binary), 'sha256': hashlib.sha256(binary).hexdigest()}},
        'links': {},
    }


class SmartDnsEngineChangeTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        support = 'require $argv[1]."/smartdns-install.php";echo (int)AsusSmartDnsInstaller::supportsEngineChange();'
        result = subprocess.run([PHP, '-n', '-r', support, str(PUBLIC)], capture_output=True, text=True, check=True, timeout=5)
        cls.supports_engine_change = result.stdout == '1'

    def run_change(self, scenario):
        if not self.supports_engine_change:
            self.skipTest('engine changes require an ASUS AArch64 PHP runtime')
        previous = b'previous trusted AArch64 bundle'
        new = bytearray(64)
        new[:6] = b'\x7fELF\x02\x01'
        new[18:20] = (183).to_bytes(2, 'little')
        payload = archive([('opt/usr/local/lib/smartdns/smartdns', bytes(new), 'file')])
        ipk = archive([('debian-binary', b'2.0\n', 'file'), ('control.tar.gz', archive([]), 'file'),
                       ('data.tar.gz', payload, 'file')])
        old = bundle(previous, '48.4', 'f' * 64)
        new = bundle(new, '48.5', hashlib.sha256(ipk).hexdigest())
        new.update(size=len(ipk), elf_class=2, elf_machine=183, previous=old)
        with tempfile.TemporaryDirectory() as name:
            root = Path(name)
            (root / 'previous').write_bytes(previous)
            (root / 'candidate').write_bytes(ipk)
            result = subprocess.run([PHP, '-n', '-r', RUN, str(PUBLIC), name, scenario],
                                    input=json.dumps([new, profile()]), capture_output=True, text=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, '')
        out = json.loads(result.stdout)
        self.assertTrue(out['safe'])
        self.assertNotIn('engine_actions', out['anonymous'])
        self.assertEqual(out['temporary'], [])
        return out, old['sha256'], new['sha256']

    def test_round_trip_with_draft_and_stopped_service_preserved(self):
        result, old, _ = self.run_change('roundtrip')
        self.assertEqual(result['queued'], result['replayed'])
        self.assertEqual(result['reuse_error'], 'request_conflict')
        self.assertEqual(result['before']['engine_actions'], {'upgrade': True, 'rollback': False})
        self.assertEqual(result['upgraded']['installed']['version'], '48.5')
        self.assertEqual(result['upgraded']['job']['action'], 'upgrade')
        self.assertEqual(result['reopened']['engine_actions'], {'upgrade': False, 'rollback': True})
        self.assertEqual(result['rolled_back']['installed']['version'], '48.4')
        self.assertEqual(result['rolled_back']['job']['action'], 'rollback')
        self.assertEqual(result['current'], old)
        self.assertEqual((result['probes'], result['writer_locks']), (2, 2))

    def test_restart_after_select_before_reporting_reconciles_exact_target(self):
        result, old, _ = self.run_change('restart')
        self.assertEqual(result['reopened']['job']['state'], 'completed')
        self.assertEqual(result['current'], old)

    def test_active_pending_preview_or_saved_resume_intent_refuses_before_writing(self):
        for case in ('active', 'preview', 'intent'):
            with self.subTest(case=case):
                result, old, _ = self.run_change(case)
                self.assertEqual(result['error'], 'engine_requires_stopped')
                self.assertEqual(result['current'], old)
                self.assertEqual(result['before']['engine_actions'], {'upgrade': False, 'rollback': False})
                self.assertEqual((result['probes'], result['writer_locks']), (0, 0))

    def test_failed_checks_preserve_current_and_do_not_recover_other_work(self):
        for case, code in [('dns', 'dns_unconfirmed'), ('import', 'busy'), ('corrupt', 'download_hash')]:
            with self.subTest(case=case):
                result, old, _ = self.run_change(case)
                self.assertEqual(result['upgraded']['job']['code'], code)
                self.assertEqual(result['current'], old)

    def test_stale_selection_never_replaces_observed_foreign_current(self):
        for case, probes in [('stale', 0), ('cas', 1)]:
            with self.subTest(case=case):
                result, _, _ = self.run_change(case)
                self.assertEqual(result['upgraded']['job']['code'], 'engine_changed')
                self.assertEqual(result['current'], '7' * 64)
                self.assertEqual(result['probes'], probes)

    def test_corrupted_previous_cannot_be_selected(self):
        result, _, new = self.run_change('bad-previous')
        self.assertEqual(result['error'], 'engine_rollback_unavailable')
        self.assertEqual(result['current'], new)
        self.assertEqual(result['reopened']['engine_actions'], {'upgrade': False, 'rollback': False})

    def test_http_action_requires_exact_consent(self):
        validation = '''require $argv[1].'/smartdns-api.php';$out=[];
        foreach(json_decode(stream_get_contents(STDIN),true) as $post){try{AsusSmartDnsApi::validate($post);$out[]='ok';}
        catch(Throwable $e){$out[]=$e->getMessage();}}echo json_encode($out);'''
        upgrade = {'cmd': 'smartdnsengineupgrade', 'csrf_token': 'fixture', 'request_id': 'a' * 32, 'consent': 'upgrade'}
        rollback = {**upgrade, 'cmd': 'smartdnsenginerollback', 'consent': 'rollback'}
        result = subprocess.run([PHP, '-n', '-r', validation, str(PUBLIC)],
                                input=json.dumps([upgrade, rollback, {**rollback, 'consent': 'upgrade'}, {**upgrade, 'path': '/tmp'}]),
                                capture_output=True, text=True, timeout=5)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(json.loads(result.stdout), ['ok', 'ok', 'consent_required', 'invalid_request'])

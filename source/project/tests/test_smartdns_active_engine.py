"""Exercise durable ownership and recovery with the exact AArch64 artifact IDs."""
import json
from pathlib import Path
import select
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC


RUN = r'''
require $argv[1].'/smartdns-engine-transition.php';
$root=$argv[2];$command=$argv[3];$fault=$argv[4];$mode=$argv[5];
umask(0077);
$old='e194cde4e8c98ded79af509e98d90512bc078e0397317af2b69155144c087caf';
$new='e9b691acd8a3f41a99777aea10c89f7b18223350e0ab7fcb8faac473dc321345';
$profile=AsusSmartDnsProfile::normalize(['schema_version'=>1,'upstreams'=>[['id'=>'fixture','label'=>'fixture DNS','protocol'=>'udp',
    'address'=>'192.0.2.53','port'=>15353,'tls_name'=>'','url'=>'','bootstrap'=>[],'domains'=>[],'default'=>true]],'records'=>[]]);
$hash=AsusSmartDnsProfile::hash($profile);$originalId=str_repeat('9',32);
$path=$root.'/runtime.json';
$observe=static fn()=>json_decode(file_get_contents($path),true,32,JSON_THROW_ON_ERROR);
function save(array $state): void {
    global $path;
    if (!file_put_contents($path.'.new',json_encode($state,JSON_THROW_ON_ERROR)) || !rename($path.'.new',$path)) throw new RuntimeException('fixture_io');
}
function trace(string $line): void {global $root;file_put_contents($root.'/trace',"$line\n",FILE_APPEND);}
function interrupt(string $point): void {
    global $fault;
    if ($fault!==$point) return;
    echo $point."\n";fflush(STDOUT);
    while (true) sleep(1);
}
function insist(bool $condition,string $error): void {if (!$condition) throw new RuntimeException($error);}
if (!file_exists($path)) {
    save(['engine'=>$old,'active'=>true,'job'=>['request_id'=>$originalId,'state'=>'confirmed','profile_hash'=>$hash],
        'intent'=>['schema_version'=>1,'profile'=>$profile,'profile_hash'=>$hash,'engine_sha'=>$old,'source_request_id'=>$originalId]]);
}
if ($mode==='reset-validation') {
    $before=$observe();$before['job']['state']='failed';save($before);
}
if ($mode==='foreign-job') {
    $before=$observe();$before['job']['request_id']=str_repeat('f',32);save($before);
}
if (in_array($mode,['cold-owned','cold-foreign'],true)) {
    $before=$observe();$before['active']=false;
    if ($mode==='cold-foreign') $before['job']['request_id']=str_repeat('f',32);
    save($before);
}
$plan=static fn($action)=>$action==='upgrade'?['source'=>$old,'target'=>$new]:['source'=>$new,'target'=>$old];
$journal=new AsusSmartDnsEngineTransitionJournal($root,fileowner($root),static function($directory)use($fault,$root):bool {
    if ($fault==='journal-terminal-sync') {
        $record=json_decode(file_get_contents($root.'/engine-transition.json'),true);
        if ($record['phase']==='committed') return false;
    }
    return fsync($directory);
});
$runtime=[
    'plan'=>$plan,'observe'=>$observe,
    'stage'=>static function(string $id,string $action)use($fault):void {
        trace('stage '.$action);
        if ($fault==='bad-stage') throw new RuntimeException('invalid_state');
    },
    'activeProof'=>static function($engine,$profileHash,$id)use($observe,$new,$fault):bool {
        $now=$observe();trace('active '.$now['engine']);
        return $now['job']['request_id']===$id && $now['job']['profile_hash']===$profileHash && $now['engine']===$engine
            && !($engine===$new && in_array($fault,['target-proof','target-proof-and-restore'],true));
    },
    'persist'=>static function($engine,$profileHash,$id)use($observe,$new,$fault):void {
        $now=$observe();trace('persist '.$engine);
        insist($now['engine']===$engine && $now['job']['profile_hash']===$profileHash && $now['job']['request_id']===$id,'stale_state');
        if ($fault==='persist-target-error' && $engine===$new) throw new RuntimeException('storage_unavailable');
    },
    'beforeRecovery'=>static function($record)use($mode,$observe):void {
        if (!in_array($mode,['cold-owned','cold-foreign'],true)) return;
        $now=$observe();
        insist($now['job']['request_id']===$record['target_ids']['apply'], 'stale_state');
        trace('cold ownership settled');
        $now['job']['state']='rolled_back';save($now);
    },
    'stockProof'=>static function()use($observe,$fault):bool {trace('stock');return !$observe()['active'] && $fault!=='stock-failed';},
    'quiesce'=>static function($id)use($observe):void {
        $now=$observe();insist($now['job']['request_id']===$id,'stale_state');
        if ($now['job']['state']==='validating') throw new RuntimeException('busy');
        trace('quiesce '.$id);$now['job']['state']='rolled_back';$now['active']=false;save($now);
        interrupt('after-stop');
    },
    'select'=>static function($id,$action,$expected,$stock)use($observe,$plan,$new):void {
        $now=$observe();insist($expected===$plan($action) && $now['engine']===$expected['source'],'engine_changed');
        $stock();insist($observe()===$now,'engine_changed');
        $now['engine']=$expected['target'];trace('select '.$action);save($now);
        if ($now['engine']===$new) interrupt('after-select');
    },
    'rebind'=>static function($expected,$next)use($observe,$new):void {
        $now=$observe();insist($now['intent']===$expected && !$now['active'],'stale_state');
        $now['intent']=$next;trace('rebind '.$next['engine_sha']);save($now);
        if ($next['engine_sha']===$new) interrupt('after-rebind');
    },
    'resume'=>static function($validation,$apply)use($observe,$new,$fault):void {
        $now=$observe();insist($now['engine']===$now['intent']['engine_sha'] && !$now['active'],'stale_state');
        trace('resume '.$now['engine']);
        if ($now['engine']===$new && $fault==='during-validation') {
            $now['job']['request_id']=$validation;$now['job']['state']='validating';save($now);
            interrupt('during-validation');
        }
        if ($now['engine']!==$new && $fault==='target-proof-and-restore') {
            $now['job']['request_id']=$validation;$now['job']['state']='failed';save($now);
            return;
        }
        $now['job']['request_id']=$apply;$now['job']['state']='confirmed';
        $now['active']=true;$now['intent']['source_request_id']=$apply;save($now);
        if ($now['engine']===$new) interrupt('after-target-confirm');
    },
];
$controller=new AsusSmartDnsEngineTransition($journal,$runtime);
try {
    $result=match ($command) {
        'start'=>$controller->start(str_repeat('a',32),'upgrade'),
        'undo'=>$controller->start(str_repeat('b',32),'rollback'),
        'recover'=>$controller->recover(),
    };
} catch (RuntimeException $error) {$result=['state'=>'error','code'=>$error->getMessage()];}
echo json_encode($result,JSON_THROW_ON_ERROR)."\n";
'''

OLD = 'e194cde4e8c98ded79af509e98d90512bc078e0397317af2b69155144c087caf'
NEW = 'e9b691acd8a3f41a99777aea10c89f7b18223350e0ab7fcb8faac473dc321345'


class SmartDnsActiveEngineTests(unittest.TestCase):
    def setUp(self):
        self.scratch = tempfile.TemporaryDirectory()
        self.addCleanup(self.scratch.cleanup)
        self.root = Path(self.scratch.name)

    def invoke(self, command, fault='', mode=''):
        p = subprocess.run([PHP, '-n', '-r', RUN, str(PUBLIC), str(self.root), command, fault, mode],
                           capture_output=True, text=True, timeout=15)
        self.assertEqual(p.returncode, 0, p.stdout + p.stderr)
        self.assertEqual(p.stderr, '')
        return json.loads(p.stdout)

    def kill_at(self, milestone):
        with subprocess.Popen([PHP, '-n', '-r', RUN, str(PUBLIC), str(self.root), 'start', milestone, ''],
                              stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True) as child:
            try:
                self.assertTrue(select.select([child.stdout], [], [], 10)[0], milestone)
                self.assertEqual(child.stdout.readline().strip(), milestone)
                self.assertEqual(self.invoke('recover'), {'state': 'error', 'code': 'busy'})
            finally:
                child.kill()
                child.wait(timeout=3)

    def assert_active(self, engine):
        state = json.loads((self.root / 'runtime.json').read_text())
        self.assertTrue(state['active'])
        self.assertEqual(state['engine'], engine)
        self.assertEqual(state['intent']['engine_sha'], engine)
        self.assertEqual(state['job']['request_id'], state['intent']['source_request_id'])
        self.assertEqual(state['job']['profile_hash'], state['intent']['profile_hash'])
        self.assertEqual(state['intent']['profile']['upstreams'][0]['label'], 'fixture DNS')
        receipt = self.root / 'engine-transition.json'
        self.assertEqual(receipt.stat().st_mode & 0o777, 0o600)
        self.assertEqual(list(self.root.glob('.engine-transition-*')), [])

    def test_both_directions_preserve_active_profile_and_idempotency(self):
        first = self.invoke('start')
        self.assertEqual(first['state'], 'committed')
        self.assert_active(NEW)
        trace = (self.root / 'trace').read_text()
        self.assertEqual(self.invoke('start'), first)
        self.assertEqual((self.root / 'trace').read_text(), trace)
        self.assertEqual(self.invoke('undo')['state'], 'committed')
        self.assert_active(OLD)

    def test_candidate_with_bad_dns_automatically_restores_prior_engine_and_profile(self):
        result = self.invoke('start', 'target-proof')
        self.assertEqual((result['state'], result['code']), ('restored', 'target_dns_unconfirmed'))
        self.assert_active(OLD)

    def test_native_persist_error_prevents_commit_and_restores_prior_engine(self):
        result = self.invoke('start', 'persist-target-error')
        self.assertEqual((result['state'], result['code']), ('restored', 'storage_unavailable'))
        self.assert_active(OLD)

    def test_visible_terminal_rename_requires_successful_directory_sync_to_acknowledge(self):
        result = self.invoke('start', 'journal-terminal-sync')
        self.assertEqual(result, {'state': 'error', 'code': 'storage_unavailable'})
        self.assertEqual(json.loads((self.root / 'engine-transition.json').read_text())['phase'], 'committed')
        self.assertEqual(self.invoke('recover', 'journal-terminal-sync'), result)
        self.assertEqual(self.invoke('recover')['state'], 'committed')
        self.assert_active(NEW)

    def test_previous_service_can_be_restarted_after_failed_recovery_validation(self):
        result = self.invoke('start', 'target-proof-and-restore')
        self.assertEqual(result['state'], 'restore_required')
        before = json.loads((self.root / 'runtime.json').read_text())
        self.assertEqual(before['engine'], OLD)
        self.assertFalse(before['active'])
        self.assertEqual(self.invoke('recover')['state'], 'restored')
        self.assert_active(OLD)

    def test_guard_does_not_replace_pointer_when_stock_dns_is_unavailable(self):
        result = self.invoke('start', 'stock-failed')
        self.assertEqual(result['state'], 'restore_required')
        self.assertNotIn('select ', (self.root / 'trace').read_text())
        self.assertEqual(self.invoke('recover')['state'], 'restored')
        self.assert_active(OLD)

    def test_corrupted_candidate_is_refused_before_any_native_write(self):
        result = self.invoke('start', 'bad-stage')
        self.assertEqual(result['state'], 'error')
        self.assertEqual((self.root / 'trace').read_text(), 'stage upgrade\n')
        self.assertFalse((self.root / 'engine-transition.json').exists())

    def test_interruption_restores_previous_version_across_each_durable_boundary(self):
        for milestone in ('after-stop', 'after-select', 'after-rebind', 'after-target-confirm'):
            with self.subTest(milestone=milestone), tempfile.TemporaryDirectory() as isolated:
                self.root = Path(isolated)
                self.kill_at(milestone)
                result = self.invoke('recover')
                self.assertEqual((result['state'], result['code']), ('restored', 'operation_interrupted'))
                self.assert_active(OLD)

    def test_pending_candidate_validator_leaves_stock_until_owned_worker_settles(self):
        self.kill_at('during-validation')
        pending = self.invoke('recover')
        self.assertEqual((pending['state'], pending['recovery_code']), ('restore_required', 'busy'))
        now = json.loads((self.root / 'runtime.json').read_text())
        self.assertEqual(now['engine'], NEW)
        self.assertFalse(now['active'])
        self.assertEqual(self.invoke('recover', mode='reset-validation')['state'], 'restored')
        self.assert_active(OLD)

    def test_cold_recovery_settles_only_its_confirmed_native_receipt(self):
        self.kill_at('after-target-confirm')
        self.assertEqual(self.invoke('recover', mode='cold-owned')['state'], 'restored')
        self.assertIn('cold ownership settled', (self.root / 'trace').read_text())
        self.assert_active(OLD)

    def test_cold_recovery_refuses_foreign_confirmed_native_receipt(self):
        self.kill_at('after-target-confirm')
        trace = (self.root / 'trace').read_text()
        pending = self.invoke('recover', mode='cold-foreign')
        self.assertEqual((pending['state'], pending['recovery_code']), ('restore_required', 'stale_state'))
        self.assertEqual((self.root / 'trace').read_text(), trace)

    def test_foreign_request_with_same_profile_cannot_authorize_recovery_writes(self):
        self.kill_at('after-select')
        trace = (self.root / 'trace').read_text()
        pending = self.invoke('recover', mode='foreign-job')
        self.assertEqual((pending['state'], pending['recovery_code']), ('restore_required', 'stale_state'))
        self.assertEqual((self.root / 'trace').read_text(), trace)

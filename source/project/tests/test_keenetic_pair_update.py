"""Signed pair selection and preparation; never installs a package or uses the LAN."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC

ARCHES = ('aarch64-3.10', 'mips-3.4', 'mipsel-3.4')
BRIDGE = '1.3.3+b111-3'
OLD_CORE = '1.3.3+community108-1'
FINAL = '1.4.2+b111-4'
CORE = '1.4.2+community111-1'


class KeeneticPairTests(unittest.TestCase):
    def test_exact_entware_solver_transcripts_and_only_its_identical_core_repeat(self):
        fixture = json.loads((PUBLIC.parents[2] / 'tests/fixtures/keenetic-opkg-plans.json').read_text())
        script = """require $argv[1].'/keenetic-pair-apply.php';$v=json_decode(stream_get_contents(STDIN),true);
$c=['previous_core_version'=>'1.3.3+community108-1','core_version'=>'1.4.2+community111-1',
'previous_version'=>'1.3.3+b111-3','package_version'=>'1.4.2+b111-4'];
try{NfqwsKeeneticPairApply::verifyPlan(['status'=>0,'output'=>$v['lines']],$c,$v['rollback']);echo 'accepted';}
catch(Throwable $e){echo $e->getMessage();}"""
        cases = [(name, value['lines'], value['rollback'], 'accepted') for name, value in fixture.items()]
        normal = fixture['upgrade']['lines']
        cases += [('fourth core', normal + [normal[0]], False, 'dependency_change'),
                  ('duplicate panel', normal[:2] + [normal[1]], False, 'dependency_change'),
                  ('early core repeat', [normal[0], normal[0], normal[1]], False, 'dependency_change'),
                  ('foreign package', normal + ['Installing unrelated (1.0) to root...'], False, 'dependency_change'),
                  ('foreign solver notice', ['Multiple packages (unrelated and unrelated) providing same name marked HOLD or PREFER. Using latest.'] + normal, False, 'dependency_change'),
                  ('notice overflow', ['Multiple packages (nfqws2-keenetic and nfqws2-keenetic) providing same name marked HOLD or PREFER. Using latest.'] * 17 + normal, False, 'dependency_change')]
        for name, lines, rollback, expected in cases:
            with self.subTest(name=name):
                result = subprocess.run([PHP, '-n', '-r', script, str(PUBLIC)], input=json.dumps({'lines': lines, 'rollback': rollback}), capture_output=True, text=True, timeout=10)
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual(result.stdout, expected)

    def test_pair_service_uses_the_reviewed_manual_actor_primitives(self):
        project = PUBLIC.parents[2]
        primitive = project / 'keenetic/pair-service.sh'
        self.assertTrue(primitive.exists(), 'Pair transaction needs the existing actor guards')
        manual = (project.parent / 'installer/install.sh').read_text()
        start = manual.index('file_hash() {', manual.index('keenetic_emit_worker()'))
        # The following per-firmware file inventory is installer data, not a process guard.
        end = manual.index("legacy_factory_paths=", start)
        self.assertIn('wait_for_engine_exit() {', manual[start:end])
        self.assertIn(manual[start:end], primitive.read_text(), 'Actor guards must match the reviewed manual worker')
    @classmethod
    def setUpClass(cls):
        cls.keys = tempfile.TemporaryDirectory()
        cls.addClassCleanup(cls.keys.cleanup)
        cls.key = Path(cls.keys.name) / 'key.pem'
        cls.pub = Path(cls.keys.name) / 'public.pem'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'RSA', '-pkeyopt',
                        'rsa_keygen_bits:3072', '-out', str(cls.key)], check=True, capture_output=True)
        subprocess.run(['openssl', 'pkey', '-in', str(cls.key), '-pubout', '-out', str(cls.pub)],
                       check=True, capture_output=True)

    def manifest(self, core_digest='a' * 64, panel_digest='b' * 64):
        return ''.join(f'{arch}\t{CORE}\t{core_digest}\t{FINAL}\t{panel_digest}\n' for arch in ARCHES)

    def sign(self, raw):
        return subprocess.run(['openssl', 'dgst', '-sha256', '-sign', str(self.key)],
                              input=raw.encode(), capture_output=True, check=True).stdout

    def candidate(self, raw=None, installed=BRIDGE, core=OLD_CORE, arch=ARCHES[-1], signed=None, legacy=False):
        raw = self.manifest() if raw is None else raw
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)
            (path / 'pairs').write_text(raw)
            (path / 'sig').write_bytes(self.sign(raw) if signed is None else signed)
            method = 'candidate' if legacy else 'pairCandidate'
            script = '''require $argv[1].'/keenetic-update-release.php';
try {$v=NfqwsKeeneticUpdateRelease::METHOD(file_get_contents($argv[2]),file_get_contents($argv[3]),
 file_get_contents($argv[4]),$argv[5],$argv[6]CORE);echo json_encode(['value'=>$v]);}
catch(RuntimeException $e){echo json_encode(['error'=>$e->getMessage()]);}'''
            script = script.replace('METHOD', method).replace('CORE', '' if legacy else ',$argv[7]')
            result = subprocess.run([PHP, '-n', '-r', script, str(PUBLIC), str(path / 'pairs'),
                                     str(path / 'sig'), str(self.pub), arch, installed, core],
                                    capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            return json.loads(result.stdout)

    def test_signed_pair_binds_core_and_panel_to_same_architecture_and_build(self):
        value = self.candidate()['value']
        self.assertEqual(value['format'], 'keenetic-pair-v2')
        self.assertEqual(value['package_version'], FINAL)
        self.assertEqual(value['core_version'], CORE)
        self.assertEqual(value['package']['filename'], f'nfqws2-keenetic-community_{FINAL}_mipsel-3.4.ipk')
        self.assertEqual(value['core_package']['filename'], f'nfqws2-keenetic_{CORE}_mipsel-3.4.ipk')
        self.assertEqual(value['package']['sha256'], 'b' * 64)
        self.assertEqual(value['core_package']['sha256'], 'a' * 64)
        self.assertEqual(value['revision'], hashlib.sha256(self.manifest().encode()).hexdigest())

    def test_current_pair_is_current_but_inconsistent_installed_core_is_rejected(self):
        self.assertIsNone(self.candidate(installed=FINAL, core=CORE)['value'])
        self.assertIn('error', self.candidate(installed=FINAL, core=OLD_CORE))
        self.assertIn('error', self.candidate(installed='1.3.3+b110-3'))
        self.assertIn('error', self.candidate(core='1.3.3'))
        self.assertIn('error', self.candidate(arch='x86_64'))

    def test_modern_release_changes_provider_and_authenticates_the_installed_rollback(self):
        old_core = '1.5.2+community112-1'
        old_panel = '1.5.2+b112-5'
        new_core = '1.6.1+community113-1'
        new_panel = '1.6.1+b113-4'
        old = self.manifest().replace(CORE, old_core).replace(FINAL, old_panel)
        new = self.manifest().replace(CORE, new_core).replace(FINAL, new_panel)
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp)
            (path / 'pairs').write_text(old)
            (path / 'sig').write_bytes(self.sign(old))
            script = """require $argv[1].'/keenetic-update-release.php';
try {
    $v=NfqwsKeeneticUpdateRelease::rollbackPair(file_get_contents($argv[2]),
        file_get_contents($argv[3]),'','',file_get_contents($argv[4]),$argv[5],$argv[6],$argv[7]);
    echo json_encode(['value'=>$v], JSON_THROW_ON_ERROR);
} catch (RuntimeException $error) {echo json_encode(['error'=>$error->getMessage()]);}"""
            for arch in ARCHES:
                with self.subTest(architecture=arch):
                    selected = self.candidate(new, installed=old_panel, core=old_core, arch=arch)['value']
                    self.assertEqual(selected['package_version'], new_panel)
                    self.assertEqual(selected['core_version'], new_core)
                    self.assertEqual(selected['previous_version'], old_panel)
                    self.assertEqual(selected['previous_core_version'], old_core)
                    result = subprocess.run(
                        [PHP, '-n', '-r', script, str(PUBLIC), str(path / 'pairs'), str(path / 'sig'),
                         str(self.pub), arch, old_panel, old_core],
                        capture_output=True, text=True, timeout=10,
                    )
                    self.assertEqual(result.returncode, 0, result.stderr)
                    rollback = json.loads(result.stdout)['value']
                    self.assertEqual(rollback['rollback_core']['filename'],
                                     f'nfqws2-keenetic_{old_core}_{arch}.ipk')
                    self.assertEqual(rollback['rollback_panel']['filename'],
                                     f'nfqws2-keenetic-community_{old_panel}_{arch}.ipk')
                    self.assertEqual(rollback['rollback_revision'], hashlib.sha256(old.encode()).hexdigest())

    def test_reduced_release_keeps_legacy_manifest_shape_and_declines_retired_target(self):
        raw = self.manifest().replace(CORE,'1.5.4+community129-1').replace(FINAL,'1.5.4+b129-5')
        installed = dict(installed='1.5.3+b128-5', core='1.5.3+community128-1')
        for arch in ['aarch64-3.10', 'mipsel-3.4']:
            candidate = self.candidate(raw, arch=arch, **installed)['value']
            self.assertEqual(candidate['build'],129)
            self.assertEqual(candidate['package']['family'],arch)
        self.assertIsNone(self.candidate(raw, arch='mips-3.4', **installed)['value'])
        partial = ''.join(row for row in raw.splitlines(True) if not row.startswith('mips-3.4'))
        self.assertEqual(self.candidate(partial, **installed)['error'],'invalid_manifest')
        self.assertEqual(self.candidate(raw, arch='mips-3.4', signed=self.sign(partial), **installed)['error'],'invalid_signature')

    def test_signed_malformed_or_mixed_pairs_are_rejected(self):
        raw = self.manifest()
        malformed = [raw.replace('\t', ' ', 1), raw.rstrip('\n'), raw + '\n',
                     raw + raw.splitlines(True)[0], ''.join(raw.splitlines(True)[:2]),
                     raw.replace('mipsel-3.4', '../mipsel-3.4'), raw.replace('mipsel-3.4', 'aarch64-3.10'),
                     raw.replace('a' * 64, 'A' * 64, 1),
                     raw.replace(CORE, '1.4.2+community112-1', 1),
                     raw.replace(FINAL, '1.4.2+b112-4', 1),
                     raw.replace(CORE, '1.4.1+community111-1'),
                     raw.replace(FINAL, '1.4.2+b111-3'),
                     raw.replace('a' * 64, 'b' * 64), raw + 'x' * 4096]
        for item in malformed:
            with self.subTest(raw=item[:70]):
                self.assertIn('error', self.candidate(raw=item))

    def test_tampering_is_rejected_before_selecting_any_package(self):
        signature = self.sign(self.manifest())
        self.assertIn('error', self.candidate(self.manifest().replace('b' * 64, 'c' * 64), signed=signature))

    def test_legacy_panel_manifest_behavior_is_preserved(self):
        raw = ''.join(f'{str(i) * 64}  nfqws2-keenetic-community_{BRIDGE}_{arch}.ipk\n'
                      for i, arch in enumerate(ARCHES, 1))
        self.assertEqual(self.candidate(raw, installed='1.3.3+b110-3', legacy=True)['value']['package_version'], BRIDGE)
        self.assertIsNone(self.candidate(raw, legacy=True)['value'])
        self.assertIn('error', self.candidate(raw.replace(BRIDGE, FINAL), installed='1.3.3+b110-3', legacy=True))

    def isolated_prepare(self, *, corrupt_core=False, core_arch='mipsel-3.4', legacy=False, tamper_core=False, recovery_checkpoint=None, slow_prepare=False, kill_prepare=False, unsafe_runtime=False, cleanup_runtime=False, partial_wrapper=False):
        if not shutil.which('bwrap'):
            self.skipTest('private mount/user/network namespace required')
        with tempfile.TemporaryDirectory() as temp:
            opt = Path(temp)
            public = opt / 'fixture-public'; public.mkdir()
            for source in PUBLIC.glob('*.php'):
                shutil.copyfile(source, public / source.name); (public / source.name).chmod(0o644)
            if partial_wrapper:
                staging = public / 'keenetic-pair-apply.php'
                staging.write_text(staging.read_text().replace("$store->writeFile($base.'/'.$name, $raw);chmod($root.'/'.$name, $mode);", "$store->writeFile($base.'/'.$name, $raw);chmod($root.'/'.$name, $mode);if($name==='worker.php')throw new RuntimeException('runtime_changed');"))
            (public / 'platform-profile.json').write_text('{"schema_version":1,"platform":"keenetic-entware"}\n')
            (public / 'platform-profile.json').chmod(0o644)
            public.chmod(0o755)
            helper = opt / 'lib/nfqws2-asus'; helper.mkdir(parents=True)
            shutil.copyfile(PUBLIC.parents[2] / 'keenetic/pair-service.sh', helper / 'keenetic-pair-service.sh')
            (helper / 'keenetic-pair-service.sh').chmod(0o644)
            for rel in ['bin', 'share/nfqws2-asus']:
                (opt / rel).mkdir(parents=True)
            shutil.copyfile(self.pub, opt / 'share/nfqws2-asus/update-release-key.pem')
            (opt / 'bin/busybox').symlink_to(shutil.which('busybox'))
            (opt / 'bin/php-cgi').symlink_to(PHP)
            (opt / 'share/nfqws-asus-web').symlink_to('/opt/fixture-public')
            shutil.copyfile(PUBLIC.parents[2] / 'keenetic/update-worker.php', helper / 'keenetic-update-worker.php')
            (helper / 'keenetic-update-worker.php').chmod(0o644)
            if slow_prepare or kill_prepare:
                # Simulate slow durable staging in the isolated copy; the real
                # HTTP coordinator, guardian, identity and status path remain intact.
                stage = public / 'keenetic-pair-apply.php'
                stage.write_text(stage.read_text().replace("$base = 'operations/'.$id.'/runtime';$root", "usleep(18000000);$base = 'operations/'.$id.'/runtime';$root", 1))
            core_blob, panel_blob = b'signed core fixture', b'signed panel fixture'
            core_hash, panel_hash = hashlib.sha256(core_blob).hexdigest(), hashlib.sha256(panel_blob).hexdigest()
            raw = self.manifest(core_hash, panel_hash)
            if legacy:
                raw = ''.join(f'{panel_hash}  nfqws2-keenetic-community_{BRIDGE}_{arch}.ipk\n' for arch in ARCHES)
            (opt / 'signed').write_text(raw)
            (opt / 'signature').write_bytes(self.sign(raw))
            pair_raw = self.manifest(core_hash, panel_hash)
            (opt / 'pair-signed').write_text(pair_raw)
            (opt / 'pair-signature').write_bytes(self.sign(pair_raw))
            (opt / 'core').write_bytes(core_blob + (b'corrupt' if corrupt_core else b''))
            (opt / 'panel').write_bytes(panel_blob)
            rollback = ''.join(f'{arch}\t{OLD_CORE}\t{core_hash}\t1.3.3+b110-3\t{panel_hash}\n' for arch in ARCHES)
            bridge = ''.join(f'{panel_hash}  nfqws2-keenetic-community_{BRIDGE}_{arch}.ipk\n' for arch in ARCHES)
            for name, value in [('rollback-keenetic-pairs.tsv', rollback), ('SHA256SUMS-keenetic.txt', bridge)]:
                (opt / name).write_text(value); (opt / (name + '.sig')).write_bytes(self.sign(value))
            panel_version = '1.3.3+b110-3' if legacy else BRIDGE
            opkg = opt / 'bin/opkg'
            opkg.write_text('''#!/bin/sh
if [ "$1" != status ]; then echo unexpected-mutation >> /opt/mutations; exit 99; fi
case "$2" in
nfqws2-keenetic-community) version='PANEL'; arch=mipsel-3.4;;
nfqws2-keenetic) version='1.3.3+community108-1'; arch='ARCH';;
*) exit 99;;
esac
printf 'Package: %s\nVersion: %s\nArchitecture: %s\nStatus: install ok installed\n' "$2" "$version" "$arch"
'''.replace('PANEL', panel_version).replace('ARCH', core_arch))
            opkg.chmod(0o755)
            manifest_name = 'SHA256SUMS-keenetic.txt' if legacy else 'keenetic-pairs.tsv'
            script = '''<?php
require PUBLIC.'/keenetic-update.php';
$store=new AsusUpdateStore();$store->directory('keenetic-release');
$store->writeFile('keenetic-release/MANIFEST',file_get_contents('/opt/signed'));
$store->writeFile('keenetic-release/MANIFEST.sig',file_get_contents('/opt/signature'));
$store->writeFile('keenetic-release/keenetic-pairs.tsv',file_get_contents('/opt/pair-signed'));
$store->writeFile('keenetic-release/keenetic-pairs.tsv.sig',file_get_contents('/opt/pair-signature'));
$store->writeFile('keenetic-release/COREHASH.ipk',file_get_contents('/opt/core'));
$store->writeFile('keenetic-release/PANELHASH.ipk',file_get_contents('/opt/panel'));
foreach(['rollback-keenetic-pairs.tsv','rollback-keenetic-pairs.tsv.sig','SHA256SUMS-keenetic.txt','SHA256SUMS-keenetic.txt.sig'] as $name)
 $store->writeFile('keenetic-release/'.$name,file_get_contents('/opt/'.$name));
$api=new NfqwsKeeneticUpdate($store);
if(RECOVERY!==null){$store->directory('operations/'.str_repeat('d',32));$store->writeFile('operations/'.str_repeat('d',32).'/quiesce.json',RECOVERY);}
try {
 $check=$api->check();
 if ($check['candidate']===null) {echo json_encode(['check'=>$check]);exit;}
 $start=microtime(true);$prepared=$api->prepare($check['candidate']['revision'],str_repeat('a',32));
 $initial=$prepared;$elapsed=microtime(true)-$start;$aliveAfter15=null;$phases=[];$killed=false;
 for($n=0;$n<1500&&$prepared['state']==='preparing';$n++){
  usleep(20000);$prepared=(new AsusUpdateDispatch($store))->status($prepared['id']);$phases[$prepared['phase']]=true;
  if(KILL&&!$killed&&$prepared['phase']==='validating'){$g=json_decode($store->readFile('operations/'.$prepared['id'].'/guard.json'),true);if(is_array($g['child']??null)&&AsusUpdateLifecycle::alive($g['child'])){NfqwsPlatform::run(['/bin/kill','-9',(string)$g['child']['pid']]);$killed=true;}}
  if(microtime(true)-$start>=16&&$aliveAfter15===null)$aliveAfter15=$prepared;
 }
 if($prepared['state']!=='prepared'){
  $partial=null;
  if(PARTIAL){require_once PUBLIC.'/keenetic-pair-apply.php';$runtime='/opt/lib/nfqws2-asus/keenetic-pair-runtimes/operations/'.$prepared['id'].'/runtime';
   $before=is_file($runtime.'/worker.php');file_put_contents($runtime.'/operator-note','KEEP');chmod($runtime.'/operator-note',0600);
   NfqwsKeeneticPairApply::pruneRuntime($store,$prepared['id']);
   $partial=['wrapper_existed'=>$before,'wrapper_removed'=>!file_exists($runtime.'/worker.php'),'foreign_kept'=>file_get_contents($runtime.'/operator-note')==='KEEP'];}
  echo json_encode(['initial'=>$initial,'prepared'=>$prepared,'elapsed'=>$elapsed,'killed'=>$killed,'partial'=>$partial]);exit;
 }
 require_once PUBLIC.'/keenetic-pair-apply.php';
 $id=$prepared['id'];$dir='operations/'.$id.'/';
 $candidate=json_decode($store->readFile($dir.'candidate.json'),true);
 $out=['initial'=>$initial,'elapsed'=>$elapsed,'alive_after15'=>$aliveAfter15,'phases'=>array_keys($phases),'prepared'=>$prepared,'candidate'=>$candidate,
       'panel_hash'=>hash_file('sha256',$store->path($dir.'package.ipk'))];
 if (($candidate['format']??null)==='keenetic-pair-v2') {
  $out['core_hash']=hash_file('sha256',$store->path($dir.'core-package.ipk'));
  $out['runtime']=NfqwsKeeneticPairApply::runtime($store,$id,$candidate);
  $out['launcher']=file_get_contents($out['runtime'].'/run.sh');
  $out['rollback_hash']=hash_file('sha256',$store->path($dir.'rollback/core.ipk'));
  if (TAMPER) {
   $candidate['core_package']['sha256']=str_repeat('f',64);
   $store->writeFile($dir.'candidate.json',json_encode($candidate));
   $store->claimApply($id,$check['candidate']['revision'],str_repeat('c',32));
   $api->install($id);$out['tampered']=$store->readOperation($id);
  }
 }
 if(CLEANUP){
  $runtime=$out['runtime'];file_put_contents($runtime.'/operator-note','KEEP');chmod($runtime.'/operator-note',0600);
  $other=dirname(dirname($runtime)).'/'.str_repeat('e',32).'/runtime';mkdir(dirname($other),0700);mkdir($other,0700);file_put_contents($other.'/sentinel','KEEP');
  $store->update($id,['state'=>'failed','code'=>'interrupted']);
  foreach(['b','c','d'] as $letter){$r=str_repeat($letter,64);$j=$store->reserve($r,str_repeat($letter,32),['revision'=>$r,'package_version'=>'1.4.2+b111-4']);$store->update($j['id'],['state'=>'failed','code'=>'interrupted']);}
  $out['cleanup']=['entry_removed'=>!file_exists($runtime.'/run.sh'),'foreign_kept'=>file_get_contents($runtime.'/operator-note')==='KEEP','other_kept'=>file_get_contents($other.'/sentinel')==='KEEP'];
 }
 echo json_encode($out);
} catch(RuntimeException $e){echo json_encode(['error'=>$e->getMessage(),'status'=>$store->status()]);}
'''.replace('PUBLIC', json.dumps('/opt/fixture-public')).replace('MANIFEST', manifest_name).replace('COREHASH', core_hash).replace('PANELHASH', panel_hash).replace('TAMPER', 'true' if tamper_core else 'false').replace('RECOVERY', json.dumps(recovery_checkpoint)).replace('KILL', 'true' if kill_prepare else 'false').replace('CLEANUP', 'true' if cleanup_runtime else 'false').replace('PARTIAL', 'true' if partial_wrapper else 'false')
            (opt / 'test.php').write_text(script)
            for directory in opt.rglob('*'):
                if directory.is_dir(): directory.chmod(0o755)
            if unsafe_runtime: (opt / 'lib').chmod(0o777)
            result = subprocess.run(['bwrap', '--unshare-user', '--uid', '0', '--gid', '0',
                                     '--unshare-net', '--unshare-pid', '--ro-bind', '/', '/',
                                     '--bind', str(opt), '/opt', '--proc', '/proc', '--dev', '/dev',
                                     '/bin/sh', '-c', '"$1" -n -f /opt/test.php; result=$?; exit "$result"',
                                     'fixture', PHP], capture_output=True, text=True, timeout=40)
            if result.returncode and result.stderr.startswith('bwrap:'):
                self.skipTest(result.stderr.strip())
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertFalse((opt / 'mutations').exists(), 'Preparation must never ask opkg to install')
            return json.loads(result.stdout)

    def test_interrupted_wrapper_staging_prunes_only_indexed_owned_files(self):
        value = self.isolated_prepare(partial_wrapper=True)
        self.assertEqual(value['prepared']['state'], 'failed', value)
        self.assertEqual(value['partial'], {'wrapper_existed': True, 'wrapper_removed': True, 'foreign_kept': True})

    def test_detached_pair_launcher_disables_php_implicit_execution_deadline(self):
        value = self.isolated_prepare()
        self.assertIn('-d max_execution_time=0', value['launcher'])
        self.assertIn('-d max_input_time=-1', value['launcher'])

    def test_runtime_requires_trusted_library_parents(self):
        value = self.isolated_prepare(unsafe_runtime=True)
        self.assertEqual(value['prepared']['state'], 'failed', value)

    def test_runtime_rotation_prunes_only_its_indexed_files(self):
        value = self.isolated_prepare(cleanup_runtime=True)
        self.assertEqual(value['cleanup'], {'entry_removed': True, 'foreign_kept': True, 'other_kept': True})

    def test_killed_prepare_is_interrupted_without_any_opkg_mutation(self):
        value = self.isolated_prepare(kill_prepare=True)
        self.assertTrue(value['killed'], value)
        self.assertEqual(value['prepared']['state'], 'interrupted', value)
        self.assertEqual(value['prepared']['code'], 'interrupted', value)

    def test_preparation_returns_before_copying_and_survives_status_after_15_seconds(self):
        value = self.isolated_prepare(slow_prepare=True)
        self.assertEqual(value['initial']['state'], 'preparing', value)
        self.assertLess(value['elapsed'], 3, value)
        self.assertEqual(value['alive_after15']['state'], 'preparing', value)
        self.assertEqual(value['prepared']['state'], 'prepared', value)
        self.assertIn('validating', value['phases'])

    def test_orphaned_or_malformed_checkpoint_blocks_new_preparation(self):
        for raw in ['{', '{}', '{"schema":"keenetic-pair-v1","phase":"unknown"}']:
            with self.subTest(raw=raw):
                value = self.isolated_prepare(recovery_checkpoint=raw)
                self.assertEqual(value['error'], 'recovery_required')
                self.assertIsNone(value['status']['active'])

    def test_prepare_copies_signed_pair_rollback_archives_and_verified_runtime(self):
        value = self.isolated_prepare()
        self.assertIn('prepared', value)
        self.assertEqual(value['prepared']['state'], 'prepared')
        self.assertEqual(value['panel_hash'], hashlib.sha256(b'signed panel fixture').hexdigest())
        self.assertEqual(value['core_hash'], hashlib.sha256(b'signed core fixture').hexdigest())
        self.assertEqual(value['candidate']['previous_core_version'], OLD_CORE)
        self.assertTrue(value['runtime'].startswith('/opt/lib/nfqws2-asus/keenetic-pair-runtimes/operations/'))
        self.assertTrue(value['runtime'].endswith('/runtime'))
        self.assertEqual(value['rollback_hash'], value['core_hash'])

    def test_bad_core_hash_or_installed_architecture_prevents_preparation(self):
        for kwargs in [{'corrupt_core': True}, {'core_arch': 'aarch64-3.10'}]:
            with self.subTest(kwargs=kwargs):
                value = self.isolated_prepare(**kwargs)
                self.assertIn('error', value)
                self.assertIsNone(value['status']['active'])

    def test_prepared_identity_binds_core_hash_before_worker_can_mutate(self):
        value = self.isolated_prepare(tamper_core=True)
        self.assertEqual(value['tampered']['state'], 'failed')
        self.assertEqual(value['tampered']['code'], 'stale_revision')

    def test_legacy_panel_still_prepares_without_a_core_upgrade(self):
        value = self.isolated_prepare(legacy=True)
        self.assertEqual(value['prepared']['state'], 'prepared')
        self.assertNotIn('core_package', value['candidate'])
        self.assertNotIn('format', value['candidate'])


if __name__ == '__main__':
    unittest.main()

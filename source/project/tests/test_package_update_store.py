import concurrent.futures
import fcntl
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import unittest
from test_dpi_normalize import PHP, PUBLIC
PUBLIC=Path(os.environ.get('UPDATE_STORE_TEST_PUBLIC',PUBLIC))


class PackageUpdateStoreTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory();self.addCleanup(self.tmp.cleanup)
        self.base = Path(self.tmp.name);self.root = self.base/'state'

    def call(self, commands, owner=None):
        code = '''if(!is_file($argv[1].'/update-store.php')){echo json_encode(['error'=>'missing_store']);exit;}
        require $argv[1].'/update-store.php';try{$s=new AsusUpdateStore($argv[2],(int)$argv[3]);$out=[];$last=null;
        foreach(json_decode(stream_get_contents(STDIN),true) as $c){$a=$c[1];foreach($a as &$v)if($v==='LAST')$v=$last;unset($v);
        $v=$s->{$c[0]}(...$a);if($c[0]==='reserve')$last=$v['id'];$out[]=$v;}echo json_encode($out);
        }catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}'''
        r = subprocess.run([PHP,'-n','-r',code,str(PUBLIC),str(self.root),str(os.getuid() if owner is None else owner)],
                           input=json.dumps(commands),capture_output=True,text=True,timeout=10)
        self.assertEqual(r.returncode,0,r.stderr);self.assertEqual(r.stderr,'');return json.loads(r.stdout)

    def reserve(self, n=1, revision='a'*64):
        return ['reserve',[revision,f'{n:032x}',{'revision':revision,'package_version':'1.3.1-asus6+b11'}]]

    def dispatch_status(self, job):
        code = """require $argv[1].'/update-dispatch.php';
        $s=new AsusUpdateStore($argv[2],(int)$argv[3]);
        echo json_encode((new AsusUpdateDispatch($s))->status($argv[4]),JSON_THROW_ON_ERROR);"""
        p = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC), str(self.root), str(os.getuid()), job],
                           capture_output=True, text=True, timeout=5)
        self.assertEqual(p.returncode, 0, (p.stdout, p.stderr))
        return json.loads(p.stdout)

    def test_status_does_not_interrupt_active_console_download_after_launch_grace(self):
        job = self.call([self.reserve()])[0]['id']
        index = self.root / 'operations.json'
        data = json.loads(index.read_text())
        data['operations'][job]['created_uptime'] -= 30
        data['operations'][job]['phase'] = 'downloading'
        index.write_text(json.dumps(data))
        # SSH preparation owns work.lock but does not have a detached guardian.
        path = self.root / 'operations' / job / 'work.lock'
        with path.open('xb') as lock:
            path.chmod(0o600)
            fcntl.flock(lock, fcntl.LOCK_EX)
            self.assertEqual(self.dispatch_status(job)['state'], 'preparing')
            self.assertEqual(json.loads(index.read_text()), data)
            self.assertEqual(self.call([['update', [job, {'state':'prepared'}]]])[0]['state'], 'prepared')
        self.assertEqual(self.dispatch_status(job)['state'], 'prepared')

    def test_status_detects_abandoned_preparation_once_the_worker_exits(self):
        job = self.call([self.reserve()])[0]['id']
        index = self.root / 'operations.json'
        data = json.loads(index.read_text())
        data['operations'][job]['prepare_launch_uptime'] = data['operations'][job]['created_uptime'] - 30
        index.write_text(json.dumps(data))
        path = self.root / 'operations' / job / 'work.lock'
        path.touch(mode=0o600)
        result = self.dispatch_status(job)
        self.assertEqual((result['state'], result['code']), ('interrupted', 'interrupted'))
        with path.open('r+b') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)

    def test_only_snapshot_journals_accept_the_larger_bounded_payload(self):
        job=self.call([self.reserve()])[0]['id'];raw='x'*150000
        name='operations/'+job+'/original-settings.json'
        self.assertIsInstance(self.call([['writeFile',[name,raw]]]),list)
        self.assertEqual(self.call([['readFile',[name]]]),[raw])
        self.assertEqual(self.call([['writeFile',['unrelated.json',raw]]]),{'error':'output_limit'})
    def test_rotation_prunes_large_profile_backup_and_preserves_unknown_files(self):
        import hashlib
        job=self.call([self.reserve()])[0]['id'];backup=self.root/'operations'/job/'backup';backup.mkdir(mode=0o700);files={}
        for n in range(600):
            name='etc/nfqws2/device-profiles/saved-0123456789abcdef/lists/'+str(n).zfill(3)+'x'*100
            p=backup/name;p.parent.mkdir(parents=True,exist_ok=True);p.write_bytes(b'X');p.chmod(0o644);files[name]={'mode':0o644,'size':1,'sha256':hashlib.sha256(b'X').hexdigest()}
        raw=json.dumps({'files':files,'total':600});self.assertGreater(len(raw),131072)
        index=backup/'snapshot.json';index.write_text(raw);index.chmod(0o600);note=backup/'operator-note';note.write_text('KEEP')
        self.call([['update',[job,{'state':'failed','code':'download_hash'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertFalse(index.exists());self.assertEqual(note.read_text(),'KEEP');self.assertFalse(any((backup/name).exists()for name in files))
    def test_same_pair_is_idempotent_and_second_active_request_is_busy(self):
        r=self.call([self.reserve(),self.reserve()]);self.assertIsInstance(r,list)
        self.assertEqual(r[0]['id'],r[1]['id']);self.assertEqual(r[0]['state'],'preparing')
        self.assertEqual(self.call([self.reserve(2)]),{'error':'busy'})
        self.assertEqual(self.call([self.reserve(revision='b'*64)]),{'error':'request_conflict'})

    def test_worker_read_and_completion_survive_brief_status_journal_contention(self):
        job=self.call([self.reserve()])[0]['id']
        for command in [['readOperation',[job]],['update',[job,{'state':'prepared'}]]]:
            with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
                with (self.root/'control.lock').open('r+b') as lock:
                    fcntl.flock(lock,fcntl.LOCK_EX);future=pool.submit(self.call,[command]);time.sleep(.2)
                value=future.result(timeout=4)
            self.assertIsInstance(value,list,value)
    def test_retry_lock_never_repeats_a_callback_that_already_entered(self):
        code="require $argv[1].'/update-store.php';$s=new AsusUpdateStore($argv[2],(int)$argv[3]);$n=0;if(!method_exists($s,'withRetryLock')){echo 'missing';exit;}try{$s->withRetryLock(function()use(&$n){$n++;throw new RuntimeException('busy');});}catch(Throwable $e){}echo $n;"
        r=subprocess.run([PHP,'-n','-r',code,str(PUBLIC),str(self.root),str(os.getuid())],capture_output=True,text=True,timeout=5)
        self.assertEqual(r.returncode,0,r.stderr);self.assertEqual(r.stdout,'1')
    def test_reservation_is_serialized_across_processes(self):
        self.call([['status',[]]])
        with concurrent.futures.ThreadPoolExecutor(max_workers=5) as pool:
            results=list(pool.map(lambda n:self.call([self.reserve(n)]),range(1,6)))
        self.assertEqual(sum(isinstance(x,list) for x in results),1,results)
        self.assertEqual(sum(x=={'error':'busy'} for x in results),4,results)

    def test_atomic_state_and_artifacts_are_private_and_unknown_file_survives_rotation(self):
        first=self.call([self.reserve(),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertIsInstance(first,list)
        folder=self.root/'operations'/first[0]['id'];foreign=folder/'operator-note';foreign.write_text('KEEP')
        for n in [2,3,4]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        status=self.call([['status',[]]])[0]
        self.assertEqual(len(status['history']),2);self.assertIsNone(status['active'])
        self.assertEqual(foreign.read_text(),'KEEP')
        self.assertEqual(self.root.stat().st_mode&0o777,0o700)
        for p in self.root.glob('*.json'):self.assertEqual(p.stat().st_mode&0o777,0o600)
        self.assertEqual(folder.stat().st_mode&0o777,0o700)

    def test_original_failure_survives_recovery_and_final_finished_phase(self):
        job=self.call([self.reserve(),['update',['LAST',{'state':'prepared'}]],['update',['LAST',{'state':'applying','phase':'backing_up'}]]])[-1]['id']
        self.assertIsInstance(self.call([['failure',[job,'insufficient_space']]]),list)
        self.call([['update',[job,{'phase':'verifying'}]],['failure',[job,'core_start_failed']]])
        value=self.call([['update',[job,{'state':'failed','code':'recovery_required','phase':'finished'}]]])[0]
        self.assertEqual(value['failure_phase'],'backing_up');self.assertEqual(value['failure_code'],'insufficient_space');self.assertEqual(value['code'],'recovery_required')
    def test_terminal_failure_captures_previous_step_before_finished_patch(self):
        value=self.call([self.reserve(),['update',['LAST',{'phase':'checking_package'}]],['update',['LAST',{'state':'failed','phase':'finished','code':'download_hash'}]]])[-1]
        self.assertEqual(value.get('failure_phase'),'checking_package');self.assertEqual(value.get('failure_code'),'download_hash')
    def test_failure_before_download_records_settings_check_stage(self):
        value=self.call([self.reserve(),['update',['LAST',{'state':'failed','code':'settings_changed'}]]])[-1]
        self.assertEqual(value.get('failure_phase'),'checking_settings')
        self.assertEqual(value.get('failure_code'),'settings_changed')
    def test_reboot_reconciliation_retains_the_last_known_failure_stage(self):
        self.call([self.reserve(),['update',['LAST',{'phase':'downloading'}]],['reconcile',['different-boot',0]]])
        value=self.call([['status',[]]])[0]['history'][0]
        self.assertEqual(value.get('failure_phase'),'downloading');self.assertEqual(value.get('failure_code'),'interrupted')

    def test_rotation_reclaims_the_own_apply_budget_record(self):
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job
        record=folder/'apply-budget.json';record.write_text('{"seconds":749,"durable_files":364,"fsync_seconds":0.863}');record.chmod(0o600)
        self.call([['update',[job,{'state':'failed','code':'timed_out'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertFalse(record.exists());self.assertFalse(folder.exists())

    def test_rotation_removes_only_manifest_owned_backup_files(self):
        import hashlib
        first=self.call([self.reserve()]);self.assertIsInstance(first,list);job=first[0]['id']
        backup=self.root/'operations'/job/'backup';backup.mkdir(mode=0o700)
        own=backup/'owned.conf';own.write_text('PRIVATE');own.chmod(0o600)
        unknown=backup/'operator-note';unknown.write_text('KEEP')
        manifest={'files':{'owned.conf':{'mode':0o600,'size':7,'sha256':hashlib.sha256(b'PRIVATE').hexdigest()}},'total':7}
        index=backup/'snapshot.json';index.write_text(json.dumps(manifest));index.chmod(0o600)
        self.call([['update',[job,{'state':'failed','code':'download_hash'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertFalse(own.exists());self.assertEqual(unknown.read_text(),'KEEP')

    def test_rotation_reclaims_interrupted_native_copy_and_retains_unknown_files(self):
        import resource
        from test_package_update_guard import NATIVE
        if not NATIVE.is_file():self.skipTest('native PHP fixture required')
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job
        system=self.base/'system';source=system/'etc/nfqws2/nfqws2.conf';source.parent.mkdir(parents=True)
        source.write_bytes(b'private config\n'*32768);source.chmod(0o600)
        # Exercise the full existing settings-file bound: its staging plan also
        # owns the two final JSON manifests before either can be published.
        for n in range(510):
            extra=source.parent/f'small-{n:03}.conf';extra.write_bytes(b'x');extra.chmod(0o600)
        backup=folder/'backup'
        def short_file_limit():resource.setrlimit(resource.RLIMIT_FSIZE,(131072,131072))
        code='require $argv[1]."/openwrt-update-snapshot.php";NfqwsOpenWrtUpdateSnapshot::capture($argv[2],$argv[3],(int)$argv[4]);'
        interrupted=subprocess.run([str(NATIVE),'-n','-r',code,str(PUBLIC),str(backup),str(system),str(os.getuid())],capture_output=True,text=True,preexec_fn=short_file_limit,timeout=5)
        self.assertNotEqual(interrupted.returncode,0)
        partial=backup/'etc/nfqws2/nfqws2.conf';self.assertTrue(partial.exists());self.assertLess(partial.stat().st_size,source.stat().st_size)
        staging=backup/'staging.json';self.assertTrue(staging.exists(),'interrupted copy must already have a protected cleanup index')
        index=json.loads(staging.read_text());self.assertIn('etc/nfqws2/nfqws2.conf',index['files'])
        self.assertEqual(len(index['files']),513)
        note=backup/'operator-note';note.write_text('KEEP')
        outside=self.base/'outside';outside.write_text('KEEP OUTSIDE');link=backup/'operator-link';link.symlink_to(outside)
        self.call([['update',[job,{'state':'failed','code':'insufficient_space'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertFalse(partial.exists());self.assertFalse(staging.exists())
        self.assertEqual(note.read_text(),'KEEP');self.assertTrue(link.is_symlink());self.assertEqual(outside.read_text(),'KEEP OUTSIDE')

    def test_native_staging_cleanup_keeps_indexed_links_and_oversized_files(self):
        import hashlib
        job=self.call([self.reserve()])[0]['id'];backup=self.root/'operations'/job/'backup';backup.mkdir(mode=0o700)
        partial=backup/'partial.conf';partial.write_bytes(b'part');partial.chmod(0o600)
        changed=backup/'too-large.conf';changed.write_bytes(b'longer owner data');changed.chmod(0o600)
        outside=self.base/'outside';outside.write_text('KEEP');linked=backup/'linked.conf';linked.symlink_to(outside)
        files={name:{'mode':0o600,'size':8,'sha256':hashlib.sha256(b'complete').hexdigest()}for name in ['partial.conf','too-large.conf','linked.conf']}
        staging=backup/'staging.json';staging.write_text(json.dumps({'files':files}));staging.chmod(0o600)
        self.call([['update',[job,{'state':'failed','code':'insufficient_space'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertFalse(partial.exists());self.assertEqual(changed.read_bytes(),b'longer owner data');self.assertTrue(linked.is_symlink());self.assertEqual(outside.read_text(),'KEEP')

    def test_native_backup_cleanup_keeps_operation_root_and_backup_targets_distinct(self):
        import hashlib
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job;backup=folder/'backup';backup.mkdir(mode=0o700)
        copied=backup/'owned.conf';copied.write_bytes(b'part');copied.chmod(0o600)
        staging=backup/'staging.json';staging.write_text(json.dumps({'files':{'owned.conf':{'mode':0o600,'size':8,'sha256':hashlib.sha256(b'complete').hexdigest()}}}));staging.chmod(0o600)
        # These are reserved operation-root names, but remain unknown operator
        # files when placed inside the separate backup directory.
        for name in ['manager.log','package.ipk']:
            path=backup/name;path.write_text('KEEP BACKUP NOTE');path.chmod(0o600)
        names=['package.ipk','manager.log','original-settings.json','quiesced-settings.json']
        for name in names:
            path=folder/name;path.write_text('private operation artifact');path.chmod(0o600)
        self.call([['update',[job,{'state':'failed','code':'insufficient_space'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        for name in names:self.assertFalse((folder/name).exists(),name)
        self.assertFalse((folder/'candidate.json').exists());self.assertFalse(copied.exists());self.assertFalse(staging.exists())
        for name in ['manager.log','package.ipk']:self.assertEqual((backup/name).read_text(),'KEEP BACKUP NOTE')

    def test_rotation_retains_unresolved_preinstall_checkpoint_and_final_settings(self):
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job
        for relative in ['quiesce.json','service-state/runtime.conf','quiesced-backup/etc/nfqws2/nfqws2.conf']:
            path=folder/relative;path.parent.mkdir(parents=True,exist_ok=True);path.write_text('{"phase":"stopped"}' if relative=='quiesce.json' else 'PRESERVE');path.chmod(0o600)
        self.call([['update',[job,{'state':'interrupted','code':'recovery_required'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertTrue((folder/'quiesce.json').exists());self.assertEqual((folder/'service-state/runtime.conf').read_text(),'PRESERVE');self.assertEqual((folder/'quiesced-backup/etc/nfqws2/nfqws2.conf').read_text(),'PRESERVE')
    def test_rotation_prunes_only_indexed_restored_checkpoint_and_quiesced_backup(self):
        import hashlib
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job
        for directory,index in [('service-state','cleanup-index.json'),('quiesced-backup','snapshot.json')]:
            path=folder/directory;path.mkdir(mode=0o700);file=path/'runtime.conf';file.write_bytes(b'ACTIVE');file.chmod(0o600);(path/'operator-note').write_text('KEEP')
            raw={'files':{'runtime.conf':{'mode':0o600,'size':6,'sha256':hashlib.sha256(b'ACTIVE').hexdigest()}}};file=path/index;file.write_text(json.dumps(raw));file.chmod(0o600)
        file=folder/'quiesce.json';file.write_text('{"phase":"restored"}');file.chmod(0o600)
        self.call([['update',[job,{'state':'failed','code':'insufficient_space'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        for directory in ['service-state','quiesced-backup']:
            self.assertFalse((folder/directory/'runtime.conf').exists());self.assertEqual((folder/directory/'operator-note').read_text(),'KEEP')
        self.assertFalse((folder/'quiesce.json').exists())
    def test_rotation_reclaims_only_sealed_streaming_settings_copies(self):
        job = self.call([self.reserve()])[0]['id']
        backup = self.root / 'operations' / job / 'quiesced-backup'
        backup.mkdir(mode=0o700)
        code = """
        require $argv[1].'/update-settings-index.php';
        $files=[];
        foreach (['config','linked'] as $name) {
            $files['etc/nfqws2/'.$name]=['mode'=>0600,'size'=>5,
                'sha256'=>hash('sha256','saved'),'uid'=>(int)$argv[3],'gid'=>getmygid()];
        }
        AsusUpdateSettingsIndex::write($argv[2],$files,[],(int)$argv[3]);
        AsusUpdateSettingsIndex::commit($argv[2],(int)$argv[3]);
        """
        run = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC), str(backup), str(os.getuid())],
                             capture_output=True, text=True, timeout=10)
        self.assertEqual(run.returncode, 0, run.stdout + run.stderr)
        owned = backup / 'etc/nfqws2/config'
        owned.parent.mkdir(mode=0o700, parents=True)
        owned.write_bytes(b'saved')
        owned.chmod(0o600)
        note = backup / 'operator-note'
        note.write_bytes(b'KEEP')
        link = owned.parent / 'linked'
        link.symlink_to(note)
        self.call([['update', [job, {'state': 'failed', 'code': 'insufficient_space'}]]])
        for n in [2, 3]:
            self.call([self.reserve(n), ['update', ['LAST', {'state': 'failed', 'code': 'download_hash'}]]])
        self.assertFalse(owned.exists())
        self.assertTrue(link.is_symlink())
        self.assertEqual(note.read_bytes(), b'KEEP')
        self.assertTrue((backup / 'snapshot-v2.json').is_file())

    def test_rotation_reclaims_only_predeclared_partial_rollback_snapshot(self):
        import hashlib
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job
        rollback=folder/'rollback';rollback.mkdir(mode=0o700)
        partial=rollback/'package.ipk';partial.write_bytes(b'partial');partial.chmod(0o600)
        note=rollback/'operator-note';note.write_text('KEEP')
        index=rollback/'staging.json';index.write_text(json.dumps({'files':{'package.ipk':{'mode':0o600,'size':100,'sha256':hashlib.sha256(b'complete').hexdigest()}}}));index.chmod(0o600)
        self.call([['update',[job,{'state':'interrupted','code':'interrupted'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertFalse(partial.exists());self.assertFalse(index.exists());self.assertEqual(note.read_text(),'KEEP')

    def test_rotation_prunes_only_indexed_rollback_bytes_and_keeps_operator_note(self):
        import hashlib
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job
        rollback=folder/'rollback';rollback.mkdir(mode=0o700)
        own=rollback/'package.ipk';own.write_bytes(b'old sealed payload');own.chmod(0o600)
        note=rollback/'operator-note';note.write_text('KEEP')
        index=rollback/'cleanup-index.json';index.write_text(json.dumps({'files':{'package.ipk':{'mode':0o600,'size':18,'sha256':hashlib.sha256(b'old sealed payload').hexdigest()}}}));index.chmod(0o600)
        names=['rollback-opkg.log','rollback-verify.log','rollback-finalized.json','rollback-result.json','rollback-failure.json','rollback-finalize-error.json','update-failure.json','web-started.json','services-stopped.json','dns-resume.json','dns-resume-quiesced-before.json','dns-resume-quiesced-after.json']
        for name in names:p=folder/name;p.write_text('{}');p.chmod(0o600)
        self.call([['update',[job,{'state':'failed','code':'update_rolled_back'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertFalse(own.exists());self.assertFalse(index.exists());self.assertEqual(note.read_text(),'KEEP')
        for name in names:self.assertFalse((folder/name).exists(),name)

    def test_rotation_reclaims_killed_recovery_spool_and_retained_opkg_log(self):
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job
        for name in ['recovery-data.gz','opkg.log']:
            path=folder/name;path.write_bytes(b'partial private recovery data');path.chmod(0o600)
        note=folder/'operator-note';note.write_text('KEEP')
        self.call([['update',[job,{'state':'interrupted','code':'interrupted'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        for name in ['recovery-data.gz','opkg.log']:self.assertFalse((folder/name).exists(),name)
        self.assertEqual(note.read_text(),'KEEP')

    def test_rotation_reclaims_native_archives_journals_and_only_unchanged_scoped_keys(self):
        import hashlib
        job=self.call([self.reserve()])[0]['id'];folder=self.root/'operations'/job
        names=['package.apk','native-preflight.json','quiesced.json','apk-commit.json','original-payload.json','manager.log']
        for name in names:
            p=folder/name;p.write_text('{}');p.chmod(0o600)
        ring=folder/'apk-keys-prepare';ring.mkdir(mode=0o700);files={}
        for name,raw in [('feed@openwrt.pem',b'original-key'),('edited.pem',b'original-key')]:
            p=ring/name;p.write_bytes(raw);p.chmod(0o600);files[name]={'mode':0o600,'size':len(raw),'sha256':hashlib.sha256(raw).hexdigest()}
        index=ring/'keys-index.json';index.write_text(json.dumps({'files':files}));index.chmod(0o600)
        (ring/'edited.pem').write_bytes(b'operator-edit');(ring/'operator-note').write_text('KEEP')
        partial=folder/'apk-keys-apply';partial.mkdir(mode=0o700);p=partial/'own.pem';p.write_bytes(b'part');p.chmod(0o600)
        p=partial/'staging.json';p.write_text(json.dumps({'files':{'own.pem':{'mode':0o600,'size':10,'sha256':hashlib.sha256(b'full bytes').hexdigest()}}}));p.chmod(0o600)
        self.call([['update',[job,{'state':'failed','code':'download_hash'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        for name in names:self.assertFalse((folder/name).exists(),name)
        self.assertFalse((ring/'feed@openwrt.pem').exists());self.assertFalse(index.exists());self.assertEqual((ring/'edited.pem').read_bytes(),b'operator-edit');self.assertEqual((ring/'operator-note').read_text(),'KEEP');self.assertFalse(partial.exists())

    def test_symlink_and_foreign_owner_refused_without_touching_target(self):
        self.call([['status',[]]])
        outside=self.base/'outside';outside.write_text('KEEP')
        (self.root/'operations.json').unlink();(self.root/'operations.json').symlink_to(outside)
        self.assertEqual(self.call([['status',[]]]),{'error':'invalid_state'});self.assertEqual(outside.read_text(),'KEEP')
        self.assertEqual(self.call([['status',[]]],owner=os.getuid()+1),{'error':'invalid_state'})

    def test_invalid_id_and_state_transition_are_rejected(self):
        self.assertEqual(self.call([['readOperation',['../../outside']]]),{'error':'invalid_request'})
        self.assertEqual(self.call([self.reserve(),['update',['LAST',{'state':'succeeded'}]]]),{'error':'invalid_transition'})
        self.call([['update',[self.call([self.reserve()])[0]['id'],{'state':'failed','code':'download_hash'}]]])
        self.assertEqual(self.call([['update',[self.call([self.reserve()])[0]['id'],{'state':'applying'}]]]),{'error':'invalid_transition'})

    def test_boot_change_marks_active_interrupted_but_keeps_backup(self):
        result=self.call([self.reserve()]);self.assertIsInstance(result,list)
        job=result[0];self.call([['writeFile',['operations/'+job['id']+'/snapshot.json','{"PRIVATE":"BACKUP"}']]])
        status=self.call([['reconcile',['changed-boot',1]],['status',[]]])[-1]
        self.assertIsNone(status['active']);self.assertEqual(status['history'][0]['state'],'interrupted')
        self.assertIn('BACKUP',(self.root/'operations'/job['id']/'snapshot.json').read_text())

    def test_unchanged_status_poll_does_not_rewrite_flash_journal(self):
        self.assertIsInstance(self.call([self.reserve()]),list)
        journal=self.root/'operations.json';before=journal.stat()
        for _ in range(3):self.call([['reconcile',[Path('/proc/sys/kernel/random/boot_id').read_text().strip(),float(Path('/proc/uptime').read_text().split()[0])]],['status',[]]])
        self.assertEqual(journal.stat().st_ino,before.st_ino)
        self.assertEqual(journal.stat().st_mtime_ns,before.st_mtime_ns)

    def test_lock_recovers_after_killed_owner_and_does_not_unlink_foreign_lock(self):
        self.call([['status',[]]])
        code='''require $argv[1].'/update-store.php';$s=new AsusUpdateStore($argv[2],(int)$argv[3]);
        $s->withLock(function()use($argv){file_put_contents($argv[2].'/entered','1');sleep(10);});'''
        p=subprocess.Popen([PHP,'-n','-r',code,str(PUBLIC),str(self.root),str(os.getuid())],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
        try:
            import time
            end=time.monotonic()+2
            while not (self.root/'entered').exists() and time.monotonic()<end:time.sleep(.01)
            self.assertTrue((self.root/'entered').exists())
            self.assertEqual(self.call([self.reserve()]),{'error':'busy'})
            p.kill();p.communicate(timeout=2)
            self.assertIsInstance(self.call([self.reserve()]),list)
            self.assertTrue((self.root/'control.lock').is_file())
        finally:
            if p.poll() is None:p.kill();p.communicate()

    def test_exec_child_cannot_keep_updater_mutation_lease_alive(self):
        code='''require $argv[1].'/update-store.php';$s=new AsusUpdateStore($argv[2],(int)$argv[3]);$f=$s->lease('apply.lock');
        $p=proc_open(['/bin/sleep','1'],[0=>['file','/dev/null','r'],1=>['file','/dev/null','a'],2=>['file','/dev/null','a']],$pipes);$child=proc_get_status($p)['pid'];
        fclose($f);echo "released ".$child."\\n";flush();proc_close($p);'''
        p=subprocess.Popen([PHP,'-n','-r',code,str(PUBLIC),str(self.root),str(os.getuid())],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
        try:
            words=p.stdout.readline().strip().split();self.assertEqual(words[0],'released');child=int(words[1]);deadline=time.monotonic()+.7
            while time.monotonic()<deadline:
                try:
                    if Path(f'/proc/{child}/exe').resolve()==Path('/bin/sleep').resolve():break
                except FileNotFoundError:pass
                time.sleep(.005)
            else:self.fail('controlled child did not reach exec boundary')
            with (self.root/'apply.lock').open('r+') as lease:
                try:fcntl.flock(lease,fcntl.LOCK_EX|fcntl.LOCK_NB)
                except BlockingIOError:self.fail('exec child inherited the update lease and kept mutations locked')
            out,err=p.communicate(timeout=2);self.assertEqual(p.returncode,0,err);self.assertEqual(out,'');self.assertEqual(err,'')
        finally:
            if p.poll() is None:p.kill();p.communicate()


    def test_apply_claim_is_atomic_idempotent_and_bound_to_revision(self):
        created=self.call([self.reserve(),['update',['LAST',{'state':'prepared','runtime_digest':'c'*64}]],['claimApply',['LAST','a'*64,'d'*32]],['claimApply',['LAST','a'*64,'d'*32]]])
        self.assertIsInstance(created,list);first,repeated=created[2:]
        self.assertTrue(first['launch']);self.assertFalse(repeated['launch']);self.assertEqual(first['operation']['state'],'applying')
        self.assertIn('apply_uptime',first['operation'])
        self.assertEqual(self.call([['claimApply',[first['operation']['id'],'b'*64,'d'*32]]]),{'error':'request_conflict'})
    def test_apply_claim_requires_a_prepared_execution_closure(self):
        job=self.call([self.reserve(),['update',['LAST',{'state':'prepared'}]]])[0]
        self.assertEqual(self.call([['claimApply',[job['id'],'a'*64,'d'*32]]]),{'error':'invalid_state'})
    def test_rotation_reclaims_only_indexed_files_from_a_killed_runtime_stage(self):
        import hashlib
        first=self.call([self.reserve()])[0];runtime=self.root/'operations'/first['id']/'runtime';runtime.mkdir(mode=0o700)
        partial=runtime/'php';partial.write_bytes(b'partial');partial.chmod(0o600)
        foreign=runtime/'operator-note';foreign.write_text('KEEP')
        index=runtime/'staging.json';index.write_text(json.dumps({'files':{'php':{'mode':0o700,'size':100,'sha256':hashlib.sha256(b'complete').hexdigest()}}}));index.chmod(0o600)
        self.call([['update',[first['id'],{'state':'interrupted','code':'interrupted'}]]])
        for n in [2,3]:self.call([self.reserve(n),['update',['LAST',{'state':'failed','code':'download_hash'}]]])
        self.assertFalse(partial.exists());self.assertFalse(index.exists());self.assertEqual(foreign.read_text(),'KEEP')
    def test_prepare_launch_is_claimed_once_across_repeated_requests(self):
        result=self.call([self.reserve(),['claimPrepare',['LAST']],['claimPrepare',['LAST']],['update',['LAST',{'state':'prepared'}]],['claimPrepare',['LAST']]])
        self.assertIsInstance(result,list);self.assertEqual([result[1],result[2],result[4]],[True,False,False])


if __name__=='__main__':unittest.main()

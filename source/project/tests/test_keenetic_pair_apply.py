"""Real pair transaction in a private /opt; only the opkg boundary is simulated."""
import gzip
import hashlib
import io
import json
import os
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import unittest

import test_keenetic_pair_update as pair
from test_dpi_normalize import PHP, PUBLIC, ROOT

OPKG = ROOT / ".work/packaging-audit-20261012/opkg-x64"


def archive(entries):
    raw = io.BytesIO()
    with tarfile.open(fileobj=raw, mode='w', format=tarfile.USTAR_FORMAT) as tar:
        for name, (body, mode) in entries.items():
            item = tarfile.TarInfo(name); item.size = len(body); item.mode = mode
            tar.addfile(item, io.BytesIO(body))
    return gzip.compress(raw.getvalue(), mtime=0)


def package(name, version, files, core_version=None, extra_dependency=False, postinst=None):
    control = f'Package: {name}\nVersion: {version}\nArchitecture: mipsel-3.4\n'
    if core_version:
        control += f'Depends: nfqws2-keenetic (= {core_version})'
        control += ', php8-cgi\n' if extra_dependency else '\n'
    metadata = {'control': (control.encode(), 0o644)}
    if name == 'nfqws2-keenetic':
        metadata['conffiles'] = (b'/opt/etc/nfqws2/nfqws2.conf\n/opt/etc/nfqws2/lists/user.list\n', 0o644)
    if postinst:
        metadata['postinst'] = (postinst, 0o755)
    return archive({'debian-binary': (b'2.0\n', 0o644),
                    'control.tar.gz': (archive(metadata), 0o644),
                    'data.tar.gz': (archive(files), 0o644)})


class PairApplyTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        pair.KeeneticPairTests.setUpClass.__func__(cls)
        if not shutil.which('cc'):
            raise unittest.SkipTest('host C compiler required for an owned test daemon')
        source = Path(cls.keys.name) / 'daemon.c'
        source.write_text('#include <unistd.h>\nint main(void){for(;;)pause();}\n')
        cls.engine = source.with_suffix('')
        subprocess.run(['cc', '-Os', str(source), '-o', str(cls.engine)], check=True, capture_output=True)
    sign = pair.KeeneticPairTests.sign

    def run_transaction(self, failure='', running=True, rollback_present=True, detached=False, bad_rollback_signature=False, owner_new_blob=False, actual_opkg=None, evidence=None, foreign_var=False):
        if foreign_var and os.geteuid() != 0:
            self.skipTest('root isolated namespace needed to represent UID 1001 exactly')
        if not shutil.which('bwrap') or not shutil.which('busybox'):
            self.skipTest('private mount/user/network namespace and busybox required')
        with tempfile.TemporaryDirectory() as temp:
            opt = Path(temp)
            public = opt / 'fixture-public'
            public.mkdir()
            for source in PUBLIC.glob('*.php'):
                shutil.copyfile(source, public / source.name)
                (public / source.name).chmod(0o644)
            (public / 'platform-profile.json').write_text('{"schema_version":1,"platform":"keenetic-entware"}\n')
            (public / 'platform-profile.json').chmod(0o644)
            public.chmod(0o755)
            for name in ['bin', 'etc/init.d', 'etc/nfqws2/lists', 'usr/bin', 'var/run',
                         'lib/nfqws2-asus', 'share/nfqws2-asus', 'share/www/nfqws/nfqws-community']:
                (opt / name).mkdir(parents=True, exist_ok=True)
            init = b'''#!/bin/sh
pidfile=/opt/var/run/nfqws2.pid
case "$1" in
status) if [ -f "$pidfile" ] && kill -0 "$(cat "$pidfile")" 2>/dev/null; then echo 'Service NFQWS2 is running'; else echo 'Service NFQWS2 is stopped'; fi;;
start) echo start >> /opt/service-events; /opt/usr/bin/nfqws2 600 >/dev/null 2>&1 & echo $! > "$pidfile";;
stop) echo stop >> /opt/service-events; if [ -f "$pidfile" ]; then kill "$(cat "$pidfile")"; rm "$pidfile"; fi;;
*) exit 1;;
esac
'''
            engine = self.engine.read_bytes()
            old_files = {'opt/usr/bin/nfqws2': (engine + b'old-core', 0o755),
                         'opt/etc/init.d/S51nfqws2': (init + b'# old\n', 0o755),
                         'opt/etc/nfqws2/nfqws2.conf': (b'factory settings\n', 0o644),
                         'opt/etc/nfqws2/lists/user.list': (b'old signed default list\n', 0o644)}
            new_files = {**old_files, 'opt/usr/bin/nfqws2': (engine + b'new-core', 0o755),
                         'opt/etc/init.d/S51nfqws2': (init + b'# new\n', 0o755),
                         'opt/etc/nfqws2/blobs/quic_initial2.bin': (b'new signed factory blob', 0o644),
                         'opt/etc/nfqws2/nfqws2.conf': (b'new signed default settings\n', 0o644),
                         'opt/etc/nfqws2/lists/user.list': (b'new signed default list\n', 0o644)}
            old_panel = {'opt/share/www/nfqws/nfqws-community/index.php': (b'old panel\n', 0o644)}
            new_panel = {'opt/share/www/nfqws/nfqws-community/index.php': (b'new panel\n', 0o644),
                         'opt/share/www/nfqws/nfqws-community/new-file.txt': (b'new only\n', 0o644)}
            postinst = None
            if failure == 'opkg-profile-change':
                self.assertTrue(actual_opkg)
                postinst = b'''#!/bin/sh
set -e
cd /opt/etc/nfqws-asus-web/device-profiles-lab
test -s draft.json
echo simulated-change >active.json
rm -f draft.json
cp active.json /opt/change-proof
'''
            packages = {
                'old_core': package('nfqws2-keenetic', pair.OLD_CORE, old_files),
                'old_panel': package('nfqws2-keenetic-community', pair.BRIDGE, old_panel, pair.OLD_CORE, failure.startswith('panel-unpacked')),
                'core': package('nfqws2-keenetic', pair.CORE, new_files),
                'panel': package('nfqws2-keenetic-community', pair.FINAL, new_panel, pair.CORE, failure.startswith('panel-unpacked'), postinst=postinst),
            }
            hashes = {key: hashlib.sha256(value).hexdigest() for key, value in packages.items()}
            for key, data in packages.items():
                if key != 'old_core' or rollback_present:
                    (opt / (hashes[key] + '.ipk')).write_bytes(data)
            for name, (body, mode) in (old_files | old_panel).items():
                target = opt / name.removeprefix('opt/'); target.parent.mkdir(parents=True, exist_ok=True)
                target.write_bytes(body); target.chmod(mode)
            config = opt / 'etc/nfqws2/nfqws2.conf'
            if failure in ['signed-active-config', 'unknown-active-config']:
                config.chmod(0o600)
            else:
                config.write_bytes(b'owner config retained\n')
            (opt / 'etc/nfqws2/lists/custom.txt').write_bytes(b'owner list retained\n')
            # Preserve live, draft and recovery data independently, including
            # Entware panel state outside the core configuration directory.
            (opt / 'external-note.txt').write_text('unrelated data')
            profiles = opt / 'etc/nfqws-asus-web/device-profiles-lab'
            lists = opt / 'etc/nfqws2/device-profiles/saved-1234567890abcdef/lists'
            (profiles / 'library').mkdir(mode=0o700, parents=True, exist_ok=True)
            lists.mkdir(mode=0o700, parents=True, exist_ok=True)
            unrelated = profiles / 'runtime.lock'
            unrelated.write_text('preexisting job lock')
            split_files = {
                profiles / 'active.json': '{"draft":{"mode":"split","devices":["active"]}}',
                profiles / 'draft.json': '{"devices":["draft"]}',
                profiles / 'last-good.json': '{"revision":"prior"}',
                profiles / 'library/saved-1234567890abcdef.json': '{"name":"example"}',
                lists / 'custom.list': 'owner.example\n',
            }
            for path, data in split_files.items():
                path.write_text(data)
                path.chmod(0o600)

            if owner_new_blob:
                (opt / 'etc/nfqws2/blobs').mkdir()
                (opt / 'etc/nfqws2/blobs/quic_initial2.bin').write_bytes(b'owner blob retained')
            shutil.copyfile(self.pub, opt / 'share/nfqws2-asus/update-release-key.pem')
            shutil.copyfile(PUBLIC.parents[2] / 'keenetic/pair-service.sh', opt / 'lib/nfqws2-asus/keenetic-pair-service.sh')
            (opt / 'lib/nfqws2-asus/keenetic-pair-service.sh').chmod(0o644)
            (opt / 'bin/busybox').symlink_to(shutil.which('busybox'))
            if foreign_var:
                shutil.copyfile(PHP, opt / 'bin/php-cgi'); (opt / 'bin/php-cgi').chmod(0o755)
            else: (opt / 'bin/php-cgi').symlink_to(PHP)
            (opt / 'share/nfqws-asus-web').symlink_to('/opt/fixture-public')
            worker = opt / 'lib/nfqws2-asus/keenetic-update-worker.php'
            shutil.copyfile(PUBLIC.parents[2] / 'keenetic/update-worker.php', worker); worker.chmod(0o644)
            state = {'nfqws2-keenetic': pair.OLD_CORE, 'nfqws2-keenetic-community': pair.BRIDGE}
            (opt / 'versions.json').write_text(json.dumps(state))
            (opt / 'injected-failure').write_text(failure)
            if failure.startswith('panel-unpacked'):
                (opt / 'lib/opkg/info').mkdir(parents=True)
                (opt / 'lib/opkg/status').write_text(
                    'Package: php8-cgi\nVersion: 8.4.27-1\n'
                    'Architecture: mipsel-3.4\nStatus: install ok installed\nAuto-Installed: yes\n')
                panel_list = opt / 'lib/opkg/info/nfqws2-keenetic-community.list'
                panel_list.write_text(''.join(f'/{name}\n' for name in new_panel))
                (opt / 'lib/opkg/status').chmod(0o644)
                panel_list.chmod(0o644)
            if failure.startswith('sidecar-'):
                (opt / 'etc/nfqws2/lists/user.list-opkg').write_bytes(b'owner sidecar\n' if failure == 'sidecar-owner' else b'old signed default list\n')
                (opt / 'etc/nfqws2/lists/user.list-opkg').chmod(0o600)
            if failure == 'overwrite-owner-list': (opt / 'etc/nfqws2/lists/user.list').write_text('custom owner list\n')
            mock = '''#!/usr/bin/python3
import gzip,io,json,pathlib,sys,tarfile,subprocess,os,signal
opt=pathlib.Path('/opt');a=sys.argv[1:];state=json.loads((opt/'versions.json').read_text())
wants=json.loads((opt/'wants.json').read_text()) if (opt/'wants.json').exists() else {}
failure=(opt/'injected-failure').read_text()
panel='nfqws2-keenetic-community'
unpacked=opt/'unpacked-panel'
def emit(name):
 current='unpacked' if name==panel and unpacked.exists() else 'installed'
 print('Package: '+name+'\\nVersion: '+state[name]+'\\nArchitecture: mipsel-3.4\\nStatus: '+wants.get(name,'install')+' ok '+current+'\\n')
def read(path):
 with tarfile.open(path) as outer:
  control=tarfile.open(fileobj=io.BytesIO(outer.extractfile('control.tar.gz').read()))
  fields=dict(line.split(': ',1) for line in control.extractfile('control').read().decode().splitlines())
  files=tarfile.open(fileobj=io.BytesIO(outer.extractfile('data.tar.gz').read()))
  return fields,[(m.name,files.extractfile(m).read(),m.mode) for m in files.getmembers()]
if a[:1]==['status']:
 for name in (a[1:] or list(state)):
  if name in state:emit(name)
 sys.exit(0)
if 'remove' in a:
 names=a[a.index('remove')+1:]
 if '--noaction' in a:
  if failure in ['panel-preinst-foreign-dep','panel-unpacked-foreign-remove']:print('Removing package unrelated from root...')
  for name in names:print('Removing package '+name+' from root...')
 else:
  with (opt/'opkg-events').open('a') as log:log.write('normalize-remove '+','.join(names)+'\\n')
  for name in names:state.pop(name,None);wants.pop(name,None)
  if panel in names and unpacked.exists():
   for name in (opt/'lib/opkg/info/nfqws2-keenetic-community.list').read_text().splitlines():
    pathlib.Path(name).unlink()
   unpacked.unlink()
  (opt/'versions.json').write_text(json.dumps(state));(opt/'wants.json').write_text(json.dumps(wants))
 sys.exit(0)
if 'install' not in a:sys.exit(90)
rollback='--force-downgrade' in a;dry='--noaction' in a
paths=a[a.index('install')+1:];items=[read(path) for path in paths]
failure=(opt/'injected-failure').read_text()
if dry:
 count=int((opt/'dry-count').read_text())+1 if (opt/'dry-count').exists() else 1
 (opt/'dry-count').write_text(str(count))
 if failure=='slow-plan' and count==1:
  import time; time.sleep(32)
 if failure=='second-plan' and count>=2:sys.exit(8)
 for fields,files in items:
  name=fields['Package'];version=fields['Version']
  if name not in state:
   print(f'Installing {name} ({version}) to root...')
  elif rollback and state[name]==version:
   print(f'Package {name} ({version}) installed in root is up to date.')
  else:
   verb='Downgrading' if rollback else 'Upgrading'
   print(f'{verb} {name} on root from {state[name]} to {version}...')
 if failure=='foreign-plan':print('Installing unrelated (1.0) to root...')
 if rollback and unpacked.exists():
  name='unrelated' if failure=='panel-unpacked-unrelated-rollback' else 'php8-cgi'
  print(name+' was autoinstalled and is now orphaned, removing.')
  print('Removing package '+name+' from root...')
 sys.exit(0)
normalizing=not rollback and all('1.3.3' in fields['Version'] for fields,files in items)
with (opt/'opkg-events').open('a') as log:log.write(('rollback' if rollback else 'normalize-install' if normalizing else 'install')+'\\n')
if rollback and failure=='rollback-fails':sys.exit(8)
if not rollback and failure=='orphan-script':
 subprocess.Popen(['/bin/sleep','2'],close_fds=False,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
 sys.exit(7)
if not rollback and failure=='excess-output':
 print('x'*70000);sys.exit(7)
for fields,files in items:
 name=fields['Package'];version=fields['Version']
 if rollback and state.get(name)==version:continue
 if not rollback and not normalizing and failure in ['panel-preinst','core-preinst','panel-preinst-foreign-dep'] and name==('nfqws2-keenetic-community' if failure.startswith('panel-preinst') else 'nfqws2-keenetic'):
  for affected in (['nfqws2-keenetic-community'] if failure.startswith('panel-preinst') else list(state)):wants[affected]='deinstall'
  (opt/'wants.json').write_text(json.dumps(wants));sys.exit(7)
 for path,body,mode in files:
  target=pathlib.Path('/')/path
  if path=='opt/etc/nfqws2/nfqws2.conf' and target.exists():
   if rollback or failure not in ['signed-active-config','unknown-active-config','overwrite-owner-config']:continue
   if failure=='unknown-active-config':body=b'unexpected active config'
  target.parent.mkdir(parents=True,exist_ok=True);target.write_bytes(body);target.chmod(mode)
 state[name]=version;wants[name]='install';(opt/'versions.json').write_text(json.dumps(state));(opt/'wants.json').write_text(json.dumps(wants))
 print('Configuring '+name+'.')
 if not rollback and name==panel and failure.startswith('panel-unpacked'):
  unpacked.touch()
  if failure=='panel-unpacked-foreign-intent':
   meta=opt/'lib/opkg/status';meta.write_text(meta.read_text().replace('Auto-Installed: yes','Auto-Installed: no'))
  if failure=='panel-unpacked-unexpected-list':
   with (opt/'lib/opkg/info/nfqws2-keenetic-community.list').open('a') as f:f.write('/opt/etc/nfqws2/nfqws2.conf\\n')
  if failure=='panel-unpacked-removal-hook':
   (opt/'lib/opkg/info/nfqws2-keenetic-community.prerm').touch()
  sys.exit(7)
 if not rollback and name=='nfqws2-keenetic' and failure=='parent-death':
  os.kill(os.getppid(),signal.SIGKILL);sys.exit(7)
 if rollback and failure=='restore-stage-exists':
  operation=pathlib.Path(paths[0]).parents[1].name
  (opt/'etc'/('nfqws2.pair-restoring-'+operation)).mkdir(exist_ok=True)
 if not rollback and name=='nfqws2-keenetic' and failure in ['after-core','rollback-fails','restore-stage-exists']:sys.exit(7)
 if rollback and name=='nfqws2-keenetic-community':
  (opt/'share/www/nfqws/nfqws-community/new-file.txt').unlink(missing_ok=True)
if failure.startswith('sidecar-') and not rollback:
 (opt/'etc/nfqws2/lists/user.list-opkg').write_bytes(b'unknown sidecar' if failure=='sidecar-unknown' else b'new signed default list\\n');(opt/'etc/nfqws2/lists/user.list-opkg').chmod(0o644)
if failure=='unexpected-default-list' and not rollback:(opt/'etc/nfqws2/lists/user.list').write_text('unrecognized replacement')
if failure=='missing-new-blob' and not rollback:(opt/'etc/nfqws2/blobs/quic_initial2.bin').unlink()
if failure in ('split-changed', 'split-missing', 'split-user-added', 'split-link', 'split-runtime-only') and not rollback:
 root=opt/'etc/nfqws-asus-web/device-profiles-lab'
 if failure=='split-runtime-only':
  (root/'runtime.lock').write_text('runtime phase changed')
 elif failure=='split-link':
  (root/'active.json').unlink()
  (root/'active.json').symlink_to(opt/'external-note.txt')
 elif failure=='split-user-added':
  (root/'library/saved-1234567890abcdee.json').write_text('{"name":"concurrent"}')
 elif failure=='split-missing':
  (root/'draft.json').unlink()
 else:
  for leaf in ['active.json','draft.json','last-good.json','library/saved-1234567890abcdef.json']:
   (opt/'etc/nfqws-asus-web/device-profiles-lab'/leaf).write_text('unexpected mutation')
if failure=='settings-changed' and not rollback:(opt/'etc/nfqws2/lists/custom.txt').write_text('unexpected mutation')
'''
            (opt / 'bin/opkg').write_text(mock); (opt / 'bin/opkg').chmod(0o755)
            if actual_opkg:
                shutil.copyfile(actual_opkg, opt / 'bin/opkg')
                for name in ['lib/opkg/info', 'var/opkg-lists', 'tmp', 'etc/nfqws2/blobs']:
                    (opt / name).mkdir(parents=True, exist_ok=True)
                (opt / 'etc/opkg.conf').write_text('dest root /\nlists_dir ext /opt/var/opkg-lists\narch all 100\narch mipsel-3.4 200\n')
            manifests = {
                'keenetic-pairs.tsv': ''.join(f'{arch}\t{pair.CORE}\t{hashes["core"]}\t{pair.FINAL}\t{hashes["panel"]}\n' for arch in pair.ARCHES),
                'rollback-keenetic-pairs.tsv': ''.join(f'{arch}\t{pair.OLD_CORE}\t{hashes["old_core"]}\t1.3.3+b110-3\t{"e" * 64}\n' for arch in pair.ARCHES),
                'SHA256SUMS-keenetic.txt': ''.join(f'{hashes["old_panel"]}  nfqws2-keenetic-community_{pair.BRIDGE}_{arch}.ipk\n' for arch in pair.ARCHES),
            }
            for name, raw in manifests.items():
                (opt / name).write_text(raw); (opt / (name + '.sig')).write_bytes(self.sign(raw))
            if bad_rollback_signature:
                (opt / 'rollback-keenetic-pairs.tsv.sig').write_bytes(b'x' * 384)
            script = '''<?php
require PUBLIC.'/keenetic-update.php';
if(FOREIGNVAR&&fileowner('/opt/var')!==1001)throw new RuntimeException('fixture ownership');
$store=new AsusUpdateStore();$store->directory('keenetic-release');
foreach(glob('/opt/*.tsv*')+[] as $p)$store->writeFile('keenetic-release/'.basename($p),file_get_contents($p));
foreach(glob('/opt/SHA256SUMS*') as $p)$store->writeFile('keenetic-release/'.basename($p),file_get_contents($p));
foreach(glob('/opt/*.ipk') as $p){copy($p,$store->path('keenetic-release/'.basename($p)));chmod($store->path('keenetic-release/'.basename($p)),0600);}
if(ACTUAL){
 $r=NfqwsPlatform::run(['/opt/bin/opkg','install','/opt/OLDCORE.ipk','/opt/OLDPANEL.ipk'],30);
 if($r['status']!==0)throw new RuntimeException(json_encode($r));
 file_put_contents('/opt/etc/nfqws2/nfqws2.conf',"owner config retained\n");
}
if(RUNNING)NfqwsPlatform::run(['/opt/etc/init.d/S51nfqws2','start']);
$api=new NfqwsKeeneticUpdate($store);
try{
 $check=$api->check();$prepared=$api->prepare($check['candidate']['revision'],str_repeat('a',32));
 for($n=0;$n<500&&$prepared['state']==='preparing';$n++){
  usleep(20000);
  try{$prepared=(new AsusUpdateDispatch($store))->status($prepared['id']);}
  catch(RuntimeException $e){if($e->getMessage()!=='busy')throw $e;}
 }
 if($prepared['state']!=='prepared'){echo json_encode(['job'=>$prepared]);exit;}
 if(DETACHED){
  file_put_contents(PUBLIC.'/keenetic-update.php','<?php exit(88);');
  $api->apply($prepared['id'],$check['candidate']['revision'],str_repeat('b',32));
  for($n=0;$n<300;$n++){usleep(20000);$job=$store->readOperation($prepared['id']);if(in_array($job['state'],['succeeded','failed','interrupted'],true)||is_array($job['identity']??null)&&!AsusUpdateLifecycle::alive($job['identity']))break;}
 }else{
  $store->claimApply($prepared['id'],$check['candidate']['revision'],str_repeat('b',32));
  $api->install($prepared['id']);
 }
 $guard=null;for($n=0;$n<100;$n++){try{$next=(new AsusUpdateGuard($store))->mutationLease();flock($next,LOCK_UN);fclose($next);$guard='allowed';}catch(Throwable $e){$guard=$e->getMessage();}if($guard!=='busy')break;usleep(20000);}
 echo json_encode(['guard'=>$guard,'job'=>$store->readOperation($prepared['id']),
   'service'=>NfqwsPlatform::serviceStatus('keenetic-entware'),
   'operation'=>$store->path('operations/'.$prepared['id'])]);
}catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}
finally {NfqwsPlatform::run(['/opt/etc/init.d/S51nfqws2','stop']);}
'''.replace('PUBLIC', json.dumps('/opt/fixture-public')).replace('RUNNING', 'true' if running else 'false').replace('DETACHED', 'true' if detached else 'false').replace('ACTUAL', 'true' if actual_opkg else 'false').replace('OLDCORE', hashes['old_core']).replace('OLDPANEL', hashes['old_panel']).replace('FOREIGNVAR', 'true' if foreign_var else 'false')
            (opt / 'test.php').write_text(script)
            for directory in opt.rglob('*'):
                if directory.is_dir(): directory.chmod(0o755)
            if foreign_var:
                (opt / 'var/lib/nfqws2-asus').mkdir(parents=True, exist_ok=True)
                os.chown(opt / 'var', 1001, -1)
            result = subprocess.run(['bwrap', '--die-with-parent', *([] if foreign_var else ['--unshare-user']), '--uid', '0', '--gid', '0', '--unshare-net',
                                     '--unshare-pid', '--ro-bind', '/', '/', '--bind', str(opt), '/opt',
                                     '--proc', '/proc', '--dev', '/dev', '/bin/sh', '-c',
                                     '"$1" -n -f /opt/test.php; result=$?; exit "$result"', 'fixture', '/opt/bin/php-cgi' if foreign_var else PHP],
                                    capture_output=True, text=True, timeout=60)
            if result.returncode and result.stderr.startswith('bwrap:'):
                self.skipTest(result.stderr.strip())
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            try: answer = json.loads(result.stdout)
            except ValueError: self.fail(result.stdout + result.stderr)
            answer['var_uid'] = (opt / 'var').stat().st_uid
            if actual_opkg:
                answer['actual_status'] = (opt / 'lib/opkg/status').read_text()
                answer['versions'] = {}
                for block in answer['actual_status'].split('\n\n'):
                    fields = dict(line.split(': ', 1) for line in block.splitlines() if ': ' in line)
                    if fields.get('Status', '').endswith(' installed'):
                        answer['versions'][fields['Package']] = fields['Version']
                if failure == 'opkg-profile-change':
                    self.assertEqual((opt / 'change-proof').read_text(), 'simulated-change\n')
            else:
                answer['versions'] = json.loads((opt / 'versions.json').read_text())
            answer['engine'] = hashlib.sha256((opt / 'usr/bin/nfqws2').read_bytes()).hexdigest()
            answer['expected_old_engine'] = hashlib.sha256(old_files['opt/usr/bin/nfqws2'][0]).hexdigest()
            answer['expected_new_engine'] = hashlib.sha256(new_files['opt/usr/bin/nfqws2'][0]).hexdigest()
            self.assertEqual((opt / 'external-note.txt').read_text(), 'unrelated data')
            if failure == 'split-user-added':
                self.assertEqual((profiles / 'library/saved-1234567890abcdee.json').read_text(), '{"name":"concurrent"}')
            if failure == 'split-runtime-only':
                self.assertEqual(unrelated.read_text(), 'runtime phase changed')
            if failure in ('', 'split-changed', 'split-missing', 'split-runtime-only', 'opkg-profile-change'):
                self.assertEqual({p: p.read_text() for p in split_files}, split_files)
                self.assertTrue(all(p.stat().st_mode & 0o777 == 0o600 for p in split_files))
            answer['config'] = (opt / 'etc/nfqws2/nfqws2.conf').read_bytes().decode()
            answer['config_mode'] = (opt / 'etc/nfqws2/nfqws2.conf').stat().st_mode & 0o777
            answer['active_default_list'] = (opt / 'etc/nfqws2/lists/user.list').read_text()
            if failure.startswith('sidecar-'):
                answer['sidecar'] = (opt / 'etc/nfqws2/lists/user.list-opkg').read_text()
                answer['sidecar_mode'] = (opt / 'etc/nfqws2/lists/user.list-opkg').stat().st_mode & 0o777
            answer['list'] = (opt / 'etc/nfqws2/lists/custom.txt').read_bytes().decode()
            answer['panel'] = (opt / 'share/www/nfqws/nfqws-community/index.php').read_text()
            answer['events'] = (opt / 'opkg-events').read_text().splitlines() if (opt / 'opkg-events').exists() else []
            if 'operation' in answer:
                operation = opt / answer['operation'].removeprefix('/opt/')
                answer['proofs'] = {p.name: json.loads(p.read_text()) for p in operation.glob('*result.json')}
                for name in ['quiesce.json', 'rollback-failure.json']:
                    if (operation / name).exists(): answer['proofs'][name] = json.loads((operation / name).read_text())
            if actual_opkg and evidence:
                shutil.copytree(opt, evidence, symlinks=True)
            return answer

    def test_pair_retains_signed_active_factory_config_and_its_mode(self):
        value = self.run_transaction('signed-active-config', running=False)
        self.assertEqual(value['job']['state'], 'succeeded', value)
        self.assertEqual(value['config'], 'factory settings\n')
        self.assertEqual(value['config_mode'], 0o600)
        self.assertFalse(value['service']['service'])

    def test_pair_rejects_unexpected_or_custom_active_config_overwrites(self):
        for failure, expected in [('unknown-active-config', 'factory settings\n'),
                                  ('overwrite-owner-config', 'owner config retained\n')]:
            with self.subTest(failure=failure):
                value = self.run_transaction(failure, running=False)
                self.assertEqual(value['job']['state'], 'failed', value)
                self.assertTrue(value['proofs']['rollback-result.json']['restored'])
                self.assertEqual(value['config'], expected)
                self.assertFalse(value['service']['service'])

    def test_old_signed_opkg_sidecar_preserves_exact_bytes_and_owner_mode(self):
        value = self.run_transaction('sidecar-signed')
        self.assertEqual(value['job']['state'], 'succeeded', value)
        self.assertEqual(value['sidecar'], 'old signed default list\n')
        self.assertEqual(value['sidecar_mode'], 0o600)

    def test_preserves_owner_sidecar_replaced_by_the_signed_new_default(self):
        value = self.run_transaction('sidecar-owner')
        self.assertEqual(value['job']['state'], 'succeeded', value)
        self.assertEqual(value['sidecar'], 'owner sidecar\n')
        self.assertEqual(value['sidecar_mode'], 0o600)

    def test_sidecar_preservation_rejects_unknown_new_bytes(self):
        value = self.run_transaction('sidecar-unknown')
        self.assertEqual(value['job']['state'], 'failed', value)
        self.assertTrue(value['proofs']['rollback-result.json']['restored'])
        self.assertEqual(value['sidecar'], 'old signed default list\n')
        self.assertEqual(value['sidecar_mode'], 0o600)

    def test_pair_preflight_accepts_a_bounded_slow_router_without_changing_service(self):
        value = self.run_transaction('slow-plan')
        self.assertEqual(value['job']['state'], 'succeeded', value)
        self.assertTrue(value['service']['service'], value)

    def test_detached_apply_keeps_trusted_runtime_outside_legitimate_foreign_var(self):
        value = self.run_transaction(detached=True, foreign_var=True)
        self.assertEqual(value['job']['state'], 'succeeded', value)
        self.assertTrue(value['service']['service'], value)
        self.assertEqual(value['config'], 'owner config retained\n')
        self.assertEqual(value['var_uid'], 1001)

    def test_detached_apply_uses_protected_runtime_after_original_source_changes(self):
        for failure in ['', 'after-core']:
            with self.subTest(failure=failure):
                value = self.run_transaction(detached=True, failure=failure)
                self.assertEqual(value.get('job', {}).get('state'), 'failed' if failure else 'succeeded', value)
                self.assertEqual(value['engine'], value['expected_old_engine' if failure else 'expected_new_engine'])
                self.assertTrue(value['service']['service'])

    def test_stock_list_preservation_never_accepts_custom_or_unknown_overwrites(self):
        for failure, expected in [('overwrite-owner-list', 'custom owner list\n'), ('unexpected-default-list', 'old signed default list\n')]:
            with self.subTest(failure=failure):
                value = self.run_transaction(failure)
                self.assertEqual(value['job']['state'], 'failed', value)
                self.assertEqual(value['events'], ['install', 'rollback'])
                self.assertEqual(value['active_default_list'], expected)
                self.assertTrue(value['proofs']['rollback-result.json']['restored'])
                self.assertTrue(value['service']['service'])

    def test_status_normalization_refuses_a_foreign_removal_plan(self):
        value = self.run_transaction('panel-preinst-foreign-dep')
        self.assertEqual(value['job']['code'], 'recovery_required', value)
        self.assertEqual(value['events'], ['install', 'rollback'])
        self.assertFalse(value['service']['service'])
        self.assertEqual(value['engine'], value['expected_old_engine'])

    def test_failed_preinst_intent_is_repaired_by_dependency_checked_own_removal(self):
        for failure, names in [('panel-preinst', 'nfqws2-keenetic-community'), ('core-preinst', 'nfqws2-keenetic-community,nfqws2-keenetic')]:
            with self.subTest(failure=failure):
                value = self.run_transaction(failure)
                self.assertEqual(value['job']['state'], 'failed', value)
                self.assertEqual(value['events'], ['install', 'rollback', 'normalize-remove ' + names, 'normalize-install'])
                self.assertTrue(value['proofs']['rollback-result.json']['restored'])
                self.assertEqual(value['engine'], value['expected_old_engine'])
                self.assertEqual(value['config'], 'owner config retained\n')
                self.assertTrue(value['service']['service'])
                self.assertEqual(value['guard'], 'allowed')

    def test_failed_panel_postinst_restores_exact_pair_without_removing_auto_dependency(self):
        value = self.run_transaction('panel-unpacked', running=False)
        self.assertEqual(value['job']['code'], 'install_failed', value)
        self.assertEqual(value['events'], ['install', 'normalize-remove nfqws2-keenetic-community', 'rollback'])
        self.assertTrue(value['proofs']['rollback-result.json']['restored'])
        self.assertEqual(value['versions'],
                         {'nfqws2-keenetic': pair.OLD_CORE, 'nfqws2-keenetic-community': pair.BRIDGE})
        self.assertEqual(value['config'], 'owner config retained\n')
        self.assertEqual(value['list'], 'owner list retained\n')
        self.assertFalse(value['service']['service'])
        self.assertEqual(value['guard'], 'allowed')

    def test_failed_panel_recovery_refuses_unverified_paths_and_foreign_changes(self):
        for failure in ('panel-unpacked-foreign-remove', 'panel-unpacked-foreign-intent',
                        'panel-unpacked-unexpected-list', 'panel-unpacked-removal-hook',
                        'panel-unpacked-unrelated-rollback'):
            with self.subTest(failure=failure):
                value = self.run_transaction(failure, running=False)
                self.assertEqual(value['job']['code'], 'recovery_required', value)
                self.assertEqual(value['events'], ['install'])
                self.assertFalse(value['service']['service'])
                self.assertEqual(value['guard'], 'recovery_required')

    def test_new_factory_path_collision_preserves_owner_override_before_install(self):
        value = self.run_transaction(owner_new_blob=True)
        self.assertEqual(value['job']['state'], 'failed', value)
        self.assertEqual(value['events'], [])
        self.assertEqual(value['engine'], value['expected_old_engine'])
        self.assertTrue(value['service']['service'])
        self.assertEqual(value['guard'], 'allowed')

    def test_second_dry_run_failure_restores_old_service_without_reinstall(self):
        value = self.run_transaction('second-plan')
        self.assertEqual(value['job']['state'], 'failed', value)
        self.assertEqual(value['events'], [])
        self.assertEqual(value['engine'], value['expected_old_engine'])
        self.assertTrue(value['service']['service'])
        self.assertEqual(value['guard'], 'allowed')

    def test_missing_new_signed_blob_cannot_report_success(self):
        value = self.run_transaction('missing-new-blob')
        self.assertEqual(value['job']['state'], 'failed', value)
        self.assertEqual(value['events'], ['install', 'rollback'])
        self.assertEqual(value['engine'], value['expected_old_engine'])
        self.assertTrue(value['service']['service'])

    def test_restore_staging_failure_never_moves_the_intact_live_settings(self):
        value = self.run_transaction('restore-stage-exists')
        self.assertEqual(value['job']['code'], 'recovery_required', value)
        self.assertEqual(value['config'], 'owner config retained\n')
        self.assertEqual(value['list'], 'owner list retained\n')
        self.assertFalse(value['service']['service'])

    def test_killed_worker_retains_backup_and_blocks_new_mutations(self):
        value = self.run_transaction('parent-death', detached=True)
        self.assertEqual(value['job']['state'], 'applying', value)
        self.assertEqual(value['guard'], 'recovery_required')
        self.assertFalse(value['service']['service'])
        self.assertEqual(value['events'], ['install'])
        self.assertEqual(value['engine'], value['expected_new_engine'])
        self.assertEqual(value['proofs']['quiesce.json']['phase'], 'captured')
        self.assertRegex(value['proofs']['quiesce.json']['backup']['sha256'], r'^[0-9a-f]{64}$')

    def test_failed_rollback_retains_proof_and_leaves_service_stopped(self):
        value = self.run_transaction('rollback-fails')
        self.assertEqual(value['job']['code'], 'recovery_required', value)
        self.assertFalse(value['service']['service'])
        self.assertEqual(value['events'], ['install', 'rollback'])
        self.assertEqual(value['engine'], value['expected_new_engine'])
        self.assertEqual(value['guard'], 'recovery_required')

    def test_unsettled_manager_never_races_a_rollback_or_restarts_service(self):
        for failure in ['orphan-script', 'excess-output']:
            with self.subTest(failure=failure):
                value = self.run_transaction(failure)
                self.assertEqual(value['job']['code'], 'recovery_required', value)
                self.assertFalse(value['service']['service'])
                self.assertEqual(value['events'], ['install'])
                self.assertEqual(value['guard'], 'recovery_required')
                self.assertFalse(value['proofs']['manager-result.json']['closed'] if failure == 'orphan-script' else value['proofs']['manager-result.json']['bounded'])

    def test_running_pair_upgrade_preserves_owner_files_and_restores_service(self):
        value = self.run_transaction()
        self.assertEqual(value.get('job', {}).get('state'), 'succeeded', value)
        self.assertEqual(value['versions'], {'nfqws2-keenetic': pair.CORE, 'nfqws2-keenetic-community': pair.FINAL})
        self.assertEqual(value['engine'], value['expected_new_engine'])
        self.assertEqual(value['panel'], 'new panel\n')
        self.assertEqual(value['config'], 'owner config retained\n')
        self.assertEqual(value['list'], 'owner list retained\n')
        self.assertEqual(value['active_default_list'], 'old signed default list\n')
        self.assertTrue(value['service']['service'])
        self.assertEqual(value['guard'], 'allowed')

    def test_partial_core_failure_rolls_back_exact_pair_files_and_running_state(self):
        value = self.run_transaction('after-core')
        self.assertEqual(value.get('job', {}).get('state'), 'failed', value)
        self.assertEqual(value['versions'], {'nfqws2-keenetic': pair.OLD_CORE, 'nfqws2-keenetic-community': pair.BRIDGE})
        self.assertEqual(value['engine'], value['expected_old_engine'])
        self.assertEqual(value['panel'], 'old panel\n')
        self.assertEqual(value['events'], ['install', 'rollback'])
        self.assertTrue(value['proofs']['rollback-result.json']['restored'])
        self.assertRegex(value['proofs']['rollback-result.json']['backup']['sha256'], r'^[0-9a-f]{64}$')
        self.assertTrue(value['service']['service'])

    def test_stopped_service_stays_stopped_after_success_and_rollback(self):
        for failure in ['', 'after-core']:
            with self.subTest(failure=failure):
                value = self.run_transaction(failure, running=False)
                self.assertEqual(value.get('job', {}).get('state'), 'failed' if failure else 'succeeded', value)
                self.assertFalse(value['service']['service'])

    def test_missing_rollback_or_foreign_dependency_plan_never_installs(self):
        for kwargs in [{'rollback_present': False}, {'bad_rollback_signature': True}, {'failure': 'foreign-plan'}]:
            with self.subTest(kwargs=kwargs):
                value = self.run_transaction(**kwargs)
                self.assertNotEqual(value.get('job', {}).get('state'), 'succeeded')
                self.assertEqual(value['events'], [])
                self.assertEqual(value['engine'], value['expected_old_engine'])

    @unittest.skipUnless(OPKG.is_file(), 'actual Entware opkg fixture required')
    def test_real_opkg_restores_changed_panel_profiles_and_both_packages(self):
        for failure in ('', 'opkg-profile-change'):
            with self.subTest(failure=failure):
                value = self.run_transaction(failure, detached=True, actual_opkg=OPKG)
                self.assertEqual(value['events'], [])
                self.assertTrue(value['service']['service'])
                self.assertEqual(value['config'], 'owner config retained\n')
                self.assertEqual(value['list'], 'owner list retained\n')
                if failure:
                    self.assertEqual(value['job']['state'], 'failed')
                    self.assertEqual(value['job']['code'], 'settings_changed')
                    self.assertTrue(value['proofs']['rollback-result.json']['restored'])
                    self.assertEqual(value['versions'], {'nfqws2-keenetic': pair.OLD_CORE, 'nfqws2-keenetic-community': pair.BRIDGE})
                    self.assertEqual(value['engine'], value['expected_old_engine'])
                    self.assertEqual(value['panel'], 'old panel\n')
                else:
                    self.assertEqual(value['job']['state'], 'succeeded')
                    self.assertEqual(value['versions'], {'nfqws2-keenetic': pair.CORE, 'nfqws2-keenetic-community': pair.FINAL})
                    self.assertEqual(value['engine'], value['expected_new_engine'])
                    self.assertEqual(value['panel'], 'new panel\n')

    def test_pair_keeps_device_assignments_separate_from_drafts_and_restores_them_on_failure(self):
        for failure, expected, events in [
            ('', 'succeeded', ['install']),
            ('split-changed', 'failed', ['install', 'rollback']),
            ('split-missing', 'failed', ['install', 'rollback']),
            ('split-runtime-only', 'succeeded', ['install']),
        ]:
            with self.subTest(failure=failure):
                value = self.run_transaction(failure)
                self.assertEqual(value.get('job', {}).get('state'), expected, value)
                self.assertEqual(value['events'], events)
                self.assertTrue(value['service']['service'])

    def test_rollback_does_not_follow_a_replaced_profile_link_or_remove_a_concurrent_save(self):
        for failure in ('split-link', 'split-user-added'):
            with self.subTest(failure=failure):
                value = self.run_transaction(failure)
                self.assertEqual(value['job']['state'], 'failed')
                self.assertEqual(value['job']['code'], 'recovery_required')
                self.assertNotIn('rollback-result.json', value.get('proofs', {}))

    def test_verification_failure_restores_changed_settings_before_restart(self):
        value = self.run_transaction('settings-changed')
        self.assertEqual(value.get('job', {}).get('state'), 'failed', value)
        self.assertEqual(value['list'], 'owner list retained\n')
        self.assertEqual(value['events'], ['install', 'rollback'])
        self.assertTrue(value['proofs']['rollback-result.json']['restored'])
        self.assertRegex(value['proofs']['rollback-result.json']['backup']['sha256'], r'^[0-9a-f]{64}$')
        self.assertTrue(value['service']['service'])


if __name__ == '__main__':
    unittest.main()

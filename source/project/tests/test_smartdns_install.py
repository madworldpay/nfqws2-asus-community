"""The optional installer must never execute an IPK's scripts or replace DNS."""
import hashlib
import io
import json
import os
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path
from test_dpi_normalize import PHP, PUBLIC


def archive(entries):
    output = io.BytesIO()
    with tarfile.open(fileobj=output, mode='w:gz') as tar:
        for name, raw, kind in entries:
            info = tarfile.TarInfo(name)
            if kind == 'link':
                info.type = tarfile.SYMTYPE
                info.linkname = '../../outside'
                tar.addfile(info)
            else:
                info.size = len(raw)
                tar.addfile(info, io.BytesIO(raw))
    return output.getvalue()


class SmartDnsInstallTests(unittest.TestCase):
    def test_pinned_mipsel_static_archive_only_extracts_the_engine(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory)
            binary=b'mipsel engine fixture'
            ipk=root/'fixture.ipk'
            ipk.write_bytes(archive([('data.tar.gz',archive([
                ('opt/usr/sbin/smartdns',binary,'file'),
                ('opt/etc/init.d/S50smartdns',b'foreign script','file'),
                ('opt/usr/local/lib/smartdns/smartdns',b'wrong layout','file'),
            ]),'file')]))
            stage=root/'stage';stage.mkdir(mode=0o700);(stage/'lib').mkdir(mode=0o700)
            artifact={'archive_binary':'opt/usr/sbin/smartdns',
                      'files':{'smartdns':{'size':len(binary),'sha256':hashlib.sha256(binary).hexdigest()}},
                      'links':{}}
            code='require $argv[1]."/smartdns-install.php";AsusSmartDnsArchive::extract($argv[2],$argv[3],json_decode($argv[4],true));'
            result=subprocess.run([PHP,'-n','-r',code,str(PUBLIC),str(ipk),str(stage),json.dumps(artifact)],
                                  capture_output=True,text=True,timeout=10)
            self.assertEqual(result.returncode,0,result.stderr)
            self.assertEqual((stage/'smartdns').read_bytes(),binary)
            self.assertEqual(sorted(p.name for p in stage.iterdir()),['lib','smartdns'])

    def test_orphan_downloads_are_removed_but_current_stage_and_external_links_remain(self):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)/'managed';root.mkdir(mode=0o700)
            old=root/('.stage-'+'a'*32);old.mkdir(mode=0o700);(old/'download.ipk').write_bytes(b'abandoned')
            active=root/('.stage-'+'b'*32);active.mkdir(mode=0o700)
            outside=Path(directory)/'outside';outside.mkdir();(outside/'canary').write_text('keep')
            link=root/('.stage-'+'c'*32);link.symlink_to(outside)
            code = '''require $argv[1].'/smartdns-install.php';(new AsusSmartDnsInstaller($argv[2],(int)$argv[3]))->cleanupStages(str_repeat('b',32));'''
            p = subprocess.run([PHP,'-n','-r',code,str(PUBLIC),str(root),str(os.getuid())],capture_output=True,text=True)
            self.assertEqual(p.returncode,0,p.stdout+p.stderr)
            self.assertFalse(old.exists());self.assertTrue(active.exists());self.assertTrue(link.is_symlink());self.assertEqual((outside/'canary').read_text(),'keep')

    def test_verified_previous_engine_is_preserved_after_catalog_update(self):
        code = r'''require $argv[1].'/smartdns-install.php';umask(0077);
        $root=$argv[2].'/engine';$owner=(int)$argv[3];
        $old=['version'=>'1.2026.08.05-0921','sha256'=>str_repeat('a',64),
              'files'=>['smartdns'=>['size'=>3,'sha256'=>hash('sha256','old')]],'links'=>[]];
        $new=['version'=>'1.2026.11.20-0147','sha256'=>str_repeat('b',64),'previous'=>$old];
        $installer=new AsusSmartDnsInstaller($root,$owner,$new);
        $empty=$installer->installed();
        $bundle=$root.'/'.$old['sha256'];mkdir($bundle.'/lib',0700,true);
        file_put_contents($bundle.'/smartdns','old');chmod($bundle.'/smartdns',0700);
        symlink($old['sha256'],$root.'/current');
        $installed=$installer->installed();
        $dir=$installed['installed']?basename($installer->binaryDirectory()):null;
        $idempotent=$installed['installed']?$installer->install(str_repeat('c',32)):null;
        file_put_contents($bundle.'/smartdns','bad');
        $tampered=$installer->installed();
        unlink($root.'/current');symlink(str_repeat('f',64),$root.'/current');
        echo json_encode(['empty'=>$empty,'installed'=>$installed,'dir'=>$dir,'idempotent'=>$idempotent,
                          'tampered'=>$tampered,'foreign'=>$installer->installed()]);'''
        with tempfile.TemporaryDirectory() as root:
            result = subprocess.run([PHP,'-n','-r',code,str(PUBLIC),root,str(os.getuid())],
                                    text=True,capture_output=True,timeout=5)
        self.assertEqual(result.returncode,0,result.stdout+result.stderr)
        self.assertEqual(result.stderr,'')
        value = json.loads(result.stdout)
        missing = {'installed':False,'version':None}
        old = {'installed':True,'version':'1.2026.08.05-0921'}
        self.assertEqual(value,{'empty':missing,'installed':old,'dir':'a'*64,'idempotent':old,
                                'tampered':missing,'foreign':missing})

    def test_pinned_engine_without_owner_execute_permission_is_not_ready(self):
        code = r'''require $argv[1].'/smartdns-install.php';umask(0077);
        $root=$argv[2].'/engine';$digest=str_repeat('a',64);
        $artifact=['version'=>'1.2026.11.20-0147','sha256'=>$digest,
                   'files'=>['smartdns'=>['size'=>6,'sha256'=>hash('sha256','engine')]],'links'=>[]];
        mkdir($root.'/'.$digest.'/lib',0700,true);
        $binary=$root.'/'.$digest.'/smartdns';file_put_contents($binary,'engine');chmod($binary,0600);
        symlink($digest,$root.'/current');
        $installer=new AsusSmartDnsInstaller($root,(int)$argv[3],$artifact);
        $installed=$installer->installed();
        try{$installer->binaryDirectory();$lookup=null;}catch(RuntimeException $e){$lookup=$e->getMessage();}
        try{$installer->install(str_repeat('b',32));$install=null;}catch(RuntimeException $e){$install=$e->getMessage();}
        echo json_encode([$installed,$lookup,$install,readlink($root.'/current'),fileperms($binary)&0777]);'''
        with tempfile.TemporaryDirectory() as root:
            result = subprocess.run([PHP,'-n','-r',code,str(PUBLIC),root,str(os.getuid())],
                                    text=True,capture_output=True,timeout=5)
        self.assertEqual(result.returncode,0,result.stdout+result.stderr)
        self.assertEqual(result.stderr,'')
        self.assertEqual(json.loads(result.stdout),[
            {'installed':False,'version':None},'not_installed','invalid_state','a'*64,0o600,
        ])

    def probe(self, variant='ok'):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            binary = bytearray(64)
            binary[:6] = b'\x7fELF\x01\x01'
            binary[18:20] = (40).to_bytes(2, 'little')
            if variant == 'elf':
                binary[18:20] = (183).to_bytes(2, 'little')
            files = {'smartdns': bytes(binary), 'lib/libc.so': b'loader'}
            prefix = 'opt/usr/local/lib/smartdns/'
            entries = [(prefix+n, raw, 'link' if variant == 'link' and n == 'smartdns' else 'file') for n, raw in files.items()]
            entries += [
                ('opt/etc/init.d/S50smartdns', b'UNWANTED_INIT', 'file'),
                ('opt/etc/smartdns/smartdns.conf', b'address /poster.example/192.0.2.11\n', 'file'),
                ('opt/etc/nfqws-asus-web/smartdns/draft.json', b'{"private":"fixture"}', 'file'),
            ]
            data = archive(entries)
            ipk = archive([('debian-binary', b'2.0\n', 'file'), ('control.tar.gz', archive([('postinst', b'UNWANTED_POSTINST', 'file')]), 'file'), ('data.tar.gz', data, 'file')])
            (root/'asset').write_bytes(ipk)
            (root/'existing-dns.conf').write_text('ORIGINAL_DNS')
            artifact = {'version': '1.2026.08.05-0921', 'version_output': 'smartdns 1.2026.08.05-0921 (Release48.4)', 'size': len(ipk), 'sha256': hashlib.sha256(ipk).hexdigest(),
                        'elf_class': 1, 'elf_machine': 40, 'url': 'https://github.com/fixture',
                        'files': {n: {'size': len(raw), 'sha256': hashlib.sha256(raw).hexdigest()} for n, raw in files.items()},
                        'links': {'lib/ld-musl-arm.so.1': 'libc.so', 'lib/ld-linux.so': 'ld-musl-arm.so.1'}}
            if variant in ('hash', 'stage-hash'):
                artifact['sha256'] = '0'*64
            staging = variant in ('stage', 'stage-hash')
            if staging:
                previous = b'previous verified engine'
                previous_digest = 'f' * 64
                artifact['previous'] = {
                    'version': '1.2026.08.05-0921', 'sha256': previous_digest,
                    'files': {'smartdns': {'size': len(previous), 'sha256': hashlib.sha256(previous).hexdigest()}},
                    'links': {},
                }
                managed = root / 'managed'
                managed.mkdir(mode=0o700)
                current = managed / previous_digest
                current.mkdir(mode=0o700)
                (current / 'lib').mkdir(mode=0o700)
                (current / 'smartdns').write_bytes(previous)
                (current / 'smartdns').chmod(0o700)
                (managed / 'current').symlink_to(previous_digest)
                active = root / 'running-smartdns.json'
                active.write_text(json.dumps({'running': True, 'engine': previous_digest, 'profile': 'fixture'}))
                active_before = (active.stat().st_ino, active.read_bytes())
                pointer_before = (managed / 'current').lstat().st_ino
                artifact['version'] = '1.2026.11.20-0147'
                artifact['version_output'] = 'smartdns 1.2026.11.20-0147 (Release48.5)'
            (root/'artifact.json').write_text(json.dumps(artifact))
            if variant == 'orphan':
                managed=root/'managed';managed.mkdir(mode=0o700)
                bundle=managed/artifact['sha256'];bundle.mkdir(mode=0o700);(bundle/'lib').mkdir(mode=0o700)
                for name,raw in files.items():
                    (bundle/name).write_bytes(raw);(bundle/name).chmod(0o700)
                for name,target in artifact['links'].items():
                    (bundle/name).symlink_to(target)
            code = '''require $argv[1].'/smartdns-install.php';umask(0077);$p=$argv[2];$a=json_decode(file_get_contents($p.'/artifact.json'),true);$calls=0;
            $fetch=function($a,$dest,$deadline)use($p,&$calls){$calls++;copy($p.'/asset',$dest);};
            $probe=function($args,$cwd,$seconds)use($argv,$a){if($cwd==='/'||$args!==['./smartdns','-v']||$seconds>5)throw new Exception('bad_probe');return ['exit'=>0,'stdout'=>$argv[3]==='version'?'wrong':$a['version_output']."\\n"];};
            $i=new AsusSmartDnsInstaller($p.'/managed',fileowner($p),$a,$fetch,$probe);
            if (in_array($argv[3],['stage','stage-hash'],true)) {
                $result=['before'=>$i->installed()];
                try {
                    $result['first']=$i->stageCatalogBundle(str_repeat('a',32));
                    $result['second']=$i->stageCatalogBundle(str_repeat('b',32));
                } catch (Throwable $e) { $result['error']=$e->getMessage(); }
                echo json_encode($result+['after'=>$i->installed(),'calls'=>$calls]);
                exit;
            }
            try{$first=$i->install(str_repeat('a',32));$second=$i->install(str_repeat('b',32));echo json_encode(['first'=>$first,'second'=>$second,'calls'=>$calls,'path'=>$i->binaryDirectory()]);}
            catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}'''
            result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC), str(root), variant], text=True, capture_output=True)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertEqual(result.stderr, '')
            value = json.loads(result.stdout)
            self.assertEqual((root/'existing-dns.conf').read_text(), 'ORIGINAL_DNS')
            self.assertFalse((root/'etc').exists())
            self.assertFalse(list(root.rglob('smartdns.conf')))
            self.assertFalse(list(root.rglob('draft.json')))
            if staging:
                self.assertEqual(value['before'], {'installed': True, 'version': artifact['previous']['version']})
                self.assertEqual(value['after'], value['before'])
                self.assertEqual((active.stat().st_ino, active.read_bytes()), active_before)
                self.assertEqual((managed / 'current').lstat().st_ino, pointer_before)
                self.assertEqual((managed / 'current').readlink().as_posix(), previous_digest)
                self.assertEqual((current / 'smartdns').read_bytes(), previous)
                self.assertFalse(list(managed.glob('.stage-*')))
                cached = managed / artifact['sha256']
                if variant == 'stage':
                    self.assertEqual((cached / 'smartdns').read_bytes(), bytes(binary))
                else:
                    self.assertFalse(cached.exists())
            elif 'error' not in value:
                bundle = Path(value['path'])
                self.assertEqual((bundle/'smartdns').read_bytes(), bytes(binary))
                self.assertEqual((bundle/'lib/ld-musl-arm.so.1').readlink().as_posix(), 'libc.so')
                self.assertFalse((bundle/'S50smartdns').exists())
                self.assertFalse(list((root/'managed').glob('.stage-*')))
            else:
                self.assertFalse((root/'managed/current').exists())
            return value

    def test_verified_bundle_is_idempotent_and_does_not_install_vendor_scripts(self):
        value = self.probe()
        self.assertTrue(value['first']['installed'])
        self.assertEqual(value['first'], value['second'])
        self.assertEqual(value['calls'], 1)

    def test_bad_download_hash_cannot_activate(self):
        self.assertEqual(self.probe('hash')['error'], 'download_hash')

    def test_stage_new_bundle_preserves_installed_engine_and_service_state(self):
        value = self.probe('stage')
        self.assertEqual(value['first']['version'], '1.2026.11.20-0147')
        self.assertEqual(value['first'], value['second'])
        self.assertEqual(value['calls'], 1)

    def test_corrupted_stage_keeps_previous_engine_and_service_state(self):
        value = self.probe('stage-hash')
        self.assertEqual(value['error'], 'download_hash')
        self.assertEqual(value['calls'], 1)

    def test_interruption_after_bundle_publish_can_recover_without_redownloading(self):
        value=self.probe('orphan')
        self.assertIn('first',value)
        self.assertTrue(value['first']['installed'])
        self.assertEqual(value['calls'],0)

    def test_wrong_cpu_cannot_activate(self):
        self.assertEqual(self.probe('elf')['error'], 'unsupported_binary')

    def test_symlink_instead_of_engine_cannot_escape_or_activate(self):
        self.assertEqual(self.probe('link')['error'], 'invalid_package')

    def test_wrong_reported_version_cannot_activate(self):
        self.assertEqual(self.probe('version')['error'], 'unsupported_binary')

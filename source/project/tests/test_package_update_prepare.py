import gzip
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import tarfile
import tempfile
import time
import unittest
from test_dpi_normalize import PHP, PUBLIC


class PackageUpdatePrepareTests(unittest.TestCase):
    def setUp(self):
        self.tmp=tempfile.TemporaryDirectory();self.addCleanup(self.tmp.cleanup)
        self.base=Path(self.tmp.name);self.pkg=self.base/'package.ipk'
        self.candidate={'package_version':'1.3.1-asus6+b11','package':{'family':'aarch64-3.10','filename':'nfqws2-asus_1.3.1-asus6+b11_aarch64-3.10.ipk'}}
        self.package()

    def package(self, **fields):
        control={'Package':'nfqws2-asus','Version':'1.3.1-asus6+b11','Architecture':'aarch64-3.10','Depends':'iptables, libc', 'Conflicts':'nfqws-asus-web','Replaces':'nfqws-asus-web'}
        control.update(fields)
        raw=''.join(f'{k}: {v}\n' for k,v in control.items()).encode();inner=io.BytesIO()
        with tarfile.open(fileobj=inner,mode='w:gz') as archive:
            info=tarfile.TarInfo('./control');info.size=len(raw);archive.addfile(info,io.BytesIO(raw))
        with tarfile.open(self.pkg,'w:gz') as archive:
            for name,data in [('control.tar.gz',inner.getvalue()),('data.tar.gz',gzip.compress(b'\0'*1024)),('debian-binary',b'2.0\n')]:
                info=tarfile.TarInfo(name);info.size=len(data);archive.addfile(info,io.BytesIO(data))
        self.candidate['package'].update(size=self.pkg.stat().st_size,sha256=hashlib.sha256(self.pkg.read_bytes()).hexdigest())

    def status(self, depends='iptables, libc', other=''):
        return 'Package: nfqws2-asus\nVersion: 1.3.1-asus6+b10\nArchitecture: aarch64-3.10\nStatus: install ok installed\nDepends: '+depends+'\n\n'+''.join('Package: '+p+'\nVersion: 1\nStatus: install ok installed\n\n' for p in ['iptables','libc'])+other

    def add_control_members(self, members):
        with tarfile.open(self.pkg) as outer:
            original={m.name:outer.extractfile(m).read() for m in outer if m.isfile()}
        stream=io.BytesIO()
        with tarfile.open(fileobj=stream,mode='w:gz') as target:
            with tarfile.open(fileobj=io.BytesIO(original['control.tar.gz'])) as source:
                for member in source:
                    target.addfile(member,source.extractfile(member))
            for name,data,kind in members:
                info=tarfile.TarInfo(name);info.mode=0o755;info.type=kind
                if kind==tarfile.SYMTYPE:info.linkname='/bin/sh'
                else:info.size=len(data)
                target.addfile(info,io.BytesIO(data) if info.isfile() else None)
        original['control.tar.gz']=stream.getvalue()
        with tarfile.open(self.pkg,'w:gz') as target:
            for name,data in original.items():
                info=tarfile.TarInfo(name);info.size=len(data);target.addfile(info,io.BytesIO(data))
        self.candidate['package'].update(size=self.pkg.stat().st_size,sha256=hashlib.sha256(self.pkg.read_bytes()).hexdigest())

    @staticmethod
    def helper_elf(arm=False, size=64):
        # Header-only fixtures are inspected as bytes and never executed.
        header=bytearray(20);header[:4]=b'\x7fELF';header[4]=1 if arm else 2;header[5]=1
        header[18:20]=(40 if arm else 183).to_bytes(2,'little')
        return bytes(header)+os.urandom(size-20)

    def test_reinstall_bootstrap_is_inspected_without_execution(self):
        self.add_control_members([('busybox-migration-aarch64-3.10',self.helper_elf(size=400000),tarfile.REGTYPE)])
        self.assertIn('value',self.call())
        self.candidate['package']['family']='armv7';self.package(Architecture='all')
        self.add_control_members([(name,self.helper_elf(arm=True),tarfile.REGTYPE) for name in ['busybox-migration-armv7-2.6','busybox-migration-armv7-3.2']])
        for abi in ['armv7-2.6','armv7-3.2']:self.assertIn('value',self.call(abi=abi,machine='armv7l'))

    def test_bootstrap_unknown_foreign_malformed_and_links_are_refused(self):
        for name,data,kind in [
            ('busybox-migration-other',self.helper_elf(),tarfile.REGTYPE),
            ('busybox-migration-armv7-2.6',self.helper_elf(arm=True),tarfile.REGTYPE),
            ('busybox-migration-aarch64-3.10',self.helper_elf(arm=True),tarfile.REGTYPE),
            ('busybox-migration-aarch64-3.10',b'#!/bin/sh\nexit 0',tarfile.REGTYPE),
            ('busybox-migration-aarch64-3.10',b'',tarfile.SYMTYPE),
        ]:
            with self.subTest(name=name,kind=kind):
                self.package();self.add_control_members([(name,data,kind)])
                self.assertEqual(self.call(),{'error':'invalid_package'})

    def test_bootstrap_and_script_size_limits_remain_bounded(self):
        for name,data in [('busybox-migration-aarch64-3.10',self.helper_elf(size=1048577)),('preinst',b'x'*131073)]:
            self.package();self.add_control_members([(name,data,tarfile.REGTYPE)])
            self.assertEqual(self.call(),{'error':'invalid_package'})

    def test_decompressed_control_cannot_exceed_four_mib_even_by_one_byte(self):
        with tarfile.open(self.pkg) as outer:
            members={m.name:outer.extractfile(m).read() for m in outer if m.isfile()}
        raw=gzip.decompress(members['control.tar.gz'])
        members['control.tar.gz']=gzip.compress(raw+b'\0'*(4194305-len(raw)))
        with tarfile.open(self.pkg,'w:gz') as outer:
            for name,data in members.items():
                info=tarfile.TarInfo(name);info.size=len(data);outer.addfile(info,io.BytesIO(data))
        self.candidate['package'].update(size=self.pkg.stat().st_size,sha256=hashlib.sha256(self.pkg.read_bytes()).hexdigest())
        self.assertEqual(self.call(),{'error':'invalid_package'})

    def call(self, action='inspect', *, timeout=10, **kwargs):
        payload={'action':action,'candidate':self.candidate,'status':self.status(), 'abi':'aarch64-3.10','machine':'aarch64',**kwargs}
        code='''if(!is_file($argv[1].'/update-prepare.php')){echo json_encode(['error'=>'missing_prepare']);exit;}
        require $argv[1].'/update-prepare.php';$p=json_decode(stream_get_contents(STDIN),true);
        try{if($p['action']==='inspect')$v=AsusUpdatePackage::inspect($argv[2],$p['candidate'],$p['status'],$p['abi'],$p['machine'],$argv[3],(int)$argv[5]);
        elseif($p['action']==='space')$v=AsusUpdatePackage::space($p['free'],$p['ipk'],$p['snapshot'],$p['runtime']);
        elseif($p['action']==='estimate')$v=AsusUpdateSnapshot::estimate($argv[3],(int)$argv[5]);
        elseif($p['action']==='snapshot')$v=AsusUpdateSnapshot::capture($argv[3],$argv[4],(int)$argv[5]);
        else $v=AsusUpdateSnapshot::verify($argv[3],$argv[4],(int)$argv[5],$p['allow_defaults']??false);echo json_encode(['value'=>$v]);
        }catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}'''
        r=subprocess.run([PHP,'-n','-d','memory_limit=16M','-r',code,str(PUBLIC),str(self.pkg),str(self.base/'opt'),str(self.base/'backup'),str(os.getuid())],input=json.dumps(payload),capture_output=True,text=True,timeout=timeout)
        self.assertEqual(r.returncode,0,r.stderr);self.assertEqual(r.stderr,'');return json.loads(r.stdout)

    def test_exact_ipk_and_installed_dependencies_are_required(self):
        result=self.call();self.assertIn('value',result);self.assertEqual(result['value']['Version'],'1.3.1-asus6+b11')
        self.assertEqual(self.call(status=self.status().replace('Package: libc','Package: missing')),{'error':'missing_dependencies'})

    def resume_fixture(self):
        script=b'#!/bin/sh\nexit 0\n'
        self.add_control_members([('postinst',script,tarfile.REGTYPE)])
        self.candidate['action']='configure'
        info=self.base/'opt/lib/opkg/info';info.mkdir(parents=True)
        self.postinst=info/'nfqws2-asus.postinst';self.postinst.write_bytes(script);self.postinst.chmod(0o755)
        payload=self.base/'opt/lib/nfqws2-asus/helper.sh';payload.parent.mkdir(parents=True);payload.write_bytes(b'#!/bin/sh\nexit 0\n');payload.chmod(0o755);self.immutable=payload
        (self.base/'opt').chmod(0o755)
        for directory in (self.base/'opt').rglob('*'):
            if directory.is_dir():directory.chmod(0o755)
        self.payload({'opt/lib/nfqws2-asus/helper.sh':(payload.read_bytes(),0o755)})
        return self.status().replace('+b10','+b11').replace('Status: install ok installed','Status: install user unpacked',1)

    def payload(self, files, directories=()):
        with tarfile.open(self.pkg) as outer:members={m.name:outer.extractfile(m).read() for m in outer if m.isfile()}
        stream=io.BytesIO()
        with tarfile.open(fileobj=stream,mode='w:gz',format=tarfile.USTAR_FORMAT) as archive:
            for name in directories:
                info=tarfile.TarInfo(name);info.mode=0o755;info.type=tarfile.DIRTYPE;archive.addfile(info)
            for name,(raw,mode) in files.items():
                info=tarfile.TarInfo(name);info.size=len(raw);info.mode=mode;archive.addfile(info,io.BytesIO(raw))
        members['data.tar.gz']=stream.getvalue()
        with tarfile.open(self.pkg,'w:gz') as outer:
            for name,data in members.items():
                info=tarfile.TarInfo(name);info.size=len(data);outer.addfile(info,io.BytesIO(data))
        self.candidate['package'].update(size=self.pkg.stat().st_size,sha256=hashlib.sha256(self.pkg.read_bytes()).hexdigest())

    def test_verified_same_version_own_unpacked_can_resume_configuration(self):
        status=self.resume_fixture()
        self.assertIn('value',self.call(status=status))

    def test_resume_preserves_declared_lua_edits_but_requires_intact_factory_closure(self):
        self.addCleanup(os.umask,os.umask(0o022))
        status=self.resume_fixture()
        active=self.base/'opt/etc/nfqws2/lua/stock.lua'
        factory=self.base/'opt/share/nfqws2-asus/factory/lua/stock.lua'
        for path,raw in [(active,b'-- owner edit\n'),(factory,b'-- factory\n')]:
            path.parent.mkdir(parents=True,exist_ok=True);path.write_bytes(raw);path.chmod(0o600 if path==active else 0o644)
        self.add_control_members([('conffiles',b'/opt/etc/nfqws2/lua/stock.lua\n',tarfile.REGTYPE)])
        self.payload({'opt/lib/nfqws2-asus/helper.sh':(self.immutable.read_bytes(),0o755),
                      'opt/etc/nfqws2/lua/stock.lua':(b'-- factory\n',0o644),
                      'opt/share/nfqws2-asus/factory/lua/stock.lua':(b'-- factory\n',0o644)})
        self.assertIn('value',self.call(status=status))
        self.assertEqual(active.read_bytes(),b'-- owner edit\n')
        factory.write_bytes(b'-- tampered factory\n')
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})
        factory.write_bytes(b'-- factory\n')
        active.unlink();active.symlink_to(factory)
        self.assertEqual(self.call(status=status),{'error':'invalid_state'})

    def test_resume_never_exempts_undeclared_lua_or_missing_factory_payload(self):
        self.addCleanup(os.umask,os.umask(0o022))
        status=self.resume_fixture();active=self.base/'opt/etc/nfqws2/lua/stock.lua'
        active.parent.mkdir(parents=True);active.write_bytes(b'-- owner edit\n');active.chmod(0o600)
        self.payload({'opt/lib/nfqws2-asus/helper.sh':(self.immutable.read_bytes(),0o755),'opt/etc/nfqws2/lua/stock.lua':(b'-- factory\n',0o644)})
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})
        self.add_control_members([('conffiles',b'/opt/etc/nfqws2/lua/stock.lua\n',tarfile.REGTYPE)])
        self.assertIn(self.call(status=status).get('error'),['invalid_package','recovery_required'])

    def test_legacy_resume_preserves_edited_lua_with_signed_factory_pair_without_conffiles(self):
        self.addCleanup(os.umask,os.umask(0o022))
        status=self.resume_fixture()
        active=self.base/'opt/etc/nfqws2/lua/stock.lua'
        factory=self.base/'opt/share/nfqws2-asus/factory/lua/stock.lua'
        for path,raw in [(active,b'-- owner strategy\n'),(factory,b'-- original factory\n')]:
            path.parent.mkdir(parents=True,exist_ok=True);path.write_bytes(raw);path.chmod(0o644)
        original_active=active.read_bytes()
        files={'opt/lib/nfqws2-asus/helper.sh':(self.immutable.read_bytes(),0o755),
               'opt/etc/nfqws2/lua/stock.lua':(b'-- original factory\n',0o644),
               'opt/share/nfqws2-asus/factory/lua/stock.lua':(b'-- original factory\n',0o644)}
        for entries in [files,dict(reversed(list(files.items())))]:
            self.payload(entries)
            self.assertIn('value',self.call(status=status))
            self.assertEqual(active.read_bytes(),original_active)
        factory.write_bytes(b'-- changed factory\n')
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})
        factory.write_bytes(b'-- original factory\n')
        self.immutable.write_bytes(b'changed executable')
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})

    def test_legacy_resume_requires_signed_active_and_factory_lua_to_match(self):
        self.addCleanup(os.umask,os.umask(0o022))
        status=self.resume_fixture()
        active=self.base/'opt/etc/nfqws2/lua/stock.lua'
        factory=self.base/'opt/share/nfqws2-asus/factory/lua/stock.lua'
        for path in [active,factory]:
            path.parent.mkdir(parents=True,exist_ok=True);path.write_bytes(b'-- original factory\n');path.chmod(0o644)
        self.payload({'opt/lib/nfqws2-asus/helper.sh':(self.immutable.read_bytes(),0o755),
                      'opt/etc/nfqws2/lua/stock.lua':(b'-- DIFFERENT\n',0o644),
                      'opt/share/nfqws2-asus/factory/lua/stock.lua':(b'-- original factory\n',0o644)})
        self.assertEqual(self.call(status=status),{'error':'invalid_package'})

    def test_resume_rejects_other_pending_rows_and_wrong_version(self):
        status=self.resume_fixture()
        self.assertEqual(self.call(status=status+'Package: other\nVersion: 1\nStatus: install user unpacked\n'),{'error':'pending_packages'})
        self.assertEqual(self.call(status=status.replace('+b11','+b10')),{'error':'recovery_required'})

    def test_resume_refuses_changed_or_linked_installed_postinst(self):
        status=self.resume_fixture();self.postinst.write_bytes(b'#!/bin/sh\nexit 7\n')
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})
        outside=self.base/'outside';outside.write_bytes(b'#!/bin/sh\nexit 0\n');self.postinst.unlink();self.postinst.symlink_to(outside)
        self.assertEqual(self.call(status=status),{'error':'invalid_state'})

    def test_resume_refuses_changed_script_mode_or_writable_payload_directory(self):
        status=self.resume_fixture();self.postinst.chmod(0o644)
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})
        self.postinst.chmod(0o755);self.immutable.parent.chmod(0o777)
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})

    def test_resume_never_replays_unconsumed_migration_over_current_settings(self):
        status=self.resume_fixture();migration=self.base/'opt/etc/nfqws2-asus-migration';(migration/'snapshot').mkdir(parents=True)
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})
        (migration/'data-restored').write_text('Original data restored.\n');(migration/'data-restored').chmod(0o600)
        self.assertIn('value',self.call(status=status))

    def test_resume_requires_entire_immutable_payload_but_preserves_mutable_auth(self):
        status=self.resume_fixture();self.immutable.write_bytes(b'changed helper')
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})
        self.immutable.write_bytes(b'#!/bin/sh\nexit 0\n');self.immutable.chmod(0o644)
        self.assertEqual(self.call(status=status),{'error':'recovery_required'})
        self.immutable.chmod(0o755)
        auth=self.base/'opt/etc/nfqws-asus-web/auth.json';auth.parent.mkdir(parents=True);auth.write_bytes(b'CUSTOM PRIVATE AUTH')
        self.payload({'opt/lib/nfqws2-asus/helper.sh':(self.immutable.read_bytes(),0o755),'opt/etc/nfqws-asus-web/auth.json':(b'factory default',0o600)})
        self.assertIn('value',self.call(status=status));self.assertEqual(auth.read_bytes(),b'CUSTOM PRIVATE AUTH')

    def test_resume_accepts_real_builder_directory_headers_with_one_trailing_slash(self):
        status=self.resume_fixture()
        self.payload({'opt/lib/nfqws2-asus/helper.sh':(self.immutable.read_bytes(),0o755)},directories=['opt/','opt/lib/','opt/lib/nfqws2-asus/'])
        self.assertIn('value',self.call(status=status))

    def test_user_installed_flag_is_healthy_but_hold_is_not_automatically_changed(self):
        self.assertIn('value',self.call(status=self.status().replace('install ok installed','install user installed')))
        for flag in ['hold','noprune','prefer','hold,user','prefer,user']:
            with self.subTest(flag=flag):
                self.assertEqual(self.call(status=self.status().replace('install ok installed',f'install {flag} installed',1)),{'error':'pending_packages'})

    # Entware opkg d038e5b6 emits these rows for `flag hold` / `flag noprune`.
    # Its persistent flag serializer orders hold,noprune,prefer,user; ok stands
    # alone. Auto-Installed is a separate field, not an unfinished status.
    OPKG_POLICY_FLAGS=['ok','hold','noprune','prefer','user','hold,noprune','hold,prefer','hold,user',
                       'noprune,prefer','noprune,user','prefer,user','hold,noprune,prefer',
                       'hold,noprune,user','hold,prefer,user','noprune,prefer,user','hold,noprune,prefer,user']

    @staticmethod
    def foreign_record(flag, state='installed', want='install'):
        return f'Package: foreign\nVersion: 1\nStatus: {want} {flag} {state}\nArchitecture: all\nAuto-Installed: yes\n\n'

    def test_foreign_installed_and_absent_policy_flags_are_not_pending_packages(self):
        for state in ['installed','not-installed','config-files']:
            for flag in self.OPKG_POLICY_FLAGS:
                with self.subTest(state=state,flag=flag):
                    self.assertIn('value',self.call(status=self.status(other=self.foreign_record(flag,state))))

    def test_installed_community_entware_package_with_underscore_does_not_block_update(self):
        record='Package: tailscale_nohf\nVersion: 1.90.6-1\nStatus: install user installed\nArchitecture: armv7-2.6\n\n'
        self.assertIn('value',self.call(status=self.status(other=record)))
        self.assertEqual(self.call(status=self.status(other=record.replace('user installed','user unpacked'))),{'error':'pending_packages'})
        self.assertEqual(self.call(status=self.status(other=record+record)),{'error':'pending_packages'})

    def test_foreign_package_name_cannot_contain_path_or_command_characters(self):
        for name in ['../tailscale_nohf','tailscale/nohf','tailscale nohf','tailscale;nohf','tailscale$(id)','_tailscale']:
            with self.subTest(name=name):
                self.assertEqual(self.call(status=self.status(other=self.foreign_record('user').replace('Package: foreign','Package: '+name))),{'error':'pending_packages'})

    def test_held_or_preferred_dependency_is_still_installed(self):
        for flag in self.OPKG_POLICY_FLAGS:
            with self.subTest(flag=flag):
                status=self.status().replace('Package: libc\nVersion: 1\nStatus: install ok installed',
                                            f'Package: libc\nVersion: 1\nStatus: install {flag} installed\nAuto-Installed: yes')
                self.assertIn('value',self.call(status=status))
        status=self.status().replace('Package: libc\nVersion: 1\nStatus: install ok installed',
                                    'Package: libc\nVersion: 1\nStatus: install hold not-installed')
        self.assertEqual(self.call(status=status),{'error':'missing_dependencies'})

    def test_foreign_flag_validation_cannot_hide_pending_or_malformed_records(self):
        for state in ['installed','not-installed','config-files']:
            for flag in ['reinstreq','obsolete','replace','unknown','','ok,user','hold,hold','user,hold',
                         'user,prefer','hold,','hold,,user',',user','hold,reinstreq']:
                with self.subTest(state=state,flag=flag):
                    self.assertEqual(self.call(status=self.status(other=self.foreign_record(flag,state))),{'error':'pending_packages'})
        for state in ['unpacked','half-installed','half-configured','post-inst-failed','removal-failed']:
            for flag in ['ok','hold','hold,noprune,prefer,user']:
                with self.subTest(state=state,flag=flag):
                    self.assertEqual(self.call(status=self.status(other=self.foreign_record(flag,state))),{'error':'pending_packages'})
        self.assertEqual(self.call(status=self.status(other=self.foreign_record('ok',want='hold'))),{'error':'pending_packages'})

    def test_fully_installed_own_package_can_retry_after_opkg_preinstall_abort(self):
        for flag in ['ok','user']:
            with self.subTest(flag=flag):
                status=self.status().replace('Status: install ok installed',f'Status: deinstall {flag} installed',1)
                self.assertIn('value',self.call(status=status))

    def test_dependency_removal_and_own_purge_are_not_update_retries(self):
        status=self.status().replace('Package: libc\nVersion: 1\nStatus: install ok installed','Package: libc\nVersion: 1\nStatus: deinstall user installed')
        self.assertEqual(self.call(status=status),{'error':'missing_dependencies'})
        status=self.status().replace('Status: install ok installed','Status: purge user installed',1)
        self.assertEqual(self.call(status=status),{'error':'unsupported_version'})

    def test_obsolete_uninstalled_version_does_not_shadow_the_installed_package(self):
        obsolete='Package: nfqws2-asus\nVersion: 1.3.1-asus6+b7\nStatus: install prefer,user not-installed\n\n'
        for status in [obsolete+self.status(),self.status()+obsolete]:
            with self.subTest(status=status):self.assertIn('value',self.call(status=status))

    def test_uninstalled_record_cannot_hide_pending_or_unknown_flags(self):
        for state in ['install hold not-installed','install unknown not-installed','install user unpacked']:
            with self.subTest(state=state):
                record='Package: nfqws2-asus\nVersion: 1.3.1-asus6+b7\nStatus: '+state+'\n\n'
                self.assertEqual(self.call(status=self.status()+record),{'error':'pending_packages'})

    def test_two_installed_versions_are_still_an_invalid_database(self):
        self.assertEqual(self.call(status=self.status()+self.status().split('\n\n')[0]+'\n\n'),{'error':'pending_packages'})

    def test_old_dependency_removal_and_foreign_pending_configuration_are_refused(self):
        self.assertEqual(self.call(status=self.status('iptables, libc, old-auto-dep')),{'error':'dependency_change'})
        self.assertEqual(self.call(status=self.status(other='Package: other\nVersion: 1\nStatus: install ok unpacked\n')),{'error':'pending_packages'})

    def test_unknown_or_incompatible_primary_abi_and_cpu_refused(self):
        for abi,machine in [('armv7-2.6','armv7l'),('armv7-3.2','armv7l'),('mipsel-3.4','mips'),('aarch64-3.10','x86_64')]:
            self.assertEqual(self.call(abi=abi,machine=machine),{'error':'unsupported_abi'})
        self.candidate['package']['family']='armv7';self.package(Architecture='all')
        for abi in ['armv7-2.6','armv7-3.2']:self.assertIn('value',self.call(abi=abi,machine='armv7l'))

    def test_wrong_package_version_arch_and_dependency_grammar_refused(self):
        for changes in [{'Package':'other'},{'Version':'1.3.1-asus6+b9'},{'Architecture':'all'},{'Depends':'libc | evil'},{'Replaces':'other'}]:
            self.package(**changes)
            self.assertIn('error',self.call(),changes)

    def test_hash_size_and_truncated_archive_refused_without_extracting_scripts(self):
        self.pkg.write_bytes(self.pkg.read_bytes()+b'x')
        self.assertEqual(self.call(),{'error':'download_size'})
        self.candidate['package']['size']=self.pkg.stat().st_size
        self.assertEqual(self.call(),{'error':'download_hash'})
        self.pkg.write_bytes(b'not a tar archive');self.candidate['package'].update(size=self.pkg.stat().st_size,sha256=hashlib.sha256(self.pkg.read_bytes()).hexdigest())
        self.assertEqual(self.call(),{'error':'invalid_package'})

    def test_tiny_header_member_cannot_allocate_an_unbounded_decompressed_buffer(self):
        with tarfile.open(self.pkg) as archive:control=archive.extractfile('control.tar.gz').read()
        with tarfile.open(self.pkg,'w:gz') as archive:
            for name,data in [('control.tar.gz',control),('debian-binary',b'X'*(20*1024*1024)),('data.tar.gz',gzip.compress(b'\0'*1024))]:
                info=tarfile.TarInfo(name);info.size=len(data);archive.addfile(info,io.BytesIO(data))
        self.candidate['package'].update(size=self.pkg.stat().st_size,sha256=hashlib.sha256(self.pkg.read_bytes()).hexdigest())
        self.assertEqual(self.call(),{'error':'invalid_package'})

    def test_space_includes_copy_backup_runtime_and_reserve(self):
        self.assertEqual(self.call('space',free=16*1024*1024+299,ipk=100,snapshot=100,runtime=100),{'error':'insufficient_space'})
        self.assertEqual(self.call('space',free=16*1024*1024+300,ipk=100,snapshot=100,runtime=100),{'value':True})

    def fixture(self):
        opt=self.base/'opt';config=opt/'etc/nfqws2';config.mkdir(parents=True)
        (config/'nfqws2.conf').write_text('PRIVATE_CONFIG');(config/'nfqws2.conf').chmod(0o640)
        lists=config/'lists';lists.mkdir();(lists/'domains.list').write_text('example.com\n')
        web=opt/'etc/nfqws-asus-web';web.mkdir();(web/'auth.json').write_text('{"SECRET":"PRIVATE"}');(web/'auth.json').chmod(0o600)
        (web/'unrelated').write_text('NOT_A_CONFIG')
        return opt,config,web

    def test_snapshot_copies_allowed_files_with_mode_and_hash_and_detects_later_edit(self):
        opt,config,web=self.fixture();result=self.call('snapshot');self.assertIn('value',result)
        self.assertEqual((self.base/'backup/etc/nfqws2/nfqws2.conf').read_text(),'PRIVATE_CONFIG')
        self.assertEqual((self.base/'backup/etc/nfqws2/nfqws2.conf').stat().st_mode&0o777,0o640)
        self.assertFalse((self.base/'backup/etc/nfqws-asus-web/unrelated').exists())
        self.assertEqual(self.call('verify'),{'value':True})
        (config/'nfqws2.conf').write_text('EDITED')
        self.assertEqual(self.call('verify'),{'error':'settings_changed'})

    def test_snapshot_symlink_never_reads_target_and_low_space_never_creates_backup(self):
        opt,config,web=self.fixture();outside=self.base/'outside';outside.write_text('PRIVATE_OUTSIDE')
        (config/'linked.conf').symlink_to(outside)
        self.assertEqual(self.call('snapshot'),{'error':'invalid_state'})
        self.assertFalse((self.base/'backup/etc/nfqws2/linked.conf').exists())
    def test_postflight_allows_package_defaults_but_never_active_settings_to_change(self):
        opt,config,web=self.fixture();stock=config/'nfqws2.conf.notactive';stock.write_text('old template');stock.chmod(0o600)
        self.assertIn('value',self.call('snapshot'));stock.write_text('new package template')
        self.assertEqual(self.call('verify'),{'error':'settings_changed'})
        self.assertEqual(self.call('verify',allow_defaults=True),{'value':True})
        (config/'nfqws2.conf').write_text('changed active settings')
        self.assertEqual(self.call('verify',allow_defaults=True),{'error':'settings_changed'})

    def test_only_engine_owned_list_files_are_accepted_as_delegated_settings(self):
        code="require $argv[1].'/update-prepare.php';if(!method_exists('AsusUpdateSnapshot','ownerAllowed')){echo 'missing';exit;} $m=new ReflectionMethod('AsusUpdateSnapshot','ownerAllowed');echo json_encode([$m->invoke(null,'etc/nfqws2/lists/auto.list',['uid'=>65534,'mode'=>0100766],0),$m->invoke(null,'etc/nfqws2/lists/auto.list-opkg.backup',['uid'=>65534,'mode'=>0100766],0),$m->invoke(null,'etc/nfqws2/nfqws2.conf',['uid'=>65534,'mode'=>0100644],0),$m->invoke(null,'etc/nfqws-asus-web/auth.json',['uid'=>65534,'mode'=>0100600],0),$m->invoke(null,'etc/nfqws2/lists',['uid'=>65534,'mode'=>0040755],0),$m->invoke(null,'etc/nfqws2/lists/user.list',['uid'=>123,'mode'=>0100644],0)]);"
        r=subprocess.run([PHP,'-n','-r',code,str(PUBLIC)],capture_output=True,text=True,timeout=5)
        self.assertEqual(r.returncode,0,r.stderr);self.assertEqual(r.stdout,'[true,true,false,false,false,false]')
    def profile_library(self, per_profile, length):
        opt,config,web=self.fixture()
        for slot in range(4):
            folder=config/'device-profiles'/('saved-'+format(slot,'016x'))/'lists';folder.mkdir(parents=True)
            for i in range(per_profile):
                name=str(i).zfill(3)+'x'*(length-3);(folder/name).write_text('example.org\n')
        return opt
    def test_library_snapshot_over_512_files_is_verifiable(self):
        self.profile_library(128,32)
        self.assertIn('value',self.call('snapshot'));self.assertEqual(self.call('verify'),{'value':True})
    def test_large_library_manifest_is_verifiable_and_estimated_before_capture(self):
        self.profile_library(120,128)
        self.assertIn('value',self.call('snapshot'))
        self.assertGreater((self.base/'backup/snapshot.json').stat().st_size,131072)
        self.assertEqual(self.call('verify'),{'value':True})
    def test_large_library_snapshot_is_accepted_by_rollback_settings_validator(self):
        self.profile_library(120,128);self.assertIn('value',self.call('snapshot'))
        code="require $argv[1].'/update-prepare.php';require $argv[1].'/update-rollback.php';$p=$argv[2].'/snapshot.json';$s=stat($p);$meta=['mode'=>$s['mode']&0777,'size'=>$s['size'],'sha256'=>hash_file('sha256',$p),'uid'=>$s['uid'],'gid'=>$s['gid']];$m=new ReflectionMethod('AsusUpdateRollback','settings');try{$v=$m->invoke(null,$argv[2],['settings'=>$meta],(int)$argv[3]);echo count($v['files']);}catch(Throwable $e){echo $e->getMessage();}"
        r=subprocess.run([PHP,'-n','-r',code,str(PUBLIC),str(self.base/'backup'),str(os.getuid())],capture_output=True,text=True,timeout=10)
        self.assertEqual(r.returncode,0,r.stderr);self.assertGreater(int(r.stdout),480)
    def test_snapshot_preserves_large_picker_history(self):
        _, config, _ = self.fixture()
        for job in range(28):
            history = config / 'strategy-picker' / f'{job:032x}'
            history.mkdir(parents=True)
            for entry in range(245):
                (history / f'round-{entry}.json').write_bytes(b'{}')

        self.assertIn('value', self.call('estimate'))
        self.assertIn('value', self.call('snapshot'))
        self.assertEqual(self.call('verify'), {'value': True})
        self.assertEqual(
            (self.base / 'backup/etc/nfqws2/strategy-picker' / f'{27:032x}' / 'round-244.json').read_bytes(),
            b'{}',
        )
    def test_large_snapshot_streams_and_verifies_under_php_memory_limit(self):
        opt, config, web = self.fixture()
        contents = b'example.org\n'
        total = sum(path.stat().st_size for path in (
            config / 'nfqws2.conf', config / 'lists/domains.list', web / 'auth.json',
        ))
        for job in range(115):
            folder = config / 'strategy-picker' / f'{job:032x}' / f'saved-{job:016x}' / 'lists'
            folder.mkdir(parents=True)
            for entry in range(120):
                name = f'measured-resource-{job:016x}-{entry:032x}-video-reference.list'
                (folder / name).write_bytes(contents)
                total += len(contents)

        self.assertEqual(self.call('estimate', timeout=60), {'value': total})
        captured = self.call('snapshot', timeout=60)
        self.assertIn('value', captured)
        self.assertEqual(captured['value']['total'], total)
        backup = self.base / 'backup'
        header = backup / 'snapshot-v2.json'
        index = backup / 'snapshot-files.jsonl'
        for manifest in (header, index):
            self.assertFalse(manifest.is_symlink())
            info = manifest.stat()
            self.assertEqual((info.st_mode & 0o777, info.st_uid, info.st_nlink), (0o600, os.getuid(), 1))
        index_size = index.stat().st_size
        self.assertGreater(index_size, 2 * 1024 * 1024)
        self.assertEqual(self.call('verify', timeout=60), {'value': True})

        with index.open('ab') as stream:
            stream.write(b'{}\n')
        self.assertEqual(self.call('verify', timeout=60), {'error': 'invalid_state'})
        with index.open('r+b') as stream:
            stream.truncate(index_size)

        live = folder / name
        backed_up = backup / live.relative_to(opt)
        self.assertEqual(backed_up.read_bytes(), contents)
        outside = self.base / 'outside.list'
        backed_up.rename(outside)
        backed_up.symlink_to(outside)
        self.assertEqual(self.call('verify', timeout=60), {'error': 'invalid_state'})
        self.assertEqual(outside.read_bytes(), contents)
        self.assertEqual(live.read_bytes(), contents)

    def test_profile_learning_lists_are_preserved_without_accepting_other_delegated_files(self):
        code="require $argv[1].'/update-prepare.php';$m=new ReflectionMethod('AsusUpdateSnapshot','ownerAllowed');$base='etc/nfqws2/device-profiles/';$out=[];foreach([['saved-0123456789abcdef/lists/auto.list',0100644],['stock/lists/custom-auto.list',0100644],['saved-0123456789abcdef/lua/injected.lua',0100644],['bad-id/lists/auto.list',0100644],['saved-0123456789abcdef/lists/auto.list',0100666],['saved-0123456789abcdef/lists',0040755]]as [$p,$mode])$out[]=$m->invoke(null,$base.$p,['uid'=>65534,'mode'=>$mode],0);echo json_encode($out);"
        r=subprocess.run([PHP,'-n','-r',code,str(PUBLIC)],capture_output=True,text=True,timeout=5)
        self.assertEqual(r.returncode,0,r.stderr);self.assertEqual(r.stdout,'[true,true,false,false,false,false]')

    def test_update_snapshot_accepts_learning_lists_from_picker_runs(self):
        job = '0123456789abcdef' * 2
        base = f'etc/nfqws2/strategy-picker/{job}/saved-0123456789abcdef'
        cases = [
            (f'{base}/lists/auto.list', 0o100644, 65534, True),
            (f'{base}/lists/synthesis-auto.list', 0o100644, 65534, True),
            (f'{base}/lists/custom-auto.list', 0o100644, 65534, True),
            (f'{base}/lists/auto.list', 0o100664, 65534, False),
            (f'{base}/lists/auto.list', 0o120777, 65534, False),
            (f'{base}/lists/auto.list', 0o100644, 1000, False),
            (f'{base}/lists', 0o040755, 65534, False),
            (f'{base}/lua/custom.lua', 0o100644, 65534, False),
            (f'{base}/lists/imported/auto.list', 0o100644, 65534, False),
            (f'{base}/lists/..', 0o100644, 65534, False),
            (f'etc/nfqws2/strategy-picker/{job[:-1]}/saved-0123456789abcdef/lists/auto.list', 0o100644, 65534, False),
        ]
        code = """
        require $argv[1].'/update-prepare.php';
        $predicate = new ReflectionMethod('AsusUpdateSnapshot', 'ownerAllowed');
        $results = [];
        foreach (json_decode($argv[2], true) as [$path, $mode, $uid, $expected]) {
            $results[] = $predicate->invoke(null, $path, ['mode' => $mode, 'uid' => $uid], 0);
        }
        echo json_encode($results, JSON_THROW_ON_ERROR);
        """
        result = subprocess.run(
            [PHP, '-n', '-r', code, str(PUBLIC), json.dumps(cases)],
            capture_output=True, text=True, timeout=5,
        )
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(json.loads(result.stdout), [expected for *_, expected in cases])

    def test_snapshot_tracks_original_owner_and_group_but_keeps_backup_private(self):
        opt,config,web=self.fixture();self.assertIn('value',self.call('snapshot'))
        snapshot=json.loads((self.base/'backup/snapshot.json').read_text());row=snapshot['files']['etc/nfqws2/nfqws2.conf']
        self.assertEqual(row.get('uid'),os.getuid());self.assertEqual(row.get('gid'),(config/'nfqws2.conf').stat().st_gid)
        self.assertEqual((self.base/'backup/etc/nfqws2/nfqws2.conf').stat().st_uid,os.getuid())
    def stock_baseline(self,opt,resources):
        folder=opt/'share/nfqws2-asus';folder.mkdir(parents=True,exist_ok=True)
        (folder/'report-baseline.json').write_text(json.dumps({'schema_version':1,'resources':{name:{'sha256':hashlib.sha256(value.encode()).hexdigest(),'bytes':len(value)} for name,value in resources.items()}}));(folder/'report-baseline.json').chmod(0o644)
    def test_packaged_hostlist_is_backed_up_and_an_edit_is_detected(self):
        opt, config, _ = self.fixture()
        stock = 'packaged domains'
        name = 'z2-pack-' + hashlib.sha256(stock.encode()).hexdigest() + '.list.gz'
        path = config/'lists'/name
        path.parent.mkdir(exist_ok=True)
        path.write_text(stock)
        self.stock_baseline(opt, {'lists/'+name: stock})
        snapshot = self.call('snapshot')
        self.assertIn('value', snapshot, snapshot)
        self.assertNotIn('etc/nfqws2/lists/'+name, snapshot['value']['package_resources'])
        path.write_text('owner edit')
        self.assertEqual(self.call('verify', allow_defaults=True), {'error':'settings_changed'})

    def test_stock_resources_may_change_be_added_or_removed_after_install(self):
        opt,config,web=self.fixture();(config/'lua').mkdir();(config/'blobs').mkdir()
        (config/'lua/stock.lua').write_text('old');(config/'blobs/obsolete.bin').write_text('obsolete');(config/'lua/custom.lua').write_text('CUSTOM')
        self.stock_baseline(opt,{'lua/stock.lua':'old','blob/obsolete.bin':'obsolete'})
        self.assertIn('value',self.call('snapshot'))
        (config/'lua/stock.lua').write_text('new');(config/'blobs/obsolete.bin').unlink();(config/'lua/added.lua').write_text('added')
        self.stock_baseline(opt,{'lua/stock.lua':'new','lua/added.lua':'added'})
        self.assertEqual(self.call('verify'),{'error':'settings_changed'})
        self.assertEqual(self.call('verify',allow_defaults=True),{'value':True})
        (config/'lua/custom.lua').write_text('OVERWRITTEN');self.assertEqual(self.call('verify',allow_defaults=True),{'error':'settings_changed'})
    def test_customized_stock_resources_are_settings_and_survive_factory_updates(self):
        opt,config,web=self.fixture();(config/'lua').mkdir();(config/'blobs').mkdir()
        (config/'lua/stock.lua').write_text('MY CUSTOMIZATION')
        (config/'blobs/stock.bin').write_text('MY BLOB')
        self.stock_baseline(opt,{'lua/stock.lua':'original stock','blob/stock.bin':'original blob'})
        result=self.call('snapshot');self.assertIn('value',result)
        self.assertFalse(result['value']['package_resources'])
        self.assertEqual((self.base/'backup/etc/nfqws2/lua/stock.lua').read_text(),'MY CUSTOMIZATION')
        self.stock_baseline(opt,{'lua/stock.lua':'new stock','blob/stock.bin':'new blob'})
        self.assertEqual(self.call('verify',allow_defaults=True),{'value':True})
        (config/'lua/stock.lua').write_text('new stock')
        self.assertEqual(self.call('verify',allow_defaults=True),{'error':'settings_changed'})

    def test_existing_edit_matching_next_factory_is_still_verified_as_saved_settings(self):
        opt,config,web=self.fixture();(config/'lua').mkdir()
        (config/'lua/stock.lua').write_text('already updated by owner')
        (config/'lua/stock.lua').chmod(0o644)  # Ensure the later chmod changes the mode even under umask 077.
        self.stock_baseline(opt,{'lua/stock.lua':'old stock'})
        self.assertIn('value',self.call('snapshot'))
        self.stock_baseline(opt,{'lua/stock.lua':'already updated by owner'})
        self.assertEqual(self.call('verify',allow_defaults=True),{'value':True})
        (config/'lua/stock.lua').chmod(0o600)
        self.assertEqual(self.call('verify',allow_defaults=True),{'error':'settings_changed'})

    def test_edited_resource_changed_after_capture_is_not_accepted(self):
        opt,config,web=self.fixture();(config/'lua').mkdir()
        (config/'lua/stock.lua').write_text('first edit')
        self.stock_baseline(opt,{'lua/stock.lua':'factory'})
        self.assertIn('value',self.call('snapshot'))
        (config/'lua/stock.lua').write_text('later edit')
        self.assertEqual(self.call('verify'),{'error':'settings_changed'})

    def test_missing_declared_factory_resource_is_still_refused(self):
        opt,config,web=self.fixture()
        self.stock_baseline(opt,{'lua/missing.lua':'factory'})
        self.assertEqual(self.call('snapshot'),{'error':'settings_changed'})


class PackageUpdateCoordinatorTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp=tempfile.TemporaryDirectory();cls.key=Path(cls.tmp.name)/'key.pem'
        subprocess.run(['openssl','genpkey','-algorithm','RSA','-pkeyopt','rsa_keygen_bits:3072','-out',str(cls.key)],check=True,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        cls.public=subprocess.check_output(['openssl','pkey','-in',str(cls.key),'-pubout']).decode()
    @classmethod
    def tearDownClass(cls):cls.tmp.cleanup()
    def setUp(self):
        self.fixture=PackageUpdatePrepareTests('test_exact_ipk_and_installed_dependencies_are_required');self.fixture.setUp();self.addCleanup(self.fixture.doCleanups)
        self.base=self.fixture.base;opt,config,web=self.fixture.fixture()
        (opt/'lib/opkg').mkdir(parents=True);(opt/'lib/opkg/status').write_text(self.fixture.status())
        self.manifest={'schema_version':1,'package_version':'1.3.1-asus6+b11','core_version':'1.3.1-asus6','web_version':'0.1.4','build':11,'notes':'Real test release.','packages':[self.fixture.candidate['package']]}
    def call(self, commands, error=None, free=100000000, installed_key=False, archived=False):
        import base64
        raw=json.dumps(self.manifest,separators=(',',':'));sig=base64.b64encode(subprocess.check_output(['openssl','dgst','-sha256','-sign',str(self.key)],input=raw.encode())).decode()
        payload={'json':raw,'signature':sig,'public':None if installed_key else self.public,'commands':commands,'error':error,'free':free}
        if archived:
            newer=json.loads(raw);newer.update(package_version='1.3.1-asus6+b12',build=12);newer['packages'][0]['filename']='nfqws2-asus_1.3.1-asus6+b12_aarch64-3.10.ipk'
            latest=json.dumps(newer,separators=(',',':'));latest_sig=base64.b64encode(subprocess.check_output(['openssl','dgst','-sha256','-sign',str(self.key)],input=latest.encode())).decode()
            payload.update(latest_json=latest,latest_signature=latest_sig)
        if installed_key:
            resource=self.base/'resources';resource.mkdir(exist_ok=True)
            (resource/'update-release-key.pem').write_text(self.public)
        php=os.environ.get('PHP_TLS_TEST_BINARY',PHP);extension=os.environ.get('PHP_OPENSSL_TEST_EXTENSION')
        code='''require $argv[1].'/update-prepare.php';if(!class_exists('AsusUpdatePrepare')){echo json_encode(['error'=>'missing_coordinator']);exit;}
        $p=json_decode(stream_get_contents(STDIN),true);$count=0;
        $source=new class($p,$argv[2]) implements AsusUpdateSource{public function __construct(private array $p,private string $base){}
          public function manifest():array{file_put_contents($this->base.'/fetches','x',FILE_APPEND);if($this->p['error'])throw new RuntimeException($this->p['error']);return ['json'=>$this->p['latest_json']??$this->p['json'],'signature'=>$this->p['latest_signature']??$this->p['signature']];}
          public function archive(string $version):array{file_put_contents($this->base.'/archives',$version."\\n",FILE_APPEND);return ['json'=>$this->p['json'],'signature'=>$this->p['signature']];}
          public function download(array $package,string $destination):void{file_put_contents($this->base.'/downloads','x',FILE_APPEND);copy($this->base.'/package.ipk',$destination);chmod($destination,0600);}};
        try{$resolved=AsusDpiStore::optPath('/var',$argv[2].'/opt');$resolved=dirname($resolved);$s=new AsusUpdateStore($argv[2].'/state',(int)$argv[3]);$c=new AsusUpdatePrepare($s,$source,['opt'=>$resolved,'resources'=>$argv[2].'/resources','abi'=>'aarch64-3.10','machine'=>'aarch64','owner'=>(int)$argv[3],'free'=>$p['free'],'runtime_bytes'=>1000],$p['public']);
        $out=[];foreach($p['commands'] as $cmd){if(in_array($cmd[0],['prepare','reserveCached'],true)&&$cmd[1][0]==='REV')$cmd[1][0]=hash('sha256',$p['json']);$out[]=$c->{$cmd[0]}(...$cmd[1]);}echo json_encode($out);
        }catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}'''
        argv=[php,'-n']+(['-d','extension='+extension] if extension else [])+['-r',code,str(PUBLIC),str(self.base),str(os.getuid())]
        r=subprocess.run(argv,input=json.dumps(payload),capture_output=True,text=True,timeout=10)
        self.assertEqual(r.returncode,0,r.stderr);self.assertEqual(r.stderr,'');return json.loads(r.stdout)
    def test_check_is_cached_and_network_failure_is_never_current(self):
        r=self.call([['check',[]],['check',[]]])
        self.assertIsInstance(r,list);self.assertEqual(r[0]['state'],'available');self.assertEqual((self.base/'fetches').read_text(),'x')
        r=self.call([['check',[True]]],error='download_failed');self.assertEqual(r[0]['state'],'failed');self.assertIsNone(r[0]['candidate'])

    def test_pending_own_version_prepares_verified_archive_before_newer_latest(self):
        # Build 11 is unpacked while discovery has advanced to Build 12.
        status=self.fixture.resume_fixture();(self.base/'opt/lib/opkg/status').write_text(status)
        result=self.call([['check',[True]],['prepare',['REV','1'*32]]],archived=True)
        self.assertIsInstance(result,list);self.assertEqual(result[0]['state'],'available',result)
        self.assertEqual(result[0]['candidate']['package_version'],'1.3.1-asus6+b11')
        self.assertEqual(result[0]['candidate']['action'],'configure');self.assertEqual(result[1]['state'],'prepared',result)
        self.assertFalse((self.base/'fetches').exists());self.assertEqual((self.base/'archives').read_text().splitlines(),['1.3.1-asus6+b11']*3)

    def test_installed_public_key_filename_matches_the_actual_ipk_layout(self):
        r=self.call([['check',[]]],installed_key=True)
        self.assertIsInstance(r,list);self.assertEqual(r[0]['state'],'available')
    def test_stale_candidate_cannot_download_and_prepare_is_idempotent(self):
        self.assertEqual(self.call([['prepare',['b'*64,'1'*32]]]),{'error':'stale_revision'})
        r=self.call([['prepare',['REV','1'*32]],['prepare',['REV','1'*32]]]);self.assertIsInstance(r,list)
        self.assertEqual(r[0]['id'],r[1]['id']);self.assertEqual(r[0]['state'],'prepared')
        self.assertEqual((self.base/'state/operations'/r[0]['id']/'package.ipk').read_bytes(),self.fixture.pkg.read_bytes())
        self.assertFalse((self.base/'state/operations'/r[0]['id']/'backup').exists(),'live preparation must not capture authoritative settings')
        self.assertFalse((self.base/'opt/etc/nfqws2/ip-health').exists(),'preparation must not create an incident journal or lock directory')
    def test_cached_reservation_does_not_contact_network_in_http_request(self):
        r=self.call([['check',[]],['reserveCached',['REV','1'*32]],['reserveCached',['REV','1'*32]]])
        self.assertIsInstance(r,list);self.assertEqual(r[1]['state'],'preparing');self.assertEqual(r[1]['id'],r[2]['id'])
        self.assertEqual((self.base/'fetches').read_text(),'x')
        self.assertFalse((self.base/'state/operations'/r[1]['id']/'package.ipk').exists())
    def test_cached_reservation_requires_fresh_available_metadata(self):
        self.assertEqual(self.call([['reserveCached',['REV','1'*32]]]),{'error':'stale_revision'})
    def test_new_verified_release_can_replace_a_stale_prepared_operation(self):
        old=self.call([['prepare',['REV','1'*32]]])[0]
        self.fixture.package(Version='1.3.1-asus6+b12');self.fixture.candidate['package']['filename']='nfqws2-asus_1.3.1-asus6+b12_aarch64-3.10.ipk'
        self.manifest.update(package_version='1.3.1-asus6+b12',build=12)
        result=self.call([['check',[True]],['reserveCached',['REV','2'*32]]])
        self.assertIsInstance(result,list);self.assertEqual(result[1]['state'],'preparing');self.assertNotEqual(old['id'],result[1]['id'])
    def test_metadata_network_wait_does_not_hold_the_status_journal(self):
        source='''require $argv[1].'/update-prepare.php';$s=new AsusUpdateStore($argv[2].'/state',(int)$argv[3]);
        $source=new class($argv[2]) implements AsusUpdateSource{public function __construct(private string $base){}public function manifest():array{file_put_contents($this->base.'/waiting','yes');usleep(1000000);throw new RuntimeException('download_failed');}public function download(array $p,string $d):void{}};
        (new AsusUpdatePrepare($s,$source,['opt'=>$argv[2].'/opt','abi'=>'aarch64-3.10','machine'=>'aarch64','owner'=>(int)$argv[3]]))->check(true);'''
        child=subprocess.Popen([PHP,'-n','-r',source,str(PUBLIC),str(self.base),str(os.getuid())],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
        try:
            end=time.monotonic()+3
            while not (self.base/'waiting').exists() and time.monotonic()<end:time.sleep(.01)
            self.assertTrue((self.base/'waiting').exists())
            status='require $argv[1]."/update-store.php";try{echo json_encode((new AsusUpdateStore($argv[2]."/state",(int)$argv[3]))->status());}catch(Throwable $e){echo json_encode(["error"=>$e->getMessage()]);}'
            result=subprocess.run([PHP,'-n','-r',status,str(PUBLIC),str(self.base),str(os.getuid())],capture_output=True,text=True,timeout=3)
            self.assertEqual(json.loads(result.stdout),{'active':None,'history':[]})
        finally:
            out,err=child.communicate(timeout=5);self.assertEqual(child.returncode,0,err.decode());self.assertEqual(out,b'')
    def test_insufficient_space_fails_before_download_or_setting_changes(self):
        r=self.call([['prepare',['REV','1'*32]]],free=100)
        self.assertIsInstance(r,list);self.assertEqual(r[0]['state'],'failed');self.assertEqual(r[0]['code'],'insufficient_space')
        self.assertFalse(any((self.base/'state').glob('operations/*/package.ipk')))
        self.assertEqual((self.base/'opt/etc/nfqws2/nfqws2.conf').read_text(),'PRIVATE_CONFIG')

    def test_signed_prepare_budgets_an_owner_archive_over_64_mib(self):
        config = self.base / 'opt/etc/nfqws2'
        history = config / 'strategy-picker' / ('0' * 32)
        history.mkdir(parents=True)
        for entry in range(9):
            with (history / f'round-{entry}.json').open('wb') as stream:
                stream.write(b'owner snapshot fixture\n')
                stream.truncate(8 * 1024 * 1024)

        failed, = self.call([['prepare', ['REV', '1' * 32]]], free=64 * 1024 * 1024)
        self.assertEqual(failed['state'], 'failed', failed)
        self.assertEqual(failed['code'], 'insufficient_space', failed)
        self.assertFalse((self.base / 'downloads').exists())
        self.assertFalse((self.base / 'state/operations' / failed['id'] / 'package.ipk').exists())

        prepared, = self.call([['prepare', ['REV', '2' * 32]]], free=512 * 1024 * 1024)
        self.assertEqual(prepared['state'], 'prepared', prepared)
        self.assertEqual((self.base / 'downloads').read_text(), 'x')
        operation = self.base / 'state/operations' / prepared['id']
        self.assertEqual((operation / 'package.ipk').read_bytes(), self.fixture.pkg.read_bytes())
        self.assertFalse((operation / 'backup').exists())
        self.assertEqual((config / 'nfqws2.conf').read_text(), 'PRIVATE_CONFIG')

    def test_opt_alias_to_internal_storage_prepares_without_usb_or_mount_name(self):
        internal=self.base/'jffs'/'entware';internal.parent.mkdir();(self.base/'opt').rename(internal)
        (self.base/'opt').symlink_to(internal,target_is_directory=True)
        r=self.call([['prepare',['REV','1'*32]]]);self.assertIsInstance(r,list);self.assertEqual(r[0]['state'],'prepared')
        self.assertEqual((internal/'etc/nfqws2/nfqws2.conf').read_text(),'PRIVATE_CONFIG')

    def test_opt_alias_to_external_storage_prepares_without_fixed_usb_path(self):
        external=self.base/'mnt'/'disk1'/'entware';external.parent.mkdir(parents=True);(self.base/'opt').rename(external)
        (self.base/'opt').symlink_to(external,target_is_directory=True)
        r=self.call([['prepare',['REV','1'*32]]]);self.assertIsInstance(r,list);self.assertEqual(r[0]['state'],'prepared')
        self.assertEqual((external/'etc/nfqws2/nfqws2.conf').read_text(),'PRIVATE_CONFIG')


if __name__=='__main__':unittest.main()

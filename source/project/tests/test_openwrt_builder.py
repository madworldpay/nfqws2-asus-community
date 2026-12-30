"""Native packaging has its own architecture, dependencies and upgrade contract."""
from contextlib import redirect_stdout
from frontend_fixture import copy_public
import importlib.util
import gzip
import hashlib
import io
import json
import os
from pathlib import Path
import stat
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('openwrt_builder',ROOT/'openwrt/build.py')
builder=importlib.util.module_from_spec(spec);spec.loader.exec_module(builder)
ENGINE_DIR=os.environ.get('NFQWS_TEST_ENGINE_DIR')


class NativeBuilderTests(unittest.TestCase):
    @unittest.skipUnless(ENGINE_DIR, 'Requires verified upstream engine payloads')
    def test_local_import_and_generator_operands_ship_with_verified_resources(self):
        catalog = ROOT/'webui/web/public/zapret2-pack'
        resources = json.loads((catalog/'resources.json').read_bytes())
        samples = json.loads((catalog/'samples.json').read_bytes())
        lists = [row for row in resources.values()
                 if row['kind'] == 'lists' and 'data_base64' not in row]
        operands = [('factory/lists', 'package_lists', 'lists/' + row['name'], row['name'], row)
                    for row in lists]
        operands.extend(('defaults/blobs', 'resources', 'blob/' + sample['name'],
                         sample['name'], resources[sample['key']]) for sample in samples.values())
        self.assertTrue(samples and lists)
        engine = (Path(ENGINE_DIR)/'nfqws2-armv7').read_bytes()
        for series in ['24.10', '25.12']:
            with self.subTest(series=series):
                files = builder.payload_files(builder.native_metadata(series, 'arm_cortex-a9'), engine)
                baseline = json.loads(files['usr/share/nfqws2/report-baseline.json'][0])
                for directory, manifest, key, name, row in operands:
                    data, mode = files[f'usr/share/nfqws2/{directory}/{name}']
                    self.assertEqual((len(data), hashlib.sha256(data).hexdigest(), mode),
                                     (row['byte_length'], row['sha256'], 0o644))
                    self.assertEqual(baseline[manifest][key],
                                     {'bytes': row['byte_length'], 'sha256': row['sha256']})
                    if manifest == 'package_lists':
                        self.assertNotIn(f'usr/share/nfqws2/defaults/lists/{name}', files)
                        self.assertNotIn(f'etc/nfqws2/lists/{name}', files)

    def test_release_filenames_are_unique_across_series_and_architectures(self):
        names=[]
        for series in ['24.10','25.12']:
            for arch in ['arm_cortex-a9','x86_64']:
                m=builder.native_metadata(series,arch,72)
                name=builder.package_filename(m)
                self.assertEqual(name,f"nfqws2-native_{m['version']}_{arch}.{m['format']}")
                names.append(name)
        self.assertEqual(len(set(names)),4)

    def test_cli_default_uses_shared_build_for_package_release(self):
        configured = int((ROOT / 'BUILD_NUMBER').read_text())
        for series, suffix in (('24.10', ''), ('25.12', 'r')):
            args = ['build.py', '--series', series, '--arch', 'arm_cortex-a9',
                    '--cache', '/unused/cache', '--output', '/unused/output']
            for flags, expected in (([], configured), (['--release', '72'], 72),
                                    (['--strategy-tools-beta'], configured)):
                with self.subTest(series=series, flags=flags):
                    # Exercise CLI and real metadata without assembling the package.
                    def metadata(series, arch, cache, output, offline, upx, release, sign_key,
                                 *, local_strategy_picker):
                        return builder.native_metadata(series, arch, release)

                    with patch.object(sys, 'argv', args + flags), \
                         patch.object(builder, 'build_native', side_effect=metadata) as native, \
                         redirect_stdout(io.StringIO()) as output:
                        builder.main()
                    native.assert_called_once()
                    self.assertIs(native.call_args.kwargs['local_strategy_picker'], '--strategy-tools-beta' in flags)
                    self.assertIn(f"'version': '1.3.2-{suffix}{expected}'", output.getvalue())
                    self.assertIn(f"'application_build': {configured}", output.getvalue())

    def test_ipk_apk_metadata_is_native_and_does_not_change_entware(self):
        for series,fmt,version in [('24.10','ipk','1.3.2-1'),('25.12','apk','1.3.2-r1')]:
            with self.subTest(series=series):
                m=builder.native_metadata(series,'arm_cortex-a9')
                self.assertEqual((m['package'],m['format'],m['version'],m['arch']),('nfqws2-native',fmt,version,'arm_cortex-a9'))
                for dep in ['kmod-nft-queue','kmod-nfnetlink-queue','php8-cgi','flock','firewall4','uci','ubus','jsonfilter']:
                    self.assertIn(dep,m['dependencies'])
                self.assertFalse(any('/opt' in d or 'entware' in d for d in m['dependencies']))

    def test_architecture_series_and_release_cannot_inject_metadata(self):
        for args in [('24.10','all',1),('25.12','armv7-3.2',1),('24.10\n','arm_cortex-a9',1),('24.10','arm_cortex-a9',0),('24.10','arm_cortex-a9','1;reboot')]:
            with self.subTest(args=args),self.assertRaises(ValueError):builder.native_metadata(*args)

    def test_package_hook_runs_php_as_cli_when_package_manager_inherits_cgi_environment(self):
        php = os.environ.get('PHP_TEST_BINARY')
        if not php:
            self.skipTest('PHP interpreter not selected')
        target = builder.native_metadata('24.10', 'x86_64', 108)
        hook = builder.package_hook(target, 'postinstall').decode()
        preamble = hook.split('case "$NFQWS_PKG_ACTION" in', 1)[0]
        with tempfile.TemporaryDirectory() as td:
            intended = Path(td) / 'intended.php'
            intended.write_text('<?php echo "maintainer ran";')
            request_file = Path(td) / 'request.txt'
            request_file.write_text('web request body')
            environment = {
                **os.environ,
                'REQUEST_METHOD': 'GET',
                'GATEWAY_INTERFACE': 'CGI/1.1',
                'SERVER_NAME': 'test.local',
                'SERVER_SOFTWARE': 'uhttpd',
                'SCRIPT_FILENAME': str(request_file),
                'REDIRECT_STATUS': '200',
            }
            # Exercise the generated preamble without running package actions.
            proc = subprocess.run(
                ['sh', '-c', preamble + '\nexec "$1" -n -q -f "$2"', 'hook', php, intended],
                env=environment, text=True, capture_output=True, check=True,
            )
            self.assertEqual(proc.stdout, 'maintainer ran')

    def test_defaults_are_portable_and_discover_uplinks(self):
        config=builder.native_defaults().decode()
        self.assertIn('ISP_INTERFACE=""',config)
        self.assertIn('/etc/nfqws2/lua/zapret-lib.lua',config)
        self.assertIn('ASUS_CLIENT_MODE="all"',config)
        self.assertNotIn('/opt/',config)
        self.assertNotIn('POLICY_NAME=',config)

    def test_native_panel_uses_explicit_profile_and_native_dependencies(self):
        for dep in ['uhttpd','php8-mod-session','php8-mod-openssl','php8-mod-curl','ca-bundle']:
            self.assertIn(dep,builder.DEPENDENCIES)
        with tempfile.TemporaryDirectory()as td:
            dist=Path(td)
            copy_public(dist)
            files=builder.web_payload(dist)
            profile=json.loads(files['usr/share/nfqws2-web/platform-profile.json'][0])
            self.assertEqual(profile,{'schema_version':1,'platform':'openwrt'})
            self.assertIn('usr/lib/nfqws2-web/nfqws2-native-web',files.keys())
            self.assertIn('usr/lib/nfqws2-web/php-cgi.sh',files.keys())
            self.assertTrue('usr/share/licenses/nfqws2-native/frontend-notices.txt'in files,'Native panel must preserve bundled frontend copyright and license notices')
            self.assertEqual(files['usr/share/nfqws2-web/community/rabbit-respect-once.gif'][0],
                             (dist/'community/rabbit-respect-once.gif').read_bytes())
            self.assertNotIn('usr/share/nfqws2-web/community/rabbit-respect-once.webp', files)
            self.assertNotIn('etc/config/uhttpd',files)
            self.assertNotIn('etc/init.d/uhttpd',files)

    def test_native_package_refuses_stale_backend_even_when_all_filenames_exist(self):
        with tempfile.TemporaryDirectory()as td:
            dist=Path(td);copy_public(dist)
            (dist/'openwrt-package-quiesce.php').write_text('<?php /* older backend */')
            with self.assertRaises(RuntimeError):builder.web_payload(dist)

    def test_native_dns_control_resumes_native_intent_after_acquiring_lease(self):
        php=os.environ.get('PHP_TEST_BINARY')
        if not php:self.skipTest('PHP interpreter not selected')
        # Execute the emitted controller; only the native OS/classes boundary is
        # a fixture. An unchanged ASUS intent path would silently exit early.
        files=builder.smartdns_runtime_files()
        with tempfile.TemporaryDirectory()as folder:
            root=Path(folder);share=root/'share';share.mkdir();state=root/'state';state.mkdir()
            (state/'resume-intent.json').write_text('{}')
            (root/'status').write_text('Uid:\t0\t0\t0\t0\n')
            (share/'update-guard.php').write_text('''<?php
class AsusUpdateStore {} class AsusUpdateGuard {function __construct($s){} function authorize($a){return false;} function mutationLease(){file_put_contents(__DIR__.'/lease','held');return null;}}
''')
            (share/'smartdns-engine-transition-runtime.php').write_text('''<?php
if(!is_file(__DIR__.'/lease'))throw new RuntimeException('lease_missing');
class AsusSmartDnsEngineTransitionRuntime {static function pending():bool{return false;}}
class AsusSmartDnsStore {function intent(){return ['saved'=>true];} function directory($c){return dirname(__DIR__).'/state';}}
class AsusSmartDnsInstaller {} class AsusSmartDnsNativeBackend {static function create($s,$i){return new self;}}
class AsusSmartDnsConfigJobs {function __construct($s,$b){}}
class AsusSmartDnsLifecycle {function __construct($s,$b){} function resume(){file_put_contents(__DIR__.'/resumed','yes');return ['state'=>'idle'];}}
''')
            code=files['usr/lib/nfqws2/smartdns/control.php'][0].decode().replace('/proc/self/status',str(root/'status')).replace('/usr/share/nfqws2-web/',str(share)+'/').replace('/etc/nfqws2-web/smartdns/',str(state)+'/')
            entry=root/'control.php';entry.write_text(code)
            denied=subprocess.run([php,'-n',str(entry),'recover-engine'],capture_output=True,text=True,timeout=3)
            self.assertEqual((denied.returncode,denied.stdout,denied.stderr),(2,'',''))
            self.assertFalse((share/'lease').exists())
            result=subprocess.run([php,'-n',str(entry),'resume'],capture_output=True,text=True,timeout=3)
            self.assertEqual(result.returncode,0,result.stdout+result.stderr);self.assertEqual(result.stderr,'')
            self.assertEqual(json.loads(result.stdout),{'state':'idle'});self.assertTrue((share/'resumed').exists())

    def test_native_dns_controller_and_installer_use_native_paths(self):
        files=builder.smartdns_runtime_files()
        control=files['usr/lib/nfqws2/smartdns/control.php'][0]
        worker=files['usr/lib/nfqws2/smartdns/worker.sh'][0]
        self.assertIn(b'/usr/share/nfqws2-web/smartdns-engine-transition-runtime.php',control)
        self.assertIn(b'/usr/lib/nfqws2/smartdns-engine/engine-transition.json',control)
        self.assertIn(b'case "$mode" in install) budget=150;; *) exit 2;; esac',worker)
        self.assertNotIn(b'active-engine',worker)
        self.assertNotIn(b'/opt/',control)
        self.assertNotIn(b'/opt/',worker)

    def test_staging_never_inherits_group_writable_developer_directories(self):
        with tempfile.TemporaryDirectory()as td:
            root=Path(td)/'payload';old=os.umask(0o002)
            try:builder.write_files(root,{'usr/lib/nfqws2/test':(b'data',0o644)})
            finally:os.umask(old)
            for p in [root,*root.rglob('*')]:
                self.assertEqual(stat.S_IMODE(p.stat().st_mode)&0o022,0,str(p))

    @unittest.skipUnless(ENGINE_DIR,'Requires verified upstream engine payloads')
    def test_native_baseline_pins_resources_and_installs_public_catalog_contract(self):
        target=builder.native_metadata('24.10','arm_cortex-a9')
        raw=(Path(ENGINE_DIR)/'nfqws2-armv7').read_bytes();lua=b'return 1\n'
        files=builder.payload_files(target,raw,{'opt/etc/nfqws2/lua/demo.lua.gz':gzip.compress(lua)})
        baseline=json.loads(files['usr/share/nfqws2/report-baseline.json'][0])
        self.assertEqual(baseline['resources']['lua/demo.lua'],{'bytes':len(lua),'sha256':hashlib.sha256(lua).hexdigest()})
        self.assertEqual(baseline['package_version'],target['version'])
        self.assertEqual(baseline['build_number'],int((ROOT/'BUILD_NUMBER').read_text()))
        self.assertEqual(baseline['resources']['lua/local-guarded-ts.lua']['sha256'],hashlib.sha256((ROOT/'asus/lua/local-guarded-ts.lua').read_bytes()).hexdigest())
        local_lua=(ROOT/'asus/lua/local-tls13-stun.lua').read_bytes()
        self.assertIn('usr/share/nfqws2/defaults/lua/local-tls13-stun.lua',list(files))
        self.assertEqual(baseline['resources']['lua/local-tls13-stun.lua'],{'bytes':len(local_lua),'sha256':hashlib.sha256(local_lua).hexdigest()})
        artifact=json.loads(files['usr/share/nfqws2/dpi-native-artifact.json'][0])
        self.assertEqual((artifact['arch'],artifact['engine']),('arm_cortex-a9','arm'))
        self.assertEqual(artifact['artifact']['sha256'],'57ca2faa60951b562041e5d38e852b34384e39cf76cf92282cd17cd4172c8712')
        self.assertIn('usr/lib/nfqws2/dpi/paths.sh',files)
        for name,mode in [('quiesce.php',0o644),('quiesce.sh',0o755),('package-functions.sh',0o644),('worker.php',0o644),('worker.sh',0o755),('service-guard.php',0o644),('service-lease.sh',0o644)]:
            self.assertTrue('usr/lib/nfqws2/update/'+name in files,'Missing native controller payload: '+name)
            self.assertEqual(files['usr/lib/nfqws2/update/'+name][1],mode)
        functions=files['usr/lib/nfqws2/update/package-functions.sh'][0].decode()
        self.assertIn('nfqws_package_stop_services_internal()',functions)
        self.assertNotIn('case "$NFQWS_PKG_ACTION" in',functions)
        raw,mode=files['usr/share/nfqws2/optional/dpi-detector-armv5te']
        self.assertEqual((hashlib.sha256(raw).hexdigest(),mode),('57ca2faa60951b562041e5d38e852b34384e39cf76cf92282cd17cd4172c8712',0o644))
        for name in ['strategy-v2.schema.json','profile-catalog.schema.json','profile-catalog-public.pem',
                     'import-addon.schema.json','import-addon-catalog.schema.json']:
            self.assertIn('usr/share/nfqws2/'+name,files.keys())
        self.assertEqual(files['usr/share/nfqws2/openwrt-package-manifest.schema.json'][0],(ROOT/'updates/openwrt-package-manifest.schema.json').read_bytes())
        self.assertEqual(files['usr/share/nfqws2/update-release-key.pem'][0],(ROOT/'updates/trusted-release-key.pem').read_bytes())

    @unittest.skipUnless(ENGINE_DIR,'Requires verified upstream engine payloads')
    def test_only_apk_packages_register_the_native_precommit_veto(self):
        engine=(Path(ENGINE_DIR)/'nfqws2-armv7').read_bytes()
        for series,expected in [('24.10',False),('25.12',True)]:
            files=builder.payload_files(builder.native_metadata(series,'arm_cortex-a9'),engine)
            hook='lib/apk/commit_hooks.d/10-nfqws2-native'
            self.assertEqual(hook in files,expected,'Wrong native commit hook registration for '+series)
            self.assertEqual('usr/lib/nfqws2/update/apk-precommit.php' in files,expected)
            if expected:
                self.assertEqual(files[hook],((ROOT/'openwrt/update/apk-precommit.sh').read_bytes(),0o755))

    @unittest.skipUnless(ENGINE_DIR,'Requires verified upstream engine payloads')
    def test_payload_only_contains_selected_static_engine_and_native_paths(self):
        raw=(Path(ENGINE_DIR)/'nfqws2-armv7').read_bytes()
        files=builder.payload_files(builder.native_metadata('24.10','arm_cortex-a9'),raw)
        self.assertEqual(files['usr/bin/nfqws2'],(raw,0o755))
        for name in ['usr/lib/nfqws2/control.sh','usr/lib/nfqws2/resource-upgrade.php','usr/lib/nfqws2/nfqws2-native','usr/share/nfqws2/defaults/nfqws2.conf','lib/upgrade/keep.d/nfqws2-native']:
            self.assertIn(name,files.keys())
        self.assertNotIn('etc/init.d/nfqws2-native',files)  # no default_postinst auto-start
        self.assertNotIn('etc/nfqws2/nfqws2.conf',files)  # never overwrite active files
        self.assertNotIn('etc/nfqws2/restart-schedule.conf',files)
        for installed,source in [('restart-schedule.sh',ROOT/'asus/restart-schedule.sh'),('restart-schedule-worker.php',ROOT/'openwrt/restart-schedule-worker.php')]:
            self.assertEqual(files['usr/lib/nfqws2/'+installed],(source.read_bytes(),0o644))
        self.assertFalse(any(p.startswith('opt/')or p.endswith('.ko')or'/libc.so'in p for p in files))
        profile=json.loads(files['usr/share/nfqws2/platform.json'][0])
        self.assertEqual((profile['platform'],profile['arch']),('openwrt','arm_cortex-a9'))
        for mode in [value[1] for value in files.values()]:self.assertEqual(mode&0o022,0)

    @unittest.skipUnless(ENGINE_DIR,'Requires verified upstream engine payloads')
    def test_offline_install_preserves_config_and_readable_engine_resources(self):
        self.check_offline_install(0o755)

    @unittest.skipUnless(ENGINE_DIR,'Requires verified upstream engine payloads')
    def test_offline_install_keeps_owner_private_lua_directory_private(self):
        self.check_offline_install(0o700)

    def check_offline_install(self, lua_mode):
        target=builder.native_metadata('24.10','arm_cortex-a9')
        files=builder.payload_files(target,(Path(ENGINE_DIR)/'nfqws2-armv7').read_bytes())
        files|=builder.smartdns_runtime_files()
        for name in ['lua/zapret-lib.lua','blobs/tls_clienthello.bin']:
            files['usr/share/nfqws2/defaults/'+name]=(b'test',0o644)
        with tempfile.TemporaryDirectory()as td:
            root=Path(td)/'root';builder.write_files(root,files)
            web=root/'usr/lib/nfqws2-web/nfqws2-native-web';web.parent.mkdir(parents=True);web.write_text('fixture')
            builder.write_files(root,{'usr/share/nfqws2/defaults/web-config':((ROOT/'openwrt/web-config').read_bytes(),0o600)})
            active=root/'etc/nfqws2/nfqws2.conf';active.parent.mkdir(parents=True);(root/'etc').chmod(0o755);active.parent.chmod(0o755);active.write_text('# preserve my config\n')
            schedule=active.parent/'restart-schedule.conf';schedule.write_text('periodic and watchdog settings\n');schedule.chmod(0o600)
            custom=active.parent/'lua/manual.lua';custom.parent.mkdir();custom.parent.chmod(lua_mode);custom.write_text('my Lua\n')
            hook=Path(td)/'postinst';hook.write_bytes(builder.package_hook(target,'postinstall'))
            result=subprocess.run(['fakeroot','sh',str(hook)],env={**os.environ,'IPKG_INSTROOT':str(root)},text=True,capture_output=True)
            self.assertEqual(result.returncode,0,result.stdout+result.stderr)
            self.assertEqual(active.read_text(),'# preserve my config\n')
            self.assertEqual(schedule.read_text(),'periodic and watchdog settings\n')
            self.assertEqual(custom.read_text(),'my Lua\n')
            self.assertEqual((custom.parent/'local-guarded-ts.lua').read_bytes(),(ROOT/'asus/lua/local-guarded-ts.lua').read_bytes())
            local_lua=custom.parent/'local-tls13-stun.lua'
            self.assertEqual(local_lua.read_bytes(),(ROOT/'asus/lua/local-tls13-stun.lua').read_bytes())
            local_lua.write_text('-- owner edit remains active\n')
            repeated=subprocess.run(['fakeroot','sh',str(hook)],env={**os.environ,'IPKG_INSTROOT':str(root)},text=True,capture_output=True)
            self.assertEqual(repeated.returncode,0,repeated.stdout+repeated.stderr)
            self.assertEqual(local_lua.read_text(),'-- owner edit remains active\n')
            self.assertEqual(os.readlink(root/'etc/init.d/nfqws2-native'),'/usr/lib/nfqws2/nfqws2-native')
            for name in ['lists','lua','blobs']:
                self.assertEqual(stat.S_IMODE((root/'etc/nfqws2'/name).stat().st_mode),lua_mode if name=='lua' else 0o755, name)
            self.assertEqual(stat.S_IMODE((root/'etc/nfqws2/lists/user.list').stat().st_mode),0o644)
            self.assertEqual(stat.S_IMODE(active.stat().st_mode),0o600)
            self.assertEqual(os.readlink(root/'etc/init.d/nfqws2-native-web'),'/usr/lib/nfqws2-web/nfqws2-native-web')
            self.assertEqual(os.readlink(root/'etc/init.d/nfqws2-native-dns'),'/usr/lib/nfqws2/smartdns/nfqws2-native-dns')
            self.assertEqual(os.readlink(root/'etc/init.d/nfqws2-native-dns-resume'),'/usr/lib/nfqws2/smartdns/nfqws2-native-dns-resume')
            auth=json.loads((root/'etc/nfqws2-web/auth.json').read_text())
            self.assertEqual(auth,{'mode':'system','username':'root','password_hash':''})
            self.assertEqual(stat.S_IMODE((root/'etc/nfqws2-web/auth.json').stat().st_mode),0o600)
            self.assertIn("option network 'lan'",(root/'etc/config/nfqws2-web').read_text())


if __name__=='__main__':unittest.main()

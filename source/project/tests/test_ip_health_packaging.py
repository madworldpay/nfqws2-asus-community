"""Inspect emitted own package payload; external pinned archive loading is the boundary."""
from frontend_fixture import copy_public
import importlib.util
import io
from pathlib import Path
import tarfile
import tempfile
import unittest
from unittest.mock import patch

ROOT=Path(__file__).resolve().parents[1]
spec=importlib.util.spec_from_file_location('ip_health_asus_builder',ROOT/'asus/build.py')
asus=importlib.util.module_from_spec(spec);spec.loader.exec_module(asus)


class IpHealthPackagingTests(unittest.TestCase):
    def frontend(self,root):
        dist=root/'dist';dist.mkdir()
        copy_public(dist)
        (dist/'assets').mkdir(exist_ok=True)
        (dist/'assets/main.abcdefgh.js').write_text('/* compiled asset fixture */')
        return dist

    def test_emitted_asus_arch_packages_include_exact_health_files_without_dependency_change(self):
        for arch in asus.TARGETS:
            with self.subTest(arch=arch),tempfile.TemporaryDirectory()as folder:
                root=Path(folder);dist=self.frontend(root);target=asus.TARGETS[arch]
                elf=bytearray(64);elf[:6]=b'\x7fELF'+bytes([target['elf_class'],1]);elf[18:20]=target['elf_machine'].to_bytes(2,'little');elf=bytes(elf)
                def external_asset(name,cache,offline):
                    result={target['engine_member']:elf,'opt/usr/bin/nfqws2':elf,'opt/bin/busybox':elf,'opt/sbin/lighttpd':elf,'opt/lib/lighttpd/mod_cgi.so':elf}
                    result.update({'opt/etc/nfqws2/lists/'+leaf:b'fixture\n' for leaf in ('user.list','auto.list','exclude.list','ipset.list','ipset_exclude.list')})
                    return result
                release={'engine/arm':elf,'engine/arm64':elf}
                release.update({'lua/'+name:b'-- stock fixture\n' for name in ('zapret-lib.lua','zapret-antidpi.lua','zapret-auto.lua')})
                web_payload=getattr(asus,'web_payload',None)
                self.assertTrue(callable(web_payload),'ASUS packaging needs the freshness-checked public backend boundary')
                optional_payload={'opt/share/nfqws2-asus/ip-health-sockets/ipks/fixture.ipk': (b'inert sockets IPK fixture',0o644)}
                with patch.object(asus,'asset',external_asset),patch.object(asus,'raw_asset',lambda name,cache,offline:b'inert verified external archive boundary'),patch.object(asus.engine_release,'read',return_value=release),patch.object(asus,'prepare_engine',lambda data,target:data),patch.object(asus,'ip_health_sockets_payload',return_value=optional_payload) as sockets:
                    asus.build_one(root,root,True,arch,82,dist)
                sockets.assert_called_once_with(root,True,target.get('family',arch))
                ipk=next(root.glob('*.ipk'))
                with tarfile.open(ipk)as package:
                    control=package.extractfile('control.tar.gz').read();data=package.extractfile('data.tar.gz').read()
                with tarfile.open(fileobj=io.BytesIO(control))as archive:
                    metadata=archive.extractfile('control').read().decode()
                    self.assertIn('Depends: iptables, flock, php8-cgi, php8-mod-session, php8-mod-openssl, ca-bundle, libc, libssp, librt, libpthread, libpcre2, libnettle\n',metadata)
                with tarfile.open(fileobj=io.BytesIO(data))as archive:
                    for name in ['runtime.sh','worker.php','monitor.lua','dns.lua']:
                        member=archive.getmember('opt/lib/nfqws2-asus/ip-health/'+name)
                        self.assertEqual(archive.extractfile(member).read(),(ROOT/'ip-health'/name).read_bytes())
                        self.assertEqual(member.mode,0o644)
                        self.assertEqual((member.uid,member.gid),(0,0))
                    for name in ['api','store','probe','controller','runtime']:
                        self.assertEqual(archive.extractfile('opt/share/nfqws-asus-web/ip-health-'+name+'.php').read(),(ROOT/'webui/web/public'/('ip-health-'+name+'.php')).read_bytes())
                    self.assertEqual(archive.extractfile('opt/lib/nfqws2-asus/ip-health/control.sh').read(),(ROOT/'ip-health/control.sh').read_bytes())
                    self.assertEqual(archive.getmember('opt/lib/nfqws2-asus/ip-health/control.sh').mode,0o755)
                    for name in ['worker.php','control.sh']:
                        self.assertEqual(archive.extractfile('opt/lib/nfqws2-asus/ip-health-sockets/'+name).read(),(ROOT/'asus/ip-health-sockets'/name).read_bytes())
                    self.assertEqual(archive.getmember('opt/libexec/nfqws2-asus/sockets-launch').mode,0o755)
                    for name,(content,mode) in optional_payload.items():
                        self.assertEqual(archive.extractfile(name).read(),content)
                        self.assertEqual(archive.getmember(name).mode,mode)
                    self.assertFalse(any(name.endswith('bans.json')or name.endswith('/sockets.so')for name in archive.getnames()))

    def test_optional_sockets_archives_are_family_scoped_signed_data_with_exact_payload_pins(self):
        import hashlib,json
        helper=getattr(asus,'ip_health_sockets_payload',None)
        self.assertTrue(callable(helper),'sockets inert payload missing')
        catalog=json.loads((ROOT/'asus/ip-health-sockets.json').read_text())
        source_entries={e['filename']:e for e in catalog['entries']}
        archives={name:('verified-'+name).encode() for name in source_entries}
        packaged={name:(b'scriptless-'+raw if name in catalog['scriptless_derivatives'] else raw) for name,raw in archives.items()}
        def prepare(raw,entry,derivative):
            name=entry['filename']
            self.assertEqual(raw,archives[name]);self.assertEqual(entry,source_entries[name])
            self.assertEqual(derivative,catalog['scriptless_derivatives'].get(name))
            return packaged[name]
        for family,abis in [('armv7',{'armv7-2.6','armv7-3.2'}),('aarch64-3.10',{'aarch64-3.10'})]:
            with patch.object(asus,'raw_asset',lambda name,cache,offline:archives[name]),patch.object(asus,'scriptless_sockets_ipk',prepare):
                files=helper(Path('/unused'),True,family)
            installed=json.loads(files['opt/share/nfqws2-asus/ip-health-sockets/catalog.json'][0])
            self.assertEqual(set(installed),{'schema_version','entries'})
            self.assertEqual({e['abi']for e in installed['entries']},abis)
            for e in installed['entries']:
                content=packaged[e['filename']]
                self.assertEqual(files['opt/share/nfqws2-asus/ip-health-sockets/ipks/'+e['filename']],(content,0o644))
                self.assertEqual((e['size'],e['sha256']),(len(content),hashlib.sha256(content).hexdigest()))
                self.assertEqual(set(e['files']),{'opt/etc/php8/20_sockets.ini','opt/lib/php8/sockets.so'})
                self.assertEqual(e['php_package_version'],e['version'])
                self.assertEqual(e['files']['opt/etc/php8/20_sockets.ini']['sha256'],hashlib.sha256(b'extension=sockets.so\n').hexdigest())
                self.assertEqual(asus.ASSETS[e['filename']]['sha256'],source_entries[e['filename']]['sha256'])
            self.assertFalse(any(p.endswith('/sockets.so')or p.startswith('opt/etc/php8')for p in files))

    def test_dedicated_sockets_launcher_uses_shared_source_and_its_own_inventory(self):
        import hashlib,json
        manifest=json.loads((ROOT/'asus/update/bin/sockets-launchers.json').read_text())
        for target in asus.TARGETS.values():
            binary,mode=asus.update_launcher(target,stem='sockets-launch',manifest='sockets-launchers.json',source='opkg-launch.c')
            family='aarch64'if target['elf_class']==2 else'armv7'
            self.assertEqual(mode,0o755);self.assertEqual(hashlib.sha256(binary).hexdigest(),manifest['outputs'][family]['sha256'])

    def test_stale_health_backend_is_refused_before_packaging(self):
        with tempfile.TemporaryDirectory()as folder:
            dist=self.frontend(Path(folder));(dist/'ip-health-runtime.php').write_text('<?php /* stale */')
            payload=getattr(asus,'web_payload',None);self.assertTrue(callable(payload),'fresh backend check missing')
            with self.assertRaisesRegex(RuntimeError,'stale'):payload(dist)

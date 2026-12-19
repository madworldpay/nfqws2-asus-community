"""Family payloads retain both exact legacy PHP choices as inert pinned data."""
import hashlib
import importlib.util
import io
import json
import tarfile
import unittest

from test_ip_health_sockets import FIXTURES, ROOT

spec=importlib.util.spec_from_file_location('ip_health_multi_php_builder',ROOT/'asus/build.py')
builder=importlib.util.module_from_spec(spec);spec.loader.exec_module(builder)


@unittest.skipUnless((FIXTURES/'php8-mod-sockets_8.4.7-1_armv7-2.6.ipk').is_file(),'verified Gary legacy sockets fixture required')
class MultiVersionSocketsCatalogTests(unittest.TestCase):
    @staticmethod
    def members(raw):
        with tarfile.open(fileobj=io.BytesIO(raw)) as archive:
            return {member.name.removeprefix('./'):(archive.extractfile(member).read(),member.mode)
                    for member in archive if member.isfile()}

    def payload(self,family):
        files=builder.ip_health_sockets_payload(FIXTURES,True,family)
        self.assertEqual(files,builder.ip_health_sockets_payload(FIXTURES,True,family))
        catalog=json.loads(files['opt/share/nfqws2-asus/ip-health-sockets/catalog.json'][0])
        source_catalog=json.loads((ROOT/'asus/ip-health-sockets.json').read_text())
        source_entries={entry['filename']:entry for entry in source_catalog['entries']}
        self.assertEqual(set(catalog),{'schema_version','entries'})
        for entry in catalog['entries']:
            name=entry['filename']
            raw,mode=files['opt/share/nfqws2-asus/ip-health-sockets/ipks/'+name]
            self.assertEqual(mode,0o644)
            self.assertEqual(hashlib.sha256(raw).hexdigest(),entry['sha256'])
            source=(FIXTURES/name).read_bytes()
            self.assertEqual(hashlib.sha256(source).hexdigest(),source_entries[name]['sha256'])
            derivative=source_catalog['scriptless_derivatives'].get(name)
            if derivative is None:
                self.assertEqual(raw,source)
                continue
            self.assertEqual((len(raw),entry['sha256']),(derivative['size'],derivative['sha256']))
            original=self.members(source);output=self.members(raw)
            self.assertEqual(output['debian-binary'],original['debian-binary'])
            self.assertEqual(output['data.tar.gz'],original['data.tar.gz'])
            old_control=self.members(original['control.tar.gz'][0]);new_control=self.members(output['control.tar.gz'][0])
            self.assertEqual(new_control,{'control':old_control['control']})
            self.assertEqual(set(old_control),{'control','postinst','prerm'})
            for script,digest in derivative['removed_control_scripts'].items():
                self.assertEqual(hashlib.sha256(old_control[script][0]).hexdigest(),digest)
        self.assertFalse(any(name.startswith(('opt/etc/','opt/bin/','opt/lib/')) for name in files))
        return catalog['entries']

    def test_arm_package_keeps_both_legacy_php_versions_and_the_modern_choice(self):
        entries=self.payload('armv7')
        self.assertEqual({(e['abi'],e['php_package_version']) for e in entries},{('armv7-2.6','8.2.8-1'),('armv7-2.6','8.4.7-1'),('armv7-3.2','8.4.16-4'),('armv7-3.2','8.4.27-1')})
        self.assertEqual(len(entries),4)

    def test_aarch64_package_cannot_ship_either_legacy_arm_choice(self):
        entries=self.payload('aarch64-3.10')
        self.assertEqual([(e['abi'],e['php_package_version']) for e in entries],[('aarch64-3.10','8.4.16-4'),('aarch64-3.10','8.4.27-1')])

    def test_derivation_refuses_unreviewed_scripts_and_file_paths(self):
        catalog=json.loads((ROOT/'asus/ip-health-sockets.json').read_text())
        name='php8-mod-sockets_8.4.27-1_armv7-3.2.ipk'
        entry=next(e for e in catalog['entries'] if e['filename']==name)
        derivative=catalog['scriptless_derivatives'][name]
        source=(FIXTURES/name).read_bytes()
        with self.assertRaisesRegex(RuntimeError,'source pin mismatch'):
            builder.scriptless_sockets_ipk(source+b'X',entry,derivative)
        for section,path in [('control.tar.gz','postinst'),('control.tar.gz','preinst'),
                             ('data.tar.gz','opt/etc/init.d/S99foreign')]:
            with self.subTest(section=section,path=path):
                outer=self.members(source);inner=self.members(outer[section][0])
                inner[path]=(b'unreviewed bytes',0o755)
                outer[section]=builder.compressed_tar(inner),0o644
                changed=builder.compressed_tar(outer)
                changed_pin=dict(entry,size=len(changed),sha256=hashlib.sha256(changed).hexdigest())
                with self.assertRaisesRegex(RuntimeError,'Unexpected IP Health sockets'):
                    builder.scriptless_sockets_ipk(changed,changed_pin,derivative)
        with self.assertRaisesRegex(RuntimeError,'derivative pin mismatch'):
            builder.scriptless_sockets_ipk(source,entry,dict(derivative,sha256='0'*64))

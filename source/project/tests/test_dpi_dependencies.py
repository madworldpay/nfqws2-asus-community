import json,os,unittest
from pathlib import Path
from test_packages import read_ipk,ROOT

class DpiPackageTests(unittest.TestCase):
    def test_optional_component_has_complete_private_runtime_and_pinned_public_data(self):
        paths=list(Path(os.environ.get('PACKAGES_DIR',ROOT/'dist')).glob('*.ipk'));self.assertEqual(len(paths),2)
        for path in paths:
            data=read_ipk(path)['data']
            for name in ['guard.sh','probe.sh','drop.sh','stop.sh','worker.php','cli.php']:
                key='opt/lib/nfqws2-asus/dpi/'+name;self.assertIn(key,list(data));self.assertEqual(data[key][1],(ROOT/'asus/dpi'/name).read_bytes());self.assertEqual(data[key][0].uid,0)
                self.assertNotIn('opt/share/nfqws-asus-web/'+name,data)
            for name in ['dpi-catalog.json','dpi-profile.json','dpi-native-defaults.json','dpi-analysis-v2.schema.json','dpi-report.schema.json','dpi-envelope.schema.json','report.schema.json']:
                self.assertEqual(data['opt/share/nfqws2-asus/'+name][1],(ROOT/'support'/name).read_bytes())
            self.assertEqual(data['opt/bin/nfqws2-dpi'][1],(ROOT/'asus/dpi/cli.sh').read_bytes())
            self.assertIn('opt/share/licenses/nfqws2-asus/dpi-detector-MIT.txt',list(data))
            self.assertIn('opt/share/doc/nfqws2-asus/USAGE.md',list(data))
            self.assertFalse(any('dpi-detector-linux-' in name for name in data),'optional upstream binary must not install implicitly')
            self.assertFalse(any('dpi' in name and '/init.d/' in name for name in data))

    def test_arm_guard_passes_an_elf_busybox_to_the_unprivileged_child(self):
        paths = list(Path(os.environ.get('PACKAGES_DIR', ROOT/'dist')).glob('*.ipk'))
        self.assertEqual(len(paths), 2)
        for path in paths:
            data = read_ipk(path)['data']
            config = data['opt/lib/nfqws2-asus/dpi/paths.sh'][1]
            if path.name.endswith('_armv7.ipk'):
                self.assertIn(b'dpi_abi=$(asus_resolve_package_abi armv7) || exit 1\n', config)
                self.assertIn(b'bb=/opt/libexec/nfqws2-asus/$dpi_abi/busybox\n', config)
                self.assertNotIn(b'bb=/opt/libexec/nfqws2-asus/busybox\n', config)
                for abi in ('armv7-2.6', 'armv7-3.2'):
                    member, binary = data[f'opt/libexec/nfqws2-asus/{abi}/busybox']
                    self.assertTrue(binary.startswith(b'\x7fELF'))
                    self.assertEqual(member.mode, 0o755)
            else:
                self.assertEqual(config, (ROOT/'asus/dpi/paths.sh').read_bytes())

"""An ABI-specific offline bundle authenticates the global index and local files."""
import hashlib
import io
import tarfile
import importlib.util
import subprocess
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch


path = Path(__file__).with_name('build-keenetic-offline-bundle.py')
spec = importlib.util.spec_from_file_location('offline_bundle_test', path)
bundle = importlib.util.module_from_spec(spec)
spec.loader.exec_module(bundle)


class OfflineArchitectureTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        tmp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(tmp.cleanup)
        cls.key = Path(tmp.name) / 'trial.pem'
        cls.public = Path(tmp.name) / 'trial-public.pem'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'RSA', '-pkeyopt',
                        'rsa_keygen_bits:3072', '-out', cls.key], check=True, capture_output=True)
        subprocess.run(['openssl', 'pkey', '-in', cls.key, '-pubout', '-out', cls.public],
                       check=True, capture_output=True)

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.assets = Path(tmp.name) / 'assets'
        self.assets.mkdir()
        self.verify_dir = Path(tmp.name) / 'verify'
        self.verify_dir.mkdir()
        self.index = self.assets / bundle.MANIFEST
        self.signer = patch.object(bundle, 'RELEASE_KEY', self.public)
        self.signer.start()
        self.addCleanup(self.signer.stop)
        self.rows = {}
        self.files = {}
        for abi in bundle.ARCHITECTURES:
            core = '1.6.2+community156-1'
            panel = '1.6.2+b156-5'
            bodies = [f'core-{abi}'.encode(), f'panel-{abi}'.encode()]
            names = [f'nfqws2-keenetic_{core}_{abi}.ipk',
                     f'nfqws2-keenetic-community_{panel}_{abi}.ipk']
            self.files[abi] = dict(zip(names, bodies))
            self.rows[abi] = '\t'.join([abi, core, hashlib.sha256(bodies[0]).hexdigest(),
                                        panel, hashlib.sha256(bodies[1]).hexdigest()]) + '\n'
        self.sign()

    def sign(self):
        self.index.write_text(''.join(sorted(self.rows.values())))
        subprocess.run(['openssl', 'dgst', '-sha256', '-sign', self.key, '-out',
                        self.assets / (bundle.MANIFEST + '.sig'), self.index], check=True)

    def stage(self, abi):
        for name, body in self.files[abi].items():
            (self.assets / name).write_bytes(body)

    def check(self, abi=None):
        return bundle.verified_release(self.assets, self.verify_dir, abi)[-1]

    @staticmethod
    def package(name, version, abi):
        def wrap(filename, body):
            buf = io.BytesIO()
            with tarfile.open(fileobj=buf, mode='w:gz') as archive:
                item = tarfile.TarInfo('./' + filename)
                item.size = len(body)
                archive.addfile(item, io.BytesIO(body))
            return buf.getvalue()

        control = f'Package: {name}\nVersion: {version}\nArchitecture: {abi}\n'
        return wrap('control.tar.gz', wrap('control', control.encode()))

    def prepare_current(self):
        core, panel = '1.6.2+community156-1', '1.6.2+b157-5'
        for abi in bundle.ACTIVE_ABIS:
            self.files[abi] = {
                f'{name}_{v}_{abi}.ipk': self.package(name, v, abi)
                for name, v in [('nfqws2-keenetic', core), ('nfqws2-keenetic-community', panel)]
            }
            self.stage(abi)
        data = bundle.unsigned_pair_index(self.assets, core, panel)
        self.rows = {line.split('\t')[0]: line for line in data.decode().splitlines(True)}
        self.sign()
        self.assertEqual(self.index.read_bytes(), data)

    def test_renamed_ipk_cannot_change_abi_or_version(self):
        self.prepare_current()
        abi = 'aarch64-3.10'
        name = 'nfqws2-keenetic-community'
        version = '1.6.2+b157-5'
        for field, wrong_version, wrong_abi in [('Architecture', version, 'mipsel-3.4'),
                                              ('Version', '1.6.2+b156-5', abi)]:
            (self.assets / f'{name}_{version}_{abi}.ipk').write_bytes(
                self.package(name, wrong_version, wrong_abi))
            with self.assertRaisesRegex(ValueError, 'Unexpected ' + field):
                bundle.unsigned_pair_index(self.assets, '1.6.2+community156-1', version)

    def test_retirement_record_never_selects_an_archive(self):
        self.prepare_current()
        for abi in bundle.ACTIVE_ABIS:
            self.assertEqual(self.check(abi), self.files[abi])
        for abi in (None, 'mips-3.4'):
            with self.assertRaisesRegex(ValueError, 'requires an active ABI'):
                self.check(abi)

    def test_retired_row_cannot_be_substituted_after_signing(self):
        original = self.rows['mips-3.4']
        self.prepare_current()
        self.rows['mips-3.4'] = original.replace('b156-5', 'b157-5')
        self.index.write_text(''.join(sorted(self.rows.values())))
        with self.assertRaisesRegex(ValueError, 'signature verification failed'):
            self.check('mipsel-3.4')
        self.sign()
        with self.assertRaisesRegex(ValueError, 'Invalid retirement record'):
            self.check('mipsel-3.4')

    def test_no_retroactive_marker_or_incomplete_publication(self):
        with self.assertRaisesRegex(ValueError, 'Unsupported release pair'):
            bundle.unsigned_pair_index(self.assets, '1.6.2+community156-1', '1.6.2+b156-5')
        self.prepare_current()
        (self.assets / next(iter(self.files['mipsel-3.4']))).unlink()
        with self.assertRaises((ValueError, FileNotFoundError)):
            bundle.unsigned_pair_index(self.assets, '1.6.2+community156-1', '1.6.2+b157-5')

    def test_only_selected_archives_are_required(self):
        for abi in ['aarch64-3.10', 'mipsel-3.4']:
            with self.subTest(abi=abi):
                self.stage(abi)
                self.assertEqual(self.check(abi), self.files[abi])
                for name in self.files[abi]:
                    (self.assets / name).unlink()

    def test_combined_bundle_still_requires_all_packages(self):
        self.stage('aarch64-3.10')
        with self.assertRaises((ValueError, FileNotFoundError)):
            self.check()

    def test_selected_package_must_exist_and_match(self):
        abi = 'mipsel-3.4'
        self.stage(abi)
        for name, data in self.files[abi].items():
            p = self.assets / name
            p.unlink()
            with self.assertRaises((ValueError, FileNotFoundError)):
                self.check(abi)
            p.write_bytes(data + b'!')
            with self.assertRaisesRegex(ValueError, 'Archive does not match'):
                self.check(abi)
            p.write_bytes(data)

    def test_unused_row_is_still_authenticated_and_required(self):
        abi = 'aarch64-3.10'
        self.stage(abi)
        del self.rows['mips-3.4']
        self.index.write_text(''.join(sorted(self.rows.values())))
        with self.assertRaisesRegex(ValueError, 'signature verification failed'):
            self.check(abi)
        self.sign()
        with self.assertRaisesRegex(ValueError, 'Incomplete signed architecture matrix'):
            self.check(abi)


if __name__ == '__main__':
    unittest.main()

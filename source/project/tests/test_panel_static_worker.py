"""Offline writer, renderer, real RSA signatures, and package lease interop."""
from base64 import b64encode
from hashlib import sha256
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC


PANEL = PUBLIC.parents[2] / 'asus/panel-static'
FIXTURE_RUNTIME = Path(os.environ.get('NFQWS_TEST_RUNTIME') or PANEL.parents[1] / '.work' / 'entware-test-runtime')
FIXTURE_OPENSSL = FIXTURE_RUNTIME / 'aarch64-sysroot/opt/lib/php8/openssl.so'
PIN = 'e' * 64
FACTORY = b'<!doctype html><meta charset="utf-8"><title>Factory panel</title>'
RUN = r'''
require $argv[1].'/update-store.php';
require $argv[2].'/component-admission.php';
require $argv[2].'/panel-static-worker.php';
$alias=$argv[3];$private=$argv[4];$operation=$argv[5];$gen=(int)$argv[6];$input=$argv[7];$fault=$argv[8];
$queue=new AsusUpdateStore($private.'/updates',fileowner($private));
$worker=new AsusStaticPanelWorker($queue,$alias,fileowner($private),static function(string $point)use($fault,$alias):void {
    if ($fault===$point) exit(79);
    if ($fault==='sync-error' && $point==='after-selector-rename') throw new RuntimeException('panel_storage_unavailable');
    if ($fault==='staged-tamper' && $point==='staged') {
        $staged=glob($alias.'/var/lib/nfqws2-asus/panel-static/.stage-*/entry.*.js');
        if (count($staged)!==1) throw new LogicException('fixture stage missing');
        $bytes=file_get_contents($staged[0]);
        file_put_contents($staged[0],'X'.substr($bytes,1));
    }
});
try {
    if ($operation==='open') {
        $reader=new AsusStaticPanel($alias.'/var/lib/nfqws2-asus/panel-static',$alias.'/share/nfqws-asus-web/index.html',
            trim(file_get_contents($alias.'/share/nfqws2-asus/panel-backend.sha256')),file_get_contents($alias.'/share/nfqws2-asus/update-release-key.pem'),
            fileowner($private),$alias);
        echo $reader->index();exit(0);
    }
    if ($operation==='locked') $lease=$queue->lease('apply.lock');
    $state=match ($operation) {
        'install','locked'=>$worker->install($gen,$input),
        'rollback'=>$worker->rollback($gen),
        'status'=>$worker->status(),
    };
    echo json_encode($state,JSON_THROW_ON_ERROR);
} catch (RuntimeException $error) {fwrite(STDERR,$error->getMessage());exit(4);}
'''


def write(path, data, mode=0o600):
    path.write_bytes(data)
    path.chmod(mode)


def digest(data):
    return sha256(data).hexdigest()


class StaticPanelWorkerTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        root = tempfile.TemporaryDirectory()
        cls.addClassCleanup(root.cleanup)
        cls.fixture = Path(root.name)
        cls.lib = cls.fixture / 'opt/lib/nfqws-asus-web'
        cls.web = cls.fixture / 'opt/share/nfqws-asus-web'
        cls.lib.mkdir(parents=True, mode=0o700)
        shutil.copytree(PUBLIC, cls.web, symlinks=True)
        for leaf in ('panel-static.php', 'component-admission.php', 'panel-static-worker.php'):
            shutil.copyfile(PANEL / leaf, cls.lib / leaf)
        cls.key = cls.fixture / 'temporary-private.pem'
        subprocess.run(['openssl', 'genpkey', '-algorithm', 'RSA', '-pkeyopt', 'rsa_keygen_bits:3072', '-out', cls.key],
                       check=True, capture_output=True, timeout=30)
        cls.public = subprocess.check_output(['openssl', 'pkey', '-in', cls.key, '-pubout'], timeout=10)
        cls.php = [PHP, '-n']
        tls = subprocess.run([*cls.php, '-r', 'exit(extension_loaded("openssl")?0:1);'], capture_output=True, timeout=10)
        if tls.returncode and FIXTURE_OPENSSL.is_file():
            cls.php += ['-d', f'extension={FIXTURE_OPENSSL}']
        tls = subprocess.run([*cls.php, '-r', 'exit(extension_loaded("openssl")?0:1);'], capture_output=True, timeout=10)
        if tls.returncode:
            raise unittest.SkipTest('PHP OpenSSL module required for the signed worker fixture')

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.home = Path(temp.name)
        self.physical = self.home / 'entware'
        self.alias = self.home / 'opt'
        self.alias.symlink_to(self.physical, target_is_directory=True)
        for path in ('var/lib/nfqws2-asus', 'share/nfqws-asus-web/assets', 'share/nfqws2-asus'):
            (self.physical / path).mkdir(parents=True, mode=0o700)
        for directory in (self.physical, *self.physical.rglob('*')):
            if directory.is_dir():
                directory.chmod(0o700)
        self.factory = self.physical / 'share/nfqws-asus-web'
        self.store = self.physical / 'var/lib/nfqws2-asus/panel-static'
        self.marker = self.physical / 'share/nfqws2-asus/panel-backend.sha256'
        write(self.marker, (PIN + '\n').encode(), 0o644)
        write(self.marker.with_name('update-release-key.pem'), self.public, 0o644)
        write(self.factory / 'index.html', FACTORY, 0o644)

    def bundle(self, label, asset=None, asset_content=None, pin=PIN):
        root = self.home / ('release-' + label)
        payload = root / 'payload'
        root.mkdir(mode=0o700)
        payload.mkdir(mode=0o700)
        name = asset or f'entry.{label * 8}.js'
        index = f'<!doctype html><title>{label}</title><script type="module" src="/assets/{name}"></script>'.encode()
        contents = {'index.html': index, name: asset_content or f'export const item = "{label}";'.encode()}
        manifest = json.dumps({'schema': 1, 'arch': 'aarch64-3.10', 'build': 116, 'package_sha256': 'c' * 64,
                               'compatible_payload': pin,
                               'files': {leaf: {'size': len(body), 'sha256': digest(body)} for leaf, body in contents.items()}},
                              sort_keys=True, separators=(',', ':')).encode() + b'\n'
        signature = subprocess.check_output(['openssl', 'dgst', '-sha256', '-sign', self.key], input=manifest, timeout=10)
        write(root / 'manifest.json', manifest)
        write(root / 'manifest.sig', b64encode(signature) + b'\n')
        for leaf, data in contents.items():
            write(payload / leaf, data)
        return root, digest(manifest), contents

    def run_worker(self, operation, gen=0, source='', fault='', memory=None):
        memory_option = [] if memory is None else ['-d', f'memory_limit={memory}']
        return subprocess.run([*self.php, *memory_option, '-r', RUN, str(self.web), str(self.lib), str(self.alias), str(self.home),
                               operation, str(gen), str(source), fault],
                              capture_output=True, timeout=12)

    def state(self, operation='status', gen=0, source=''):
        result = self.run_worker(operation, gen, source)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(result.stderr, b'')
        return json.loads(result.stdout)

    def refuse(self, error, operation, gen=0, source='', fault=''):
        result = self.run_worker(operation, gen, source, fault)
        self.assertEqual(result.returncode, 4, result.stdout + result.stderr)
        self.assertEqual(result.stderr.decode(), error)
        self.assertEqual(result.stdout, b'')

    def index(self):
        result = self.run_worker('open')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return result.stdout

    def test_signed_roundtrip_keeps_old_assets_and_explicit_factory_sentinel(self):
        a, a_id, items = self.bundle('a')
        self.assertEqual(self.state(), {'generation': 0, 'active': None, 'previous': None})
        self.assertFalse(self.store.exists())
        self.assertEqual(self.index(), FACTORY)
        self.assertEqual(self.state('install', 0, a), {'generation': 1, 'active': a_id, 'previous': None})
        self.assertEqual(self.index(), items['index.html'])
        self.assertEqual(self.state('rollback', 1), {'generation': 2, 'active': None, 'previous': a_id})
        self.assertEqual(self.index(), FACTORY)
        self.assertEqual(self.state('rollback', 2), {'generation': 3, 'active': a_id, 'previous': None})
        self.assertEqual(self.index(), items['index.html'])
        for leaf in (f'current-{PIN}.json', f'manifests/{a_id}.json', f'manifests/{a_id}.sig', f'indexes/{a_id}.html', 'assets/entry.aaaaaaaa.js'):
            self.assertEqual((self.store / leaf).stat().st_mode & 0o777, 0o600)
        for leaf in ('assets', 'manifests', 'indexes'):
            self.assertEqual((self.store / leaf).stat().st_mode & 0o777, 0o700)

    def test_corrupted_current_can_rollback_but_cannot_be_chosen_as_predecessor(self):
        a, a_id, items = self.bundle('a')
        b, b_id, _ = self.bundle('b')
        self.state('install', 0, a)
        self.state('install', 1, b)
        write(self.store / 'indexes' / f'{b_id}.html', b'corrupt')
        self.assertEqual(self.index(), FACTORY)
        self.assertEqual(self.state('rollback', 2), {'generation': 3, 'active': a_id, 'previous': b_id})
        self.assertEqual(self.index(), items['index.html'])
        self.refuse('invalid_panel_payload', 'rollback', 3)
        self.assertEqual(self.state()['generation'], 3)

    def test_stale_generation_and_active_package_lock_block_publication(self):
        a, _, _ = self.bundle('a')
        b, _, _ = self.bundle('b')
        self.state('install', 0, a)
        self.refuse('stale_panel_generation', 'install', 0, b)
        self.refuse('busy', 'locked', 1, b)
        self.assertFalse((self.store / 'assets' / 'entry.bbbbbbbb.js').exists())

    def test_invalid_signature_asset_extras_and_incompatible_pin_never_publish(self):
        a, _, _ = self.bundle('a')
        signature = a / 'manifest.sig'
        valid = signature.read_bytes()
        write(signature, b'garbage')
        self.refuse('invalid_signature', 'install', 0, a)
        write(signature, valid)
        write(a / 'payload' / 'extra.aaaaaaaa.js', b'invalid extra')
        self.refuse('invalid_panel_payload', 'install', 0, a)
        b, _, _ = self.bundle('b', pin='d' * 64)
        self.refuse('invalid_panel_manifest', 'install', 0, b)
        self.assertEqual(self.state()['generation'], 0)
        self.assertEqual(list((self.store / 'assets').iterdir()), [])

    def test_tampered_private_stage_never_makes_asset_reachable(self):
        a, _, _ = self.bundle('a')
        self.refuse('invalid_panel_payload', 'install', 0, a, 'staged-tamper')
        self.assertEqual(self.index(), FACTORY)
        self.assertEqual(list((self.store / 'assets').iterdir()), [])
        self.assertEqual(list((self.store / 'manifests').iterdir()), [])

    def test_previous_signature_is_rechecked_before_rollback(self):
        a, a_id, _ = self.bundle('a')
        b, b_id, items = self.bundle('b')
        self.state('install', 0, a)
        self.state('install', 1, b)
        write(self.store / 'manifests' / (a_id + '.sig'), b'invalid')
        self.refuse('invalid_signature', 'rollback', 2)
        self.assertEqual(self.state(), {'generation': 2, 'active': b_id, 'previous': a_id})
        self.assertEqual(self.index(), items['index.html'])

    def test_collision_with_accepted_or_factory_asset_refuses_entire_selection(self):
        a, _, items = self.bundle('a')
        leaf, data = next((leaf, data) for leaf, data in items.items() if leaf.endswith('.js'))
        other = b'X' * len(data)
        write(self.factory / 'assets' / leaf, other, 0o644)
        self.refuse('panel_asset_collision', 'install', 0, a)
        write(self.factory / 'assets' / leaf, data, 0o644)
        self.state('install', 0, a)
        b, b_id, _ = self.bundle('b', asset=leaf, asset_content=other)
        (self.factory / 'assets' / leaf).unlink()
        self.refuse('panel_asset_collision', 'install', 1, b)
        self.assertFalse((self.store / 'manifests' / (b_id + '.json')).exists())
        self.assertEqual((self.store / 'assets' / leaf).read_bytes(), data)

    def test_source_links_and_selector_symlinks_refused(self):
        a, _, _ = self.bundle('a')
        impostor = self.home / 'impostor'
        impostor.symlink_to(a, target_is_directory=True)
        self.refuse('invalid_state', 'install', 0, impostor)
        self.state('install', 0, a)
        current = self.store / f'current-{PIN}.json'
        control = current.with_name('old-selector')
        current.rename(control)
        current.symlink_to(control)
        self.refuse('invalid_panel_payload', 'status')
        self.assertEqual(self.index(), FACTORY)

    def test_pre_and_post_commit_process_loss_preserves_readable_verified_generation(self):
        a, a_id, items = self.bundle('a')
        for failure, expected in [('before-selector-rename', 0), ('after-selector-rename', 1)]:
            with self.subTest(failure=failure):
                result = self.run_worker('install', 0, a, failure)
                self.assertEqual(result.returncode, 79, result.stdout + result.stderr)
                self.assertEqual(self.state()['generation'], expected)
                self.assertEqual(self.index(), FACTORY if expected == 0 else items['index.html'])
        self.assertEqual(self.state('rollback', 1), {'generation': 2, 'active': None, 'previous': a_id})
        self.assertEqual(list(self.store.glob('.stage-*')), [])

    def test_directory_sync_error_after_rename_is_not_reported_as_success(self):
        a, a_id, items = self.bundle('a')
        self.refuse('panel_storage_unavailable', 'install', 0, a, 'sync-error')
        self.assertEqual(self.state(), {'generation': 1, 'active': a_id, 'previous': None})
        self.assertEqual(self.index(), items['index.html'])

    def test_cli_http_context_is_rejected_before_installed_paths_are_opened(self):
        result = subprocess.run([*self.php, self.lib / 'panel-static-worker.php', 'status'],
                                env=dict(os.environ, REQUEST_METHOD='GET'), capture_output=True, timeout=10)
        self.assertEqual(result.returncode, 2, result.stdout + result.stderr)
        self.assertEqual(result.stdout, b'')

    def test_exact_entware_cgi_argument_entry_rejects_non_root(self):
        qemu = FIXTURE_RUNTIME / 'qemu-aarch64'
        sysroot = FIXTURE_RUNTIME / 'aarch64-sysroot'
        cgi = sysroot / 'opt/bin/php8-cgi'
        if os.geteuid() == 0 or not (qemu.is_file() and cgi.is_file()):
            self.skipTest('the retained CGI fixture requires an unprivileged AArch64 runner')
        result = subprocess.run([qemu, '-L', sysroot, '-E', f'LD_LIBRARY_PATH={sysroot}/opt/lib', cgi, '-n', '-d',
                                 f'extension={FIXTURE_OPENSSL}', '-d', 'register_argc_argv=1', '-q', '-f',
                                 self.lib / 'panel-static-worker.php', '--', 'status'],
                                capture_output=True, timeout=10)
        # A silent exit 0 would mean CGI never entered the worker.
        self.assertEqual(result.returncode, 2, result.stdout + result.stderr)
        self.assertEqual(result.stdout, b'')

    def test_large_assets_copy_and_compare_under_eight_mebibytes_of_php_memory(self):
        contents = b'export const data = true;\n' + b' ' * (6 * 1024 * 1024)
        leaf = 'entry.aaaaaaaa.js'
        a, a_id, _ = self.bundle('a', asset=leaf, asset_content=contents)
        b, b_id, _ = self.bundle('b', asset=leaf, asset_content=contents)
        write(self.factory / 'assets' / leaf, contents, 0o644)
        for generation, source, expected in ((0, a, a_id), (1, b, b_id)):
            result = self.run_worker('install', generation, source, memory='8M')
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(json.loads(result.stdout)['active'], expected)
        result = self.run_worker('rollback', 2, memory='8M')
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(json.loads(result.stdout)['active'], a_id)
        self.assertEqual(digest((self.store / 'assets' / leaf).read_bytes()), digest(contents))

    def test_full_package_pin_change_selects_factory_until_a_compatible_install(self):
        a, a_id, old_items = self.bundle('a')
        next_pin = 'a' * 64
        b, b_id, new_items = self.bundle('b', pin=next_pin)
        self.state('install', 0, a)
        write(self.marker, (next_pin + '\n').encode(), 0o644)
        self.assertEqual(self.state(), {'generation': 0, 'active': None, 'previous': None})
        self.assertEqual(self.index(), FACTORY)
        self.assertEqual(self.state('install', 0, b), {'generation': 1, 'active': b_id, 'previous': None})
        self.assertEqual(self.index(), new_items['index.html'])
        write(self.marker, (PIN + '\n').encode(), 0o644)
        self.assertEqual(self.state(), {'generation': 1, 'active': a_id, 'previous': None})
        self.assertEqual(self.index(), old_items['index.html'])

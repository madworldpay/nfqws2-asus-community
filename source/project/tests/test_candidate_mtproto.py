"""Inspect the actual staged Entware payload without calling the package manager."""
import ast
import hashlib
import subprocess
import unittest
from test_dpi_normalize import ROOT
import sys
sys.path.insert(0, str(ROOT))
from keenetic import build


class EntwarePayloadTests(unittest.TestCase):
    def test_controller_pins_the_service_and_runner_emitted_for_each_platform(self):
        for keenetic in (False, True):
            with self.subTest(keenetic=keenetic):
                files = build.entware.mtproto_payload(keenetic=keenetic)
                directory = build.LIB + '/mtproto/'
                install = files[directory + 'install.sh'][0]
                controller = ast.parse(files[directory + 'control.py'][0])
                pins = {item.targets[0].id: item.value.value for item in controller.body
                        if isinstance(item, ast.Assign) and isinstance(item.targets[0], ast.Name)
                        and item.targets[0].id in ('RUNNER_SHA', 'SERVICE_SHA')}
                for name, marker, end in [
                    ('SERVICE_SHA', b"cat > \"$work/service\" <<'SH'\n", b'\nSH\n'),
                    ('RUNNER_SHA', b"cat > \"$root/run.py\" <<'PY'\n", b'\nPY\n'),
                ]:
                    self.assertEqual(install.count(marker), 1)
                    body, found, _ = install.split(marker, 1)[1].partition(end)
                    self.assertTrue(found)
                    self.assertEqual(hashlib.sha256(body + b'\n').hexdigest(), pins[name], name)
                # The shell ownership check precedes the Python controller.
                self.assertIn(b"'" + pins['SERVICE_SHA'].encode() + b"' \"$service\"", install)

    def test_worker_and_router_installer(self):
        for keenetic in (False, True):
            with self.subTest(keenetic=keenetic):
                files = build.entware.mtproto_payload(keenetic=keenetic)
                program = build.LIB + '/mtproto/install.sh'
                body, mode = files[program]
                self.assertEqual(mode, 0o755)
                self.assertNotIn(b'@@MTPROTO_', body)
                self.assertIn(b'/opt/bin/busybox' if keenetic else b'/opt/libexec/nfqws2-asus/busybox', body)
                subprocess.run(['sh','-n'], input=body, check=True)
                for name in ['worker.php','command.php','control.py','checkpoint.py','probe.py','transition.py','readiness.py']:
                    raw, mode = files[build.LIB+'/mtproto/'+name]
                    self.assertTrue(raw)
                    self.assertEqual(mode, 0o644)
                    if name.endswith('.py'):
                        compile(raw, name, 'exec')

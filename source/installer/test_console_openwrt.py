"""Exercise the local SSH action with OpenWrt ash and PHP CGI, without stty."""
from pathlib import Path
import os
import pty
import select
import subprocess
import tempfile
import unittest

IMAGE = os.environ.get('NFQWS_TEST_DOCKER25')
INSTALLER = Path(__file__).resolve().with_name('install.sh')
PUBLIC = INSTALLER.parent.parent / 'project/webui/web/public'


@unittest.skipUnless(IMAGE, 'local OpenWrt 25.12 PHP image required')
class OpenWrtConsolePassword(unittest.TestCase):
    def test_native_ash_masks_input_and_panel_verifies_the_result(self):
        with tempfile.TemporaryDirectory() as work:
            root = Path(work)
            for name in ('asus.php', 'platform.php'):
                (root/name).write_bytes((PUBLIC/name).read_bytes())
            (root/'platform-profile.json').write_text('{"schema_version":1,"platform":"openwrt"}')
            (root/'check.php').write_text("""<?php
require '/usr/share/nfqws2-web/asus.php';
$current=asusWebReadAuth();
if (!asusWebAuthenticate('root','fixture-only-$test-%a123',$current) ||
    asusWebAuthenticate('root','incorrect-input',$current)) exit(2);
if ($current['mode']!=='password' || (fileperms(ASUS_WEB_AUTH_FILE)&0777)!==0600) exit(1);
""")
            (root/'entry.sh').write_text("""set -e
cp /entry/*.php /entry/platform-profile.json /usr/share/nfqws2-web/
umask 077
cd /etc/nfqws2-web
echo '{"mode":"system","username":"root","password_hash":""}' >auth.json
if command -v stty >/dev/null 2>&1; then exit 92; fi
sh /entry/install.sh --panel-password
php8-cgi -n -d cgi.force_redirect=0 -q -f /entry/check.php
echo STEP_OK
""")
            (root/'install.sh').write_bytes(INSTALLER.read_bytes())
            root.chmod(0o755)
            for f in root.iterdir():
                f.chmod(0o644)
            command = [
                'docker','run','--rm','--pull=never','-it','--network=none','--read-only',
                '--cap-drop=ALL','--security-opt=no-new-privileges','--pids-limit','48',
                '--tmpfs','/tmp:rw,noexec,size=3m','--tmpfs','/etc/nfqws2-web:rw,mode=700,size=1m',
                '--mount',f'type=bind,src={root},dst=/entry,readonly',
                '--tmpfs','/usr/share/nfqws2-web:rw,mode=755,size=2m',
                IMAGE,'sh','/entry/entry.sh',
            ]
            self.verify_terminal(command)

    def verify_terminal(self, command):
        master, slave = pty.openpty()
        try:
            with subprocess.Popen(command, stdin=slave, stdout=slave, stderr=slave) as proc:
                output = b''
                try:
                    for _ in range(2):
                        while not output.endswith(b': '):
                            if not select.select([master], [], [], 5)[0]:
                                self.fail('OpenWrt did not prompt in the interactive SSH fixture')
                            output += os.read(master,4096)
                        # Send immediately. An earlier variant echoed a fast paste.
                        os.write(master,b'fixture-only-$test-%a123\n')
                        output += b'\n'
                    proc.wait(timeout=8)
                    while select.select([master],[],[],0.1)[0]:
                        output += os.read(master,4096)
                finally:
                    if proc.poll() is None:
                        proc.kill()
                self.assertEqual(proc.returncode, 0)
                self.assertIn(b'STEP_OK', output)
                self.assertNotIn(b'fixture-only-', output)
        finally:
            os.close(master)
            os.close(slave)

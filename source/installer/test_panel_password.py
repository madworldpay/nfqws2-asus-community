"""Use a disposable SSH-like terminal. The test guest has no network or host /etc."""
import json
import os
from pathlib import Path
import pty
import select
import shlex
import shutil
import subprocess
import tempfile
import termios
import unittest

INSTALL = Path(__file__).resolve().with_name('install.sh')
PUBLIC = INSTALL.parent.parent / 'project/webui/web/public'
PHP = os.environ.get('PHP_CGI_TEST_BINARY') or os.environ.get('PHP_TEST_BINARY')


@unittest.skipUnless(PHP and shutil.which('bwrap'), 'isolated PHP fixture required')
class PanelSetupTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        for directory in ['etc', 'opt/etc', 'opt/bin', 'usr/share', 'usr/bin', 'tmp', 'dev', 'proc']:
            (self.root/directory).mkdir(parents=True, exist_ok=True)

    def prepare(self, platform='asus-entware'):
        native = platform == 'openwrt'
        if native:
            (self.root/'etc/openwrt_release').touch()
        web = self.root / ('usr/share/nfqws2-web' if native else 'opt/share/nfqws-asus-web')
        auth = self.root / ('etc/nfqws2-web/auth.json' if native else 'opt/etc/nfqws-asus-web/auth.json')
        web.mkdir(parents=True)
        for f in ('asus.php', 'platform.php'):
            shutil.copyfile(PUBLIC/f, web/f)
        (web/'platform-profile.json').write_text(json.dumps({'schema_version':1, 'platform':platform}))
        auth.parent.mkdir()
        auth.write_text(json.dumps({'mode':'system', 'username':'root', 'password_hash':''}))
        auth.chmod(0o600)
        self.auth = auth
        for name in ['sh','stty','cat','rm','rmdir','mktemp','id']:
            shutil.copyfile(shutil.which(name), self.root/'usr/bin'/name)
            (self.root/'usr/bin'/name).chmod(0o755)
        self.command = ['bwrap', '--unshare-user', '--unshare-pid', '--unshare-net', '--die-with-parent',
                        '--uid', '0', '--gid', '0', '--bind', str(self.root), '/', '--ro-bind', '/usr/lib', '/usr/lib',
                        '--symlink', 'usr/bin', '/bin', '--symlink', 'usr/lib', '/lib',
                        '--ro-bind', '/usr/lib64', '/usr/lib64', '--symlink', 'usr/lib64', '/lib64',
                        '--dev', '/dev', '--proc', '/proc',
                        '--ro-bind', str(web), '/usr/share/nfqws2-web' if native else '/opt/share/nfqws-asus-web',
                        '--ro-bind', PHP, '/usr/bin/php8-cgi' if native else '/opt/bin/php-cgi',
                        '--ro-bind', str(INSTALL), '/install.sh', '/bin/sh', '/install.sh', '--panel-password']

        if os.environ.get('NFQWS_TEST_ASUS_PHP_ABI'):
            # Both Entware binaries use an absolute interpreter under /opt/lib.
            abi = os.environ['NFQWS_TEST_ASUS_PHP_ABI']
            cpu = {'aarch64-3.10': 'aarch64', 'armv7-2.6': 'arm'}[abi]
            guest = Path(os.environ['NFQWS_TEST_ENTWARE_PHP_ROOTS']) / abi / 'opt'
            emulator = Path(os.environ['NFQWS_TEST_QEMU_DIR']) / ('qemu-' + cpu)
            shim = self.root/'run-php.sh'
            shim.write_text('#!/bin/sh\nexec /qemu /guest-cgi "$@"\n')
            shim.chmod(0o755)
            self.command[self.command.index(PHP)] = str(shim)
            self.command[-3:-3] = [
                '--ro-bind', str(emulator), '/qemu', '--ro-bind', str(guest/'bin/php-cgi'), '/guest-cgi',
                '--ro-bind', str(guest/'lib'), '/opt/lib',
            ]
            return

        # The local CGI wrapper loads a relocatable runtime from its own directory.
        runtime = Path(PHP).resolve().parent
        if (runtime/'php-cgi-real').is_file() and (runtime/'lib/libc.so').is_file():
            wrapper = shlex.split(Path(PHP).read_text().splitlines()[1])
            target = Path(wrapper[1]).parents[1]
            self.assertEqual(target.resolve(), runtime)
            self.command[-3:-3] = ['--ro-bind', str(runtime), str(target)]

    def interactive(self, replies, expect_ok, *, during_input=None):
        master, slave = pty.openpty()
        try:
            original = termios.tcgetattr(slave)
            with subprocess.Popen(self.command, stdin=slave, stdout=slave, stderr=slave, start_new_session=True) as proc:
                output = b''
                try:
                    for reply in replies:
                        while not output.endswith(b': '):
                            if not select.select([master], [], [], 1.5)[0]:
                                self.fail('missing password prompt: ' + output.decode(errors='replace')[-240:])
                            output += os.read(master, 4096)
                        self.assertFalse(termios.tcgetattr(slave)[3] & termios.ECHO)
                        if during_input is not None:
                            during_input()
                            during_input = None
                        os.write(master, reply + (b'' if reply == b'\x04' else b'\n'))
                        output += b'\n'
                    proc.wait(timeout=6)
                    while select.select([master], [], [], 0.05)[0]:
                        output += os.read(master, 4096)
                finally:
                    if proc.poll() is None:
                        proc.kill()
                self.assertEqual(original, termios.tcgetattr(slave))
                self.assertEqual(proc.returncode == 0, expect_ok, output.decode(errors='replace')[-196:])
                for secret in replies:
                    if secret and secret != b'\x04':
                        self.assertNotIn(secret, output)
                self.assertEqual(list((self.root/'tmp').iterdir()), [])
                return output
        finally:
            os.close(slave)
            os.close(master)

    def test_interactive_password_is_private_and_local(self):
        self.prepare()
        password = b'fixture-Set-$x-12'
        self.interactive([password, password], True)
        record = json.loads(self.auth.read_text())
        self.assertEqual(record['mode'], 'password')
        self.assertEqual(record['username'], 'root')
        self.assertRegex(record['password_hash'], r'^\$2y\$')
        self.assertNotIn(password, self.auth.read_bytes())
        self.assertEqual(self.auth.stat().st_mode & 0o777, 0o600)
        # Reuse the installed panel's ordinary password verifier.
        probe = self.root/'verify.php'
        probe.write_text('''<?php
require '/opt/share/nfqws-asus-web/asus.php';
$account=asusWebReadAuth();
exit(asusWebAuthenticate('root', trim(file_get_contents('php://stdin')), $account) ? 0 : 1);
''')
        args = self.command[:-3]+['/opt/bin/php-cgi','-n','-d','cgi.force_redirect=0','-q','-f','/verify.php']
        for secret, expected in [(password, 0), (b'wrong-credential', 1)]:
            check = subprocess.run(args, input=secret+b'\n', capture_output=True, timeout=4)
            self.assertEqual(check.returncode, expected)

    def test_asus_login_shell_without_id_or_command(self):
        self.prepare()
        (self.root/'usr/bin/id').unlink()
        shim = self.root/'limited.sh'
        shim.write_text('command() { return 127; }\nset -- --panel-password\n. /install.sh\n')
        self.command[-2:] = ['/limited.sh']
        secret = b'fixture-AX86-pro-only'
        self.interactive([secret, secret], True)
        self.assertEqual(json.loads(self.auth.read_text())['mode'], 'password')

    @unittest.skipIf(os.environ.get('NFQWS_TEST_ASUS_PHP_ABI'), 'native OpenWrt has a separate CGI')
    def test_native_system_account_can_be_locked(self):
        self.prepare('openwrt')
        password = 'длинная фраза 123'.encode()
        self.interactive([password, password], True)
        self.assertEqual(json.loads(self.auth.read_text())['mode'], 'password')

    def test_bad_input_never_opens_or_overwrites_existing_account(self):
        self.prepare()
        original = self.auth.read_bytes()
        for replies in [[b''], [b'a'*73], [b'fixture-secret-a', b'fixture-secret-b']]:
            self.assertIn(b'install_panel_input', self.interactive(replies, False))
            self.assertEqual(original, self.auth.read_bytes())

    def test_refuse_redirected_input_and_arguments(self):
        self.prepare()
        original = self.auth.read_bytes()
        for params, code in [([], b'install_panel_tty'), (['extra'], b'install_usage')]:
            result = subprocess.run(self.command+params, input=b'test input\n', capture_output=True, timeout=5)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn(code, result.stderr)
            self.assertEqual(original, self.auth.read_bytes())

    def test_corrupt_file_and_link_fail_closed(self):
        self.prepare()
        self.auth.write_text('{bad')
        self.assertIn(b'install_panel_auth', self.interactive([], False))
        original = self.auth.with_suffix('.orig')
        self.auth.rename(original)
        self.auth.symlink_to(original.name)
        self.assertIn(b'install_panel_auth', self.interactive([], False))
        self.assertEqual(original.read_text(), '{bad')


    def test_existing_auth_changes_during_prompt_are_kept(self):
        self.prepare()
        newer = json.dumps({'mode':'password','username':'admin','password_hash':'changed-elsewhere'})
        out = self.interactive([b'temporary-test-value']*2, False,
                               during_input=lambda: self.auth.write_text(newer))
        self.assertIn(b'install_panel_auth',out)
        self.assertEqual(self.auth.read_text(),newer)

    def test_entware_keeps_its_own_login_even_when_redirected(self):
        self.prepare('keenetic-entware')
        original = self.auth.read_bytes()
        shutil.copyfile(shutil.which('true'),self.root/'usr/bin/ndmc')
        (self.root/'usr/bin/ndmc').chmod(0o755)
        current = subprocess.run(self.command, input=b'', capture_output=True, timeout=5)
        self.assertEqual(current.returncode,0,current.stderr[:120])
        self.assertIn(b'Entware',current.stdout)
        self.assertIn(b'passwd',current.stdout)
        self.assertEqual(self.auth.read_bytes(), original)

    def test_cancel_restores_terminal_and_does_not_save(self):
        self.prepare()
        first = self.auth.read_bytes()
        # The terminal interprets Ctrl-D on an empty line as end of input.
        self.assertIn(b'install_panel_tty', self.interactive([b'\x04'], False))
        self.assertEqual(self.auth.read_bytes(),first)

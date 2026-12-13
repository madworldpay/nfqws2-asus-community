"""Exercise the panel entry point with disposable files and no router services."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC


class PublicStrategyPickerTests(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        for path in PUBLIC.glob('*.php'):
            shutil.copyfile(path, self.root / path.name)

        platform = self.root / 'platform.php'
        platform.write_text(
            platform.read_text().replace("'/opt'", repr(str(self.root)))
            .replace("'/opt/etc/init.d/S51nfqws2'", repr(str(self.root / 'S51nfqws2')))
            .replace("'/opt/etc/nfqws-asus-web'", repr(str(self.root / 'web-config')))
        )
        asus = self.root / 'asus.php'
        asus.write_text(
            asus.read_text().replace(
                "NfqwsPlatform::translate('/opt/etc/nfqws-asus-web/auth.json')",
                "__DIR__.'/auth.json'",
            ),
        )
        (self.root / 'auth.json').write_text(
            json.dumps({'mode': 'password', 'username': 'fixture', 'password_hash': ''}),
        )
        opkg = self.root / 'opkg'
        opkg.write_text('#!/bin/sh\nprintf "Version: 1.3.2-asus6+b115\\n"\n')
        opkg.chmod(0o700)

    def request(self, method, fields):
        code = r"""
        ini_set('session.save_path',$argv[1]);
        $_SERVER['REQUEST_METHOD']=$argv[2];
        if ($argv[2]==='GET') $_GET=json_decode($argv[3], true);
        else $_POST=json_decode($argv[3], true);
        register_shutdown_function(function(){echo "\nHTTP_STATUS=".http_response_code();});
        require $argv[1].'/index.php';
        """
        run = subprocess.run(
            [PHP, '-n', '-r', code, str(self.root), method, json.dumps(fields)],
            text=True, capture_output=True, timeout=15,
            env=os.environ | {'PATH': f'{self.root}:{os.environ["PATH"]}'},
        )
        self.assertEqual(run.returncode, 0, run.stderr)
        self.assertEqual(run.stderr, '')
        body, status = run.stdout.rsplit('\nHTTP_STATUS=', 1)
        return int(status), json.loads(body)

    def test_missing_and_public_markers_reject_old_browser_requests(self):
        for marker in (None, 'public\n'):
            with self.subTest(marker=marker):
                if marker is not None:
                    (self.root / 'strategy-picker-build').write_text(marker)
                self.assertEqual(
                    self.request('GET', {'strategy-picker': '1'}),
                    (404, {'error': 'not_found'}),
                )
                for cmd in ('pickerplan', 'pickersynthesize', 'pickerextended', 'pickerapply',
                            'pickerexport', 'pickercancel', 'importsupplementstate',
                            'importsupplementpreview'):
                    with self.subTest(cmd=cmd):
                        self.assertEqual(self.request('POST', {'cmd': cmd}), (404, {'error': 'not_found'}))

    def test_untrusted_marker_does_not_enable_picker(self):
        marker = self.root / 'strategy-picker-build'
        marker.write_text('local\n')
        marker.chmod(0o666)
        for replace_with_link in (False, True):
            with self.subTest(symlink=replace_with_link):
                if replace_with_link:
                    marker.rename(self.root / 'marker')
                    (self.root / 'marker').chmod(0o644)
                    marker.symlink_to(self.root / 'marker')
                self.assertEqual(self.request('GET', {'strategy-picker': '1'}), (404, {'error': 'not_found'}))

    def test_public_status_and_unrelated_commands_follow_normal_dispatch(self):
        (self.root / 'strategy-picker-build').write_text('public\n')
        status, body = self.request('POST', {'cmd': 'status'})
        self.assertEqual(status, 200)
        self.assertIs(body['strategy_picker'], False)
        for cmd in ('importlocalpack', 'importcatalog', 'dpisitecheck'):
            with self.subTest(cmd=cmd):
                status, body = self.request('POST', {'cmd': cmd})
                self.assertEqual(status, 400)
                self.assertIn('error', body)

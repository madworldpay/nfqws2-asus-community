"""Only a genuine updater may stop the web server without revoking support."""
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import time
import unittest
from test_dpi_normalize import ROOT

class UpdateChannelContinuityTests(unittest.TestCase):
    def exercise(self, authorization):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d);web=subprocess.Popen(['sleep','30']);channel=subprocess.Popen(['sleep','30'])
            try:
                auth='' if authorization is None else 'asus_update_transaction() { [ "$1" = web-stop ] && '+('true' if authorization else 'false')+'; }\n'
                code='. '+str(ROOT/'asus/web-lib.sh')+'\n'+auth+f'''
web_technical_channel() {{ printf '%s\\n' "$1" >> {root/'calls'}; kill {channel.pid}; }}
web_kill() {{ kill {web.pid}; }}
cru() {{ :; }}
WEB_RUN={d}
web_stop
'''
                env={**os.environ,'NFQWS_UPDATE_PRESERVE_CHANNEL':'1'}
                p=subprocess.run(['/bin/sh','-c',code],capture_output=True,text=True,env=env,timeout=3)
                self.assertEqual(p.returncode,0,p.stderr);self.assertEqual(p.stderr,'')
                web.wait(timeout=2)
                if authorization:
                    self.assertIsNone(channel.poll(),'updater killed the independent channel')
                    self.assertFalse((root/'calls').exists())
                else:
                    channel.wait(timeout=2);self.assertEqual((root/'calls').read_text(),'stop\n')
            finally:
                for child in [web,channel]:
                    if child.poll() is None:child.terminate()
                    child.wait(timeout=2)
    def test_authorized_update_keeps_channel_process_alive(self):self.exercise(True)
    def test_normal_web_stop_revokes_channel_even_with_an_environment_flag(self):self.exercise(False)
    def test_legacy_missing_authorizer_revokes_channel(self):self.exercise(None)

import shlex
import test_package_update_apply as apply_fixtures
import test_package_update_rollback as rollback_fixtures

@unittest.skipUnless(apply_fixtures.NATIVE.is_file(), 'native PHP fixture required')
class UpdateChannelTransactionTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):apply_fixtures.PackageUpdateApplyTests.setUpClass()
    @classmethod
    def tearDownClass(cls):apply_fixtures.PackageUpdateApplyTests.tearDownClass()
    def test_real_installer_ancestry_keeps_channel_and_later_manual_stop_revokes_it(self):
        c=apply_fixtures.PackageUpdateApplyTests();c.setUp();self.addCleanup(c.doCleanups)
        channel=subprocess.Popen(['sleep','30'])
        self.addCleanup(lambda:(channel.terminate(),channel.wait()) if channel.poll() is None else None)
        calls=c.base/'channel-calls';web=c.base/'web-runtime';web.mkdir(mode=0o700)
        guard=shlex.join([str(c.php),'-n',str(c.entry),'authorize'])
        c.service.web.write_text('#!/bin/sh\ncase "$1" in status|start) exit 0;; stop) ;; *) exit 2;; esac\n. '+shlex.quote(str(ROOT/'asus/web-lib.sh'))+'\n'+
            'asus_update_transaction() { '+guard+' "$1"; }\n'+
            'web_technical_channel() { echo "$1" >> '+shlex.quote(str(calls))+'; kill '+str(channel.pid)+'; }\n'+
            'web_kill() { :; }\ncru() { :; }\nWEB_RUN='+shlex.quote(str(web))+'\nweb_stop\n')
        c.service.running();result=c.execute()
        self.assertEqual(result['state'],'succeeded',result);self.assertIsNone(channel.poll());self.assertFalse(calls.exists())
        r=subprocess.run([str(c.service.web),'stop'],capture_output=True,text=True,timeout=5)
        self.assertEqual(r.returncode,0,r.stderr);channel.wait(timeout=2);self.assertEqual(calls.read_text(),'stop\n')

    @unittest.skipUnless(rollback_fixtures.OPKG.is_file(), 'real offline opkg fixture required')
    def test_partial_install_rollback_preserves_channel_until_manual_revoke(self):
        rollback = rollback_fixtures.PackageRollbackApplyTests(
            'test_partial_install_failure_restores_old_package_before_running_service')
        self.addCleanup(rollback.doCleanups)
        rollback.setUp()
        c = rollback.case
        runtime = c.base / 'support'
        runtime.mkdir(mode=0o700)
        config = runtime / 'config.json'
        config.write_text(json.dumps({
            'runtime': str(runtime), 'temporary_parent': str(c.base),
            'journal': str(c.base / 'support-journal.json'), 'owner': os.getuid(),
            'ssh': str(runtime / 'transport'),
        }))
        php = [str(c.php), '-n']
        entry = runtime / 'support.php'
        entry.write_text('<?php require '+
            json.dumps(str(ROOT / 'webui/web/public/technical-channel.php'))+''';
        if ($argv[1] === 'identity') {
            echo json_encode(AsusTechnicalProcess::identity((int)$argv[2]));
            exit;
        }
        $channel = new AsusTechnicalChannel(json_decode(file_get_contents(__DIR__.'/config.json'), true));
        echo json_encode($argv[1] === 'stop' ? $channel->stop() : $channel->status());
        ''')
        command = [*php, str(entry)]

        def start_local(argv):
            process = subprocess.Popen(argv)
            self.addCleanup(process.wait, 2)
            self.addCleanup(lambda: process.kill() if process.poll() is None else None)
            return process

        def channel_call(*args):
            proc = subprocess.run([*command, *args], capture_output=True, text=True, timeout=5)
            self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
            self.assertEqual(proc.stderr, '')
            return json.loads(proc.stdout)

        def identity(pid):
            result = channel_call('identity', str(pid))
            self.assertIsNotNone(result)
            return result

        # Already approved synthetic session with two owned, inert children. No sockets.
        children = {}
        state = {'state': 'connected', 'stage': 'transport', 'session_id': 'c' * 32,
                 'activation_id': 'd' * 32, 'expires_at': int(time.time()) + 60,
                 'uptime_deadline': float(Path('/proc/uptime').read_text().split()[0]) + 60,
                 'identity': identity(os.getpid()), 'child_argv': {}}
        binary = runtime / 'transport'
        subprocess.run(['cc', '-x', 'c', '-', '-o', str(binary)],
                       input='#include <unistd.h>\nint main(void) { sleep(60); return 0; }\n',
                       text=True, check=True, capture_output=True, timeout=5)
        shutil.copyfile(binary, runtime / 'dropbear')
        for role, name in [('server_process', 'dropbear'), ('transport', 'transport')]:
            binary = runtime / name
            binary.chmod(0o700)
            argv = [str(binary)]
            process = start_local(argv)
            children[role] = process
            state[role] = identity(process.pid)
            state['child_argv'][role] = argv
        unrelated = start_local(['sleep', '60'])
        state_file = runtime / 'state.json'
        state_file.write_text(json.dumps(state))
        state_file.chmod(0o600)
        original = state_file.read_bytes()
        self.assertEqual(channel_call('status')['state'], 'connected')

        calls = c.base / 'channel-calls'
        web = c.base / 'web-runtime'
        web.mkdir(mode=0o700)
        c.service.web.write_text('#!/bin/sh\ncase "$1" in status|start) exit 0;; stop) ;; *) exit 2;; esac\n. '+
            shlex.quote(str(ROOT / 'asus/web-lib.sh'))+'\n'+
            'asus_update_transaction() { '+shlex.join([*php, str(c.entry), 'authorize'])+' "$1"; }\n'+
            'web_technical_channel() { printf "%s\\n" "$1" >> '+shlex.quote(str(calls))+'; '+shlex.join(command)+' "$1"; }\n'+
            'web_kill() { :; }\ncru() { :; }\nWEB_RUN='+shlex.quote(str(web))+'\nweb_stop\n')
        c.service.running()
        result = c.execute()
        self.assertEqual((result['state'], result['code']), ('failed', 'update_rolled_back'), result)
        self.assertEqual(json.loads((c.op / 'update-failure.json').read_text())['code'], 'install_failed')
        self.assertTrue(result['settings_verified'])
        self.assertEqual(result['core_state'], 'running')
        self.assertFalse(calls.exists(), 'updater invoked an ordinary channel stop')
        self.assertEqual(state_file.read_bytes(), original)
        for role, process in children.items():
            self.assertEqual(identity(process.pid), state[role])

        manual_stop = subprocess.run([str(c.service.web), 'stop'], capture_output=True, text=True, timeout=5)
        self.assertEqual(manual_stop.returncode, 0, manual_stop.stderr)
        self.assertEqual(calls.read_text(), 'stop\n')
        self.assertEqual(json.loads(manual_stop.stdout)['state'], 'stopped')
        for process in children.values():
            process.wait(timeout=2)
        self.assertIsNone(unrelated.poll(), 'manual stop touched an unrelated process')
        status = channel_call('status')
        self.assertEqual((status['state'], status['expires_at']), ('stopped', state['expires_at']))

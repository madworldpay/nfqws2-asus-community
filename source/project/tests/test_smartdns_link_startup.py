"""NFQWS2 writes PID files without terminating newlines."""
from pathlib import Path
import subprocess
import tempfile
import unittest


LIFECYCLE = Path(__file__).resolve().parents[1] / 'asus/lifecycle.sh'


class SmartDnsLinkStartupTests(unittest.TestCase):
    def test_supervisor_launch_handles_the_core_pidfile(self):
        source = LIFECYCLE.read_text()
        start = source.index('    if [ -n "$link_token" ]; then\n        local link_pid')
        block = source[start:source.index('\n    fi', start)+7]
        block = block.replace('/opt/lib/nfqws2-asus/smartdns/link-supervisor.sh', '"$1"')
        for pidfile, expected in [(b'1234', 'launch 1234'), (b'1234\n', 'launch 1234'),
                                  (b'1234\n500', 'clear'), (b'', 'clear'), (None, 'clear')]:
            with self.subTest(pidfile=pidfile), tempfile.TemporaryDirectory() as folder:
                root = Path(folder)
                pid = root / 'pid'
                events = root / 'events'
                if pidfile is not None:
                    pid.write_bytes(pidfile)
                supervisor = root / 'supervisor'
                supervisor.write_text('#!/bin/sh\nprintf "launch %s\\n" "$2" >> "$EVENTS"\n')
                supervisor.chmod(0o700)
                harness = (
                    'export PIDFILE="$2" EVENTS="$3"\n'
                    'link_token=0123456789abcdef0123456789abcdef\n'
                    'asus_smartdns_link() { printf "clear\\n" >> "$EVENTS"; }\n'
                    'fixture() {\n' + block + '\n}\n'
                    'fixture "$@"\nwait\n'
                )
                subprocess.run(['/bin/sh', '-c', harness, 'fixture', str(supervisor), str(pid), str(events)],
                               check=True, timeout=5)
                self.assertEqual(events.read_text().strip(), expected)


if __name__ == '__main__':
    unittest.main()

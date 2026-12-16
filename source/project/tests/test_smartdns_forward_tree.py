"""One fixed root-owned tree, verified again on each SmartDNS route read."""
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

LIB = Path(__file__).resolve().parents[1] / 'asus' / 'smartdns'
BB = shutil.which('busybox')
ROOT = '/jffs/nfqws2-asus-smartdns'
RUNTIME = '/jffs/nfqws2-smartdns-runtime'
PATHS = ['/', '/jffs', ROOT, ROOT + '/stat-proof', RUNTIME, RUNTIME + '/forward']
MODES = ['drwxr-xr-x', 'drwxr-xr-x', 'drwx------', '-rwx------', 'drwxr-xr-x', 'drwxr-xr-x']


@unittest.skipUnless(BB, 'BusyBox is required')
class ForwardTree(unittest.TestCase):
    def setUp(self):
        d = tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        self.directory = Path(d.name)
        self.bb = self.directory/'bb'
        self.bb.write_text("""#!/bin/sh
if [ "$1" = ls ]; then
    [ "$*" = "ls -ldn """ + ' '.join(PATHS) + """" ] || exit 1
    cat "$LISTING"
elif [ "$1" = awk ]; then
    exec "$BUSYBOX" "$@"
else
    exit 1
fi
""")
        self.bb.chmod(0o700)
        self.lines = [f'{m} 1 0 0 4096 Dec 15 23:00 {p}' for m,p in zip(MODES,PATHS)]

    def probe(self, lines, want, mount=0):
        (self.directory/'view').write_text('\n'.join(lines)+'\n')
        cmd = """
. "$1/live-journal.sh"
. "$1/live-recover.sh"
slj_bb=$2
export BUSYBOX="$3" LISTING="$4"
slj_use_stat_proof=1
slj_runtime_valid() { exit 71; }
mount_rc=$5
slj_runtime_mount_state() { echo mount; return "$mount_rc"; }
slr_protected_directory
"""
        for shell in (['/bin/sh'], [BB, 'ash']):
            result = subprocess.run([*shell, '-c', cmd, 'fixture', LIB, self.bb, BB, self.directory/'view', str(mount)],
                                    capture_output=True, text=True, timeout=5)
            self.assertEqual(result.returncode, want, (lines,result.stderr))
            self.assertEqual(result.stdout, 'mount\n' if want == 0 or mount else '')

    def test_exact_or_reordered_chain(self):
        self.probe(self.lines, 0)
        self.probe(self.lines[::-1], 0)

    def test_mount_is_still_checked(self):
        for rc in (1, 2):
            self.probe(self.lines, rc, rc)

    def test_missing_repeated_or_unexpected_path(self):
        self.probe(self.lines[:-1], 1)
        self.probe(self.lines[:-1]+self.lines[:1], 1)
        self.probe(self.lines[:-1]+[self.lines[-1]+'x'], 1)
        self.probe(self.lines+self.lines[:1], 1)

    def test_owner_and_links_at_every_level(self):
        for n in range(len(self.lines)):
            for bad in (self.lines[n].replace(' 1 0 ', ' 1 8 '), 'lrwxrwxrwx'+self.lines[n][10:]):
                lines = self.lines.copy()
                lines[n] = bad
                self.probe(lines, 1)
        lines = self.lines.copy()
        lines[3] = lines[3].replace(' 1 0 ', ' 2 0 ')
        self.probe(lines, 1)

    def test_changes_to_mode(self):
        for n in range(len(self.lines)):
            for pos in (5,8):
                lines = self.lines.copy()
                lines[n] = lines[n][:pos]+'w'+lines[n][pos+1:]
                self.probe(lines, 1)
        for n in (2,3,4,5):
            lines = self.lines.copy()
            lines[n] = lines[n][:3]+'-'+lines[n][4:]
            self.probe(lines, 1)

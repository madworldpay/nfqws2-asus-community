"""Validate the schema-2 module list before running any module on JFFS."""
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import unittest

LIB = Path(__file__).resolve().parents[1] / 'asus' / 'smartdns'
BOOTSTRAP = LIB / 'live-bootstrap.sh'
BUSYBOX = shutil.which('busybox')


@unittest.skipUnless(BUSYBOX, 'BusyBox is required')
class ModuleProof(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name) / 'test private'
        self.root.mkdir(mode=0o700)
        section = BOOTSTRAP.read_text().split('set -- live-journal.sh', 1)[1].split('slb_check_modules "$@"', 1)[0]
        self.modules = ['live-journal.sh', *re.findall(r'live-[a-z-]+\.sh', section)]
        self.assertEqual(len(set(self.modules)),len(self.modules))
        self.assertGreater(len(self.modules),20)
        for name in self.modules:
            self.assertTrue((LIB/name).is_file())
            path = self.root/name
            path.write_text('echo '+name+' >> "$sd_root/loaded"\n')
            path.chmod(0o700)
        self.last = self.root/self.modules[-1]

    def check_modules(self, valid, owner=None):
        code = r'''
sd_root=$1
sd_bb=$2
sd_owner=$3
. "$4"
# The other, separately verified helpers are outside this module-list test.
slj_dir() { return 0; }
sd_protected() { return 0; }
slb_load
'''
        for shell in (['/bin/sh'],[BUSYBOX,'ash']):
            log = self.root/'loaded'
            log.unlink(missing_ok=True)
            result = subprocess.run([*shell,'-c',code,'test',str(self.root),BUSYBOX,
                                     str(os.getuid() if owner is None else owner),str(BOOTSTRAP)],
                                    text=True,capture_output=True,timeout=5)
            self.assertEqual(result.returncode,0 if valid else 1,result.stderr)
            if valid:
                self.assertEqual(log.read_text().splitlines(),self.modules)
            else:
                self.assertFalse(log.exists())

    def test_exact_set_loads_in_original_order(self):
        self.check_modules(True)

    def test_missing_last_module_prevents_all_sourcing(self):
        self.last.unlink()
        self.check_modules(False)

    def test_non_private_or_non_executable(self):
        for mode in [0o600,0o701,0o710,0o770,0o4700]:
            with self.subTest(mode=oct(mode)):
                self.last.chmod(mode)
                self.check_modules(False)

    def test_unexpected_owner(self):
        self.check_modules(False,os.getuid()+1)

    def test_symlink(self):
        moved = self.root/'other'
        self.last.rename(moved)
        self.last.symlink_to(moved)
        self.check_modules(False)

    def test_hardlink(self):
        os.link(self.last,self.root/'extra')
        self.check_modules(False)

    def test_wrong_kind(self):
        self.last.unlink()
        self.last.mkdir(mode=0o700)
        self.check_modules(False)

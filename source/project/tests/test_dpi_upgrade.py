"""Upgrade only a panel-managed detector. No network or router is used."""
import hashlib
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from test_dpi_normalize import PHP, PUBLIC


class DpiUpgrade(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.root.chmod(0o711)
        self.new = b'\x7fELF\x02\x01' + bytes(12) + b'\xb7\x00' + bytes(44)
        self.old = hashlib.sha256(b'old').hexdigest()
        self.active = self.root / 'active.json'
        self.marker = dict(version='v5.0.0-alpha.21', sha256=self.old)
        self.active.write_text(json.dumps(self.marker))
        self.active.chmod(0o600)
        (self.root / self.old).write_bytes(b'old')
        (self.root / self.old).chmod(0o755)
        for f in ['manual', 'report.txt', 'prefs.json']:
            (self.root / f).write_bytes(b'keep')

    def attempt(self, fault=''):
        artifact = dict(size=len(self.new), sha256=hashlib.sha256(self.new).hexdigest(),
                        elf_class=2, elf_machine=183, previous_installed=[dict(self.marker, size=3)])
        php = """require $argv[1].'/dpi-install.php';
        $dir=$argv[2];$fault=$argv[3];$asset=json_decode($argv[4],true);$data=hex2bin($argv[5]);
        $calls=0;
        $fetch=function($a,$p)use(&$calls,$data,$fault,$dir){
            $calls++;
            if($fault==='offline')throw new RuntimeException('download_failed');
            if($fault==='conflict')file_put_contents($dir.'/active.json','{}');
            file_put_contents($p,$fault==='corrupt'?str_repeat('x',strlen($data)):$data);
        };
        $probe=fn()=>['exit'=>0,'stdout'=>'dpi-detector 5.0.0-alpha.'.($fault==='version'?'21':'22')];
        $i=new AsusDpiInstaller($dir,fileowner($dir),$asset,$fetch,$probe);
        $before=$i->installed();$err=null;$after=null;
        try{$after=$i->install(str_repeat('b',32));}catch(RuntimeException $e){$err=$e->getMessage();}
        echo json_encode([$before,$after,$err,$calls]);"""
        proc = subprocess.run([PHP,'-n','-r',php,str(PUBLIC),str(self.root),fault,
                               json.dumps(artifact),self.new.hex()], text=True, capture_output=True)
        self.assertEqual((proc.returncode,proc.stderr),(0,''),proc.stdout)
        for f in ['manual','report.txt','prefs.json']:
            self.assertEqual((self.root / f).read_bytes(),b'keep')
        self.assertFalse(any(self.root.glob('.*-*')))
        return json.loads(proc.stdout)

    def test_user_upgrade_replaces_verified_old_only_once(self):
        before,after,error,calls = self.attempt()
        self.assertEqual(before.get('previous_version'), self.marker['version'])
        self.assertFalse(before['installed'])
        self.assertEqual((after,error,calls),({'installed':True,'version':'v5.0.0-alpha.22'},None,1))
        self.assertEqual(json.loads(self.active.read_text())['version'],after['version'])
        self.assertFalse((self.root / self.old).exists())
        self.assertEqual(self.attempt(), [after,after,None,0])

    def test_failed_upgrade_keeps_previous_usable_then_retry(self):
        for fault,code in [('offline','download_failed'),('corrupt','download_hash'),('version','unsupported_binary')]:
            before,after,error,calls = self.attempt(fault)
            self.assertEqual((after,error,calls),(None,code,1))
            self.assertEqual(self.active.read_text(), json.dumps(self.marker))
            self.assertEqual((self.root/self.old).read_bytes(),b'old')
        self.assertTrue(self.attempt()[1]['installed'])

    def test_marker_change_never_overwritten(self):
        self.assertEqual(self.attempt('conflict')[2], 'invalid_state')
        self.assertEqual(self.active.read_text(),'{}')
        self.assertFalse((self.root / hashlib.sha256(self.new).hexdigest()).exists())
        self.assertEqual((self.root/self.old).read_bytes(),b'old')

    def test_wrong_ownership_or_content_is_not_treated_as_an_update(self):
        old = self.root / self.old
        old.unlink()
        old.symlink_to(self.root/'manual')
        before,_,error,calls = self.attempt()
        self.assertNotIn('previous_version',before)
        self.assertEqual((error,calls),('invalid_state',0))
        self.assertTrue(old.is_symlink())

    def test_existing_two_marker_install_is_compatible(self):
        h = hashlib.sha256(self.new).hexdigest()
        (self.root/h).write_bytes(self.new)
        (self.root/h).chmod(0o755)
        side = self.root / 'active-v5.0.0-alpha.22.json'
        side.write_text(json.dumps(dict(version='v5.0.0-alpha.22',sha256=h)))
        side.chmod(0o600)
        before,after,error,calls = self.attempt()
        self.assertEqual((before,after,error,calls),({'installed':True,'version':'v5.0.0-alpha.22'},)*2+(None,0))
        self.assertEqual(self.active.read_text(), json.dumps(self.marker))

"""The native rollback filter preserves exact foreign bytes, including EOF."""
import json
import subprocess
import tempfile
import unittest
from pathlib import Path
from test_dpi_normalize import ROOT,PHP,PUBLIC

FILTER=ROOT/'asus/smartdns/hook-edit.awk'


class SmartDnsNativeHookEditTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        p=subprocess.run([PHP,'-n','-r',"require $argv[1].'/smartdns-connect.php';echo AsusSmartDnsHook::BLOCK;",str(PUBLIC)],capture_output=True,check=True)
        cls.block=p.stdout

    def remove(self,body):
        if not FILTER.is_file():return 2,b'missing_native_hook_filter'
        with tempfile.TemporaryDirectory() as d:
            block=Path(d)/'block';block.write_bytes(self.block)
            result=subprocess.run(['/bin/busybox','awk','-v','expected='+str(block),'-v','ending='+('1' if body.endswith(b'\n') else '0'),'-f',str(FILTER)],input=body,capture_output=True,timeout=3)
        self.assertEqual(result.stderr,b'');return result.returncode,result.stdout

    def php_edit(self,operation,body):
        code="""require $argv[1].'/smartdns-connect.php';
        try {echo AsusSmartDnsHook::{$argv[2]}(stream_get_contents(STDIN));}
        catch(RuntimeException $e){if($e->getMessage()==='hook_conflict')exit(2);throw $e;}"""
        p=subprocess.run([PHP,'-n','-r',code,str(PUBLIC),operation],input=body,capture_output=True,timeout=5)
        self.assertEqual(p.stderr,b'')
        return p.returncode,p.stdout

    def test_horizontal_reformatting_preserves_foreign_bytes_and_reinstalls_one_block(self):
        before=b'#!/bin/sh\n# external\r\nprintf "keep  spaces"'
        after=b'printf "\tkeep this"\n# no trailing LF'
        clean=before+b'\n'+after
        edited=(self.block.replace(b'\nif [',b'\n  if\t[').replace(b'    /jffs/',b'\t/jffs/')
                .replace(b'postconf "',b'postconf   "').replace(b'\nfi\n',b'\n\tfi \t\n'))
        for block in (self.block,edited):
            body=before+block+after
            self.assertEqual(self.remove(body),(0,clean))
            self.assertEqual(self.php_edit('remove',body),(0,clean))
            self.assertEqual(self.php_edit('install',body),(0,clean+self.block))

    def test_only_command_spacing_is_equivalent(self):
        edited=self.block.replace(b'    /jffs/',b'\t/jffs/')
        for body in [edited+edited,edited+self.block,edited.replace(b'\nfi',b'\necho foreign\nfi'),
                     edited.replace(b'\nfi',b'\n# preserve this\nfi'),edited.replace(b'\nfi',b'\n\nfi'),
                     edited.replace(b'"$1"',b'" $1"'),edited.replace(b'"$1"',b'$1'),
                     edited.replace(b'exit $?',b'exit 0'),edited.replace(b'/jffs/',b'/opt/'),
                     edited.replace(b'\n# END',b'\n # END'),edited.replace(b'# BEGIN',b'# BEGIN '),
                     edited.replace(b'\nfi\n',b'\nfi\r\n'),edited[:-1]]:
            with self.subTest(body=body):
                self.assertEqual(self.remove(body)[0],2)
                self.assertEqual(self.php_edit('remove',body)[0],2)
                self.assertEqual(self.php_edit('install',body)[0],2)

    def test_prefix_suffix_and_original_missing_newline_are_byte_exact(self):
        for before in [b'',b'#!/bin/sh\n',b'#!/bin/sh\nprintf x',b'#!/bin/sh\n\nprintf x\n',"#!/bin/sh\n# Чужая настройка\nprintf '\\t'\r\n".encode()]:
            for after in [b'',b'\n# new foreign edit\n',b'printf suffix',b'\n\n# suffix\n']:
                with self.subTest(before=before,after=after):
                    code,value=self.remove(before+self.block+after)
                    separator=b'\n' if before and after and not before.endswith(b'\n') and not after.startswith(b'\n') else b''
                    self.assertEqual(code,0);self.assertEqual(value,before+separator+after)

    def test_changed_duplicate_or_missing_block_is_never_accepted(self):
        for body in [b'#!/bin/sh\n',self.block.replace(b'postconf',b'CHANGED'),self.block+self.block,
                     self.block[:-1],self.block[1:],self.block+b'# NFQWS2 SMARTDNS MANAGED extra\n']:
            with self.subTest(body=body):self.assertNotEqual(self.remove(body)[0],0)


if __name__=='__main__':unittest.main()

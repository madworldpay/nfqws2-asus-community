"""Profile launch must not publish arguments read from a retired preset."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

import test_lab

HERE = Path(__file__).resolve().parent
PHP = os.environ.get('PHP_TEST_BINARY', '/usr/bin/php')
PROGRAM = r"""
require $argv[1].'/platform.php';
require $argv[1].'/import-config.php';
require $argv[1].'/share-resources.php';
require $argv[1].'/import-plan.php';
require $argv[2].'/openwrt/config.php';
require $argv[2].'/experimental/device-profiles/device-profiles-library.php';
$root=$argv[3];$case=$argv[5];
$lib=new NfqwsDeviceProfilesLibrary("$root/private","$root/engines","$root/config",(int)$argv[4],[]);
$id='saved-'.str_repeat('a',16);
$other='saved-'.str_repeat('b',16);
$file="$root/private/library/$id.json";
function put($path,$id,$marker) {
    $data=['id'=>$id,'schema_version'=>1,'config'=>['test'=>$marker],'files'=>[],'name'=>'fixture'];
    file_put_contents($path.'.incoming',json_encode($data));chmod($path.'.incoming',0600);
    rename($path.'.incoming',$path);
}
put($file,$id,0);put("$root/private/library/$other.json",$other,55);
if ($case==='stock') {$id='stock';$file="$root/private/library/stock.json";put($file,$id,0);}
$attempts=0;$seen=[];
$validate=function($configs)use($case,$id,$other,$file,&$attempts,&$seen) {
    $attempts++;$seen[]=$configs[$id]['test'];
    if ($case==='engine')throw new RuntimeException('invalid_profile_engine');
    if ($case==='busy')throw new RuntimeException('queue_conflict');
    if ($case==='loop'||$attempts===1) {
        if (in_array($case,['once','pending','loop','stock'],true))put($file,$id,$attempts);
        if ($case==='same')put($file,$id,0);
        if ($case==='missing')unlink($file);
        if ($case==='wrong')put($file,$other,123);
        if ($case==='corrupt')file_put_contents($file,'{');
        if ($case==='alias') {unlink($file);symlink(dirname($file)."/$other.json",$file);}
        if ($case==='unsafe')chmod($file,0666);
    }
    return [$configs[$id]['test'],$configs[$other]['test'],count($configs)];
};
try{$result=$lib->withLaunchSelection([$id,$other,$id],$case!=='pending',$validate);}
catch(Throwable $e){$result=$e instanceof JsonException?'invalid_json':$e->getMessage();}
echo json_encode([$attempts,$seen,$result]);
"""


class LaunchSelection(unittest.TestCase):
    def check(self, case):
        with tempfile.TemporaryDirectory() as td:
            for d in ['config','private','engines','private/library']:
                (Path(td) / d).mkdir(mode=0o700)
            r = subprocess.run([PHP, '-n', '-r', PROGRAM, str(test_lab.PUBLIC),
                                str(HERE.parents[1]), td, str(os.getuid()), case],
                               text=True, capture_output=True, timeout=6)
            self.assertEqual((r.returncode, r.stderr), (0, ''), r.stdout)
            return json.loads(r.stdout)

    def test_reads_unique_ids_once_per_plan(self):
        self.assertEqual(self.check('stable'), [1,[0],[0,55,2]])

    def test_replacement_during_dry_run_rechecks_every_selected_id(self):
        for case in ('once','stock','same'):
            with self.subTest(case=case):
                expected = 0 if case=='same' else 1
                self.assertEqual(self.check(case), [2,[0,expected],[expected,55,2]])

    def test_repeated_replacement_is_bounded(self):
        self.assertEqual(self.check('loop'), [3,[0,1,2],'source_changed'])

    def test_pending_apply_keeps_original_selection(self):
        self.assertEqual(self.check('pending'), [1,[0],'source_changed'])

    def test_never_substitute_on_invalid_input(self):
        for case in ('missing','alias','unsafe','wrong','corrupt'):
            with self.subTest(case=case):
                attempts, seen, error = self.check(case)
                self.assertEqual((attempts,seen),(1,[0]))
                self.assertIn(error, ['source_changed','strategy_unavailable','invalid_json','unsafe_panel_file'])

    def test_engine_and_queue_errors_are_not_retried(self):
        self.assertEqual(self.check('engine'),[1,[0],'invalid_profile_engine'])
        self.assertEqual(self.check('busy'),[1,[0],'queue_conflict'])

"""The ASUS installer must wait out a short health probe before any mutation."""
import fcntl
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time
import unittest
from test_dpi_normalize import PUBLIC, PHP


class ApplyContention(unittest.TestCase):
    def exercise(self, mode):
        php = r'''
require $argv[1].'/update-worker.php';
$s = new AsusUpdateStore($argv[2], (int)$argv[3]);
$r = str_repeat('a',64);
$j = $s->reserve($r,str_repeat('1',32),['revision'=>$r,'package_version'=>'fixture']);
$id = $j['id'];
$s->update($id,['state'=>'prepared','runtime_digest'=>str_repeat('c',64)]);
$s->claimApply($id,$r,str_repeat('2',32));
$w = new AsusUpdateWorker($s,null,null,['owner'=>(int)$argv[3]]);
echo $id, PHP_EOL;
fgets(STDIN);
try {
    if ($argv[4]==='duplicate') {
        $s->update($id,['state'=>'failed','code'=>'busy']);
        $saved=$w->apply($id);
        echo json_encode(['unchanged',$saved['state'],$saved['phase']],JSON_THROW_ON_ERROR);
        exit;
    }
    $method = new ReflectionMethod($w, 'acquireApplyLease');
    $f = $method->invoke($w, $id, $argv[4]==='held'?0.45:3.0);
    $answer = is_resource($f) ? 'held' : 'no_resource';
    if (is_resource($f)) fclose($f);
} catch (RuntimeException $e) { $answer=$e->getMessage(); }
$j=$s->readOperation($id);
echo json_encode([$answer,$j['state'],$j['phase']],JSON_THROW_ON_ERROR);
'''
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)/'state'
            root.mkdir(mode=0o700)
            with (root/'apply.lock').open('x+b') as handle:
                os.fchmod(handle.fileno(),0o600)
                fcntl.flock(handle,fcntl.LOCK_SH)
                with subprocess.Popen([PHP,'-n','-r',php,str(PUBLIC),str(root),str(os.getuid()),mode],
                                      stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True) as p:
                    ident=p.stdout.readline().strip()
                    if not (len(ident)==32 and all(x in '0123456789abcdef' for x in ident)):
                        p.kill()
                        self.fail((ident+p.communicate(timeout=3)[0])[:240])
                    op=root/'operations'/ident
                    p.stdin.write('go\n')
                    p.stdin.flush()
                    time.sleep(.16)
                    if mode=='cancel':
                        (op/'cancel.json').write_text('{"code":"timed_out"}')
                        (op/'cancel.json').chmod(0o600)
                    if mode=='release':
                        fcntl.flock(handle,fcntl.LOCK_UN)
                    if mode=='invalid':
                        (root/'apply.lock').chmod(0o666)
                    try:
                        out,err=p.communicate(timeout=4)
                    except subprocess.TimeoutExpired:
                        p.kill()
                        p.communicate()
                        raise
                    self.assertEqual(p.returncode,0,err)
                    self.assertFalse((op/'boundary.json').exists())
                    self.assertFalse((op/'quiesce.json').exists())
                    self.assertFalse((op/'work.lock').exists())
                    return json.loads(out)

    def test_duplicate_returns_previous_result(self):
        self.assertEqual(self.exercise('duplicate'), ['unchanged','failed','queued'])

    def test_short_shared_lock_released(self):
        self.assertEqual(self.exercise('release'), ['held','applying','queued'])

    def test_continuous_reader_stops_before_mutation(self):
        self.assertEqual(self.exercise('held'), ['busy','applying','queued'])

    def test_cancel_during_wait(self):
        self.assertEqual(self.exercise('cancel'), ['interrupted','applying','queued'])

    def test_changed_permissions_fail_closed(self):
        self.assertEqual(self.exercise('invalid'), ['invalid_state','applying','queued'])

import json
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC


class RefinementQueueTests(unittest.TestCase):
    def test_previous_full_batch_does_not_consume_a_new_batch(self):
        result = subprocess.run([PHP, '-n', '-r', r"""
            require $argv[1].'/strategy-synthesis.php';
            $sample=['targets'=>str_repeat('a',64),'context_sha256'=>str_repeat('b',64),
                'metrics'=>['tcp'=>['ok'=>1,'total'=>1]],'domains'=>[
                    'gateway.discord.gg'=>['http'=>true,'tls12'=>true,'tls13'=>true,'quic'=>false],
                    'media.discordapp.net'=>['http'=>true,'tls12'=>true,'tls13'=>true,'quic'=>true],
                ]];
            $parent=NfqwsStrategySynthesis::blank();
            $budget=['max_repeats'=>6,'synthesis_payloads'=>array_keys(NfqwsStrategySynthesis::packagedPayloads())];
            $queue=fn($excluded)=>array_map([NfqwsStrategySynthesis::class,'key'],
                NfqwsStrategySynthesis::refinementQueue($parent,[$sample,$sample],$budget,'discord',12,$excluded));
            $batches=[];$excluded=[];
            for($i=0;$i<4;$i++){
                $next=$queue($excluded);$batches[]=$next;
                foreach($next as $key)$excluded[$key]=true;
            }
            $prefix=substr($batches[0][0],0,16);
            echo json_encode(['batches'=>$batches,'prefix'=>$queue([$prefix=>true]),
                'deterministic'=>$queue(array_fill_keys($batches[0],true))],JSON_THROW_ON_ERROR);
        """, str(PUBLIC)], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        view = json.loads(result.stdout)
        first, second, third, exhausted = view['batches']
        self.assertEqual(len(first), 12)
        self.assertEqual(len(second), 12)
        self.assertTrue(third)
        self.assertEqual(len(set(first + second + third)), len(first + second + third))
        self.assertEqual(exhausted, [])
        self.assertEqual(view['prefix'], first)
        self.assertEqual(view['deterministic'], second)


if __name__ == '__main__':
    unittest.main()

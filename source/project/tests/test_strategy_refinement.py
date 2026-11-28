import json
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC


class RefinementTests(unittest.TestCase):
    def php(self, body):
        fixture = r"""
        function sample(array $changes=[],int $tcp=1):array {
            $domains=[];
            foreach(array_unique(array_merge(array_merge(...array_values(NfqwsStrategyPickerGoals::DOMAINS)),array_keys($changes))) as $host){
                $domains[]=['domain'=>$host]+($changes[$host]??[])+[
                    'http'=>'ok','tls12'=>'ok','tls13'=>'ok','quic'=>'unsupported'];
            }
            return NfqwsStrategyPickerScore::measure(['state'=>'completed',
                'coverage'=>['domains'=>count($domains),'tcp'=>1],
                'groups'=>[['group'=>2,'document'=>['results'=>['domain_inspection'=>$domains]]],
                    ['group'=>3,'document'=>['results'=>['tcp16'=>[['id'=>'control','status'=>$tcp?'ok':'failed']]]]]]]);
        }
        function parentRecipe():array {
            $recipe=NfqwsStrategySynthesis::blank();
            $recipe['http']=['method'=>'http_methodeol'];
            $recipe['tls']=['method'=>'fake','payload'=>'tls_google'];
            $recipe['overrides']=[
                ['protocol'=>'tls','domains'=>['www.youtube.com'],'component'=>['method'=>'multidisorder','pos'=>'1,midsld']],
                ['protocol'=>'tls','domains'=>['youtube.com'],'component'=>['method'=>'multisplit','pos'=>'1,midsld']],
                ['protocol'=>'http','domains'=>['discord.com'],'component'=>['method'=>'http_hostcase']],
            ];
            return $recipe;
        }
        """
        process = subprocess.run(
            [PHP, '-n', '-r', "require $argv[1].'/strategy-synthesis.php';" + fixture + body,
             str(PUBLIC)], capture_output=True, text=True,
        )
        self.assertEqual(process.returncode, 0, process.stderr + process.stdout)
        return json.loads(process.stdout)

    def test_rank_rejects_same_total_swap_and_accepts_stable_target_improvement(self):
        result = self.php(r"""
        $a=sample(['youtube.com'=>['tls12'=>'failed']]);$good=sample();
        $swap=sample(['www.youtube.com'=>['tls12'=>'failed']]);
        echo json_encode([
            NfqwsStrategySynthesis::refinementRank([$a,$a],[$swap,$swap],'youtube'),
            NfqwsStrategySynthesis::refinementRank([$a,$a],[$good,$good],'youtube'),
            NfqwsStrategySynthesis::refinementRank([$a,$a],[$good,$a],'youtube'),
        ]);""")
        self.assertEqual([rank['reason'] for rank in result], ['protocol_regression', 'improved', 'no_improvement'])
        self.assertEqual([rank['gain'] for rank in result], [0, 1, 0])

    def test_rank_preserves_historical_green_while_allowing_it_to_recover(self):
        result = self.php(r"""
        $before=sample(['discord.com'=>['tls12'=>'failed'],'www.youtube.com'=>['tls12'=>'failed']]);
        $old=sample(['www.youtube.com'=>['tls12'=>'failed']]);
        $onlyNew=sample(['discord.com'=>['tls12'=>'failed']]);$all=sample();
        $older=$old;$older['targets']=str_repeat('a',64);$older['context_sha256']=str_repeat('b',64);
        echo json_encode([
            NfqwsStrategySynthesis::refinementRank([$before,$before],[$onlyNew,$onlyNew],'all',[$old]),
            NfqwsStrategySynthesis::refinementRank([$before,$before],[$onlyNew,$onlyNew],'all',[$older,$older]),
            NfqwsStrategySynthesis::refinementRank([$before,$before],[$all,$all],'all',[$old]),
        ]);""")
        self.assertEqual([rank['reason'] for rank in result], ['protocol_regression', 'protocol_regression', 'improved'])
        self.assertEqual(result[2]['gain'], 2)

    def test_rank_requires_two_real_samples_and_matching_context_and_tcp_floor(self):
        result = self.php(r"""
        $before=sample(['www.youtube.com'=>['tls12'=>'failed']]);
        $good=sample();$changed=$good;$changed['context_sha256']=str_repeat('c',64);$badTcp=sample([],0);
        echo json_encode([
            NfqwsStrategySynthesis::refinementRank([$before,$before],[$good],'youtube'),
            NfqwsStrategySynthesis::refinementRank([$before,$before],[$good,$changed],'youtube'),
            NfqwsStrategySynthesis::refinementRank([$before,$before],[$badTcp,$badTcp],'youtube'),
        ]);""")
        self.assertEqual([rank['reason'] for rank in result],
                         ['incomparable_result', 'incomparable_result', 'protocol_regression'])

    def test_queue_preserves_axes_kit_and_known_descendant_rule_priority(self):
        result = self.php(r"""
        $parent=parentRecipe();$before=sample(['youtube.com'=>['tls12'=>'failed']]);
        $budget=['synthesis_payloads'=>['tls_google']];
        $queue=NfqwsStrategySynthesis::refinementQueue($parent,[$before,$before],$budget,'youtube',3);
        $compiled=[];foreach($queue as $recipe)$compiled[]=NfqwsStrategySynthesis::key($recipe);
        echo json_encode(['parent'=>$parent,'queue'=>$queue,'unique'=>count(array_unique($compiled)),
            'unavailable_parent'=>NfqwsStrategySynthesis::refinementQueue($parent,[$before,$before],[],'youtube',3)]);""")
        self.assertEqual(result['unique'], 3)
        self.assertEqual(result['unavailable_parent'], [])
        for child in result['queue']:
            original = dict(result['parent'])
            self.assertEqual(child['overrides'][1]['protocol'], 'tls')
            self.assertEqual(child['overrides'][1]['domains'], ['youtube.com'])
            self.assertNotEqual(child['overrides'][1]['component'], original['overrides'][1]['component'])
            self.assertEqual(child['overrides'][:1] + child['overrides'][2:], original.pop('overrides'))
            self.assertEqual({key: child[key] for key in original}, original)

    def test_queue_skips_unsafe_ancestor_and_single_or_unobserved_failures(self):
        result = self.php(r"""
        $a=sample(['youtube.com'=>['tls12'=>'failed']]);$b=sample();
        $leaf=sample(['www.youtube.com'=>['tls12'=>'failed']]);
        $recipe=NfqwsStrategySynthesis::blank();
        $both=sample(['www.youtube.com'=>['tls12'=>'failed'],'discord.com'=>['tls12'=>'failed'],
            'aaa.example.com'=>['tls12'=>'failed']]);
        echo json_encode([
            NfqwsStrategySynthesis::refinementQueue($recipe,[$a,$a],[],'youtube',3),
            NfqwsStrategySynthesis::refinementQueue($recipe,[$a,$b],[],'youtube',3),
            NfqwsStrategySynthesis::refinementQueue($recipe,[$leaf,$leaf],[],'youtube',1),
            NfqwsStrategySynthesis::refinementQueue($recipe,[$both,$both],[],'all',2),
        ]);""")
        self.assertEqual(result[:2], [[], []])
        self.assertEqual(result[2][0]['overrides'][0]['domains'], ['www.youtube.com'])
        self.assertEqual({item['overrides'][0]['domains'][0] for item in result[3]},
                         {'www.youtube.com', 'discord.com'})


if __name__ == '__main__':
    unittest.main()

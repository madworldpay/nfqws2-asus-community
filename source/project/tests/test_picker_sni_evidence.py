import unittest

import test_strategy_picker


class PickerSniEvidenceTests(unittest.TestCase):
    def test_only_native_positive_names_from_current_context_can_enter_queue(self):
        result = test_strategy_picker.PickerTests().php(r"""
        require $argv[1].'/strategy-synthesis-runtime.php';
        $runtime=new class {
            use NfqwsStrategySynthesisRuntime;
            public function evidence(array $native):array{
                return self::synthesisSniEvidence($native,['valid1.example','valid2.example','valid3.example']);
            }
            public function names(array $evidence,array $runs):array{
                return self::synthesisSniNames($evidence,$runs);
            }
        };
        $context=['fingerprint'=>'test'];
        $native=['type'=>'nfqws2_dpi_native','origin'=>'router','state'=>'completed','selected_tests'=>[2,3,4],
                 'detector_version'=>'pinned','context'=>['changed'=>false,'before'=>$context,'after'=>$context]];
        $rows=[['asn'=>'10','name'=>'valid2.example'],['asn'=>'10','name'=>'valid1.example'],
               ['asn'=>'23','name'=>'valid1.example'],['asn'=>'24','name'=>'valid3.example'],
               ['asn'=>'25','name'=>'unconfigured.example']];
        $group=fn(array $r)=>['group'=>4,'document'=>['results'=>['whitelist_sni'=>$r]]];
        $n=$native+['groups'=>[$group(['detected_as'=>5,'found_as'=>4,'matches'=>$rows])]];
        $e=$runtime->evidence($n);
        $digest=hash('sha256',json_encode($context,JSON_THROW_ON_ERROR));
        $row=['context_sha256'=>$digest];
        $counts=$native+['groups'=>[$group(['detected_as'=>3,'found_as'=>3])]];
        $other=array_replace($n,['context'=>['changed'=>true,'before'=>$context,'after'=>['fingerprint'=>'other']]]);
        $bad=$n;$bad['groups'][0]['document']['results']['whitelist_sni']['matches'][0]['name']='valid2.example:tcp_md5';
        echo json_encode([
            $runtime->names($e,[$row,$row]),$runtime->names($e,[$row,['context_sha256'=>str_repeat('0',64)]]),
            $runtime->evidence($counts),$runtime->evidence($other),$runtime->evidence($bad),
            count($e['matches']),strlen($e['native_sha256'])
        ]);""")
        self.assertEqual(result, [
            ['valid1.example', 'valid2.example', 'valid3.example'], [], [], [], [], 4, 64,
        ])

    def test_packaged_sni_helper_keeps_original_detector_and_rejects_changed_bytes(self):
        result = test_strategy_picker.PickerTests().php(r"""
        require $argv[1].'/dpi-install.php';
        $path=$argv[2].'/dpi-detector-arm64-sni';$root=$argv[2].'/detector';
        $elf="\x7fELF\x02\x01".str_repeat("\x00",12)."\xb7\x00".str_repeat("\x00",44);
        $main=$elf.'installed';$sni=$elf.'structured';
        file_put_contents($path,$sni);chmod($path,0755);
        $artifact=['size'=>strlen($main),'sha256'=>hash('sha256',$main),'elf_class'=>2,'elf_machine'=>183,
            'sni_analysis'=>['size'=>strlen($sni),'sha256'=>hash('sha256',$sni)]];
        $i=new AsusDpiInstaller($root,(int)$argv[3],$artifact,
            fn($a,$p)=>file_put_contents($p,$main),
            fn()=>['exit'=>0,'stdout'=>'dpi-detector 5.0.0-alpha.21'],null,$path);
        $notInstalled=$i->sniBinary();$i->install(str_repeat('c',32));
        $verified=$i->sniBinary()===$path&&$i->supportsSniMatches();$normal=$i->binary();
        file_put_contents($path,$main);
        $corrupt=$i->sniBinary()===null&&!$i->supportsSniMatches();
        echo json_encode([$notInstalled,$verified,$corrupt,$i->binary()===$normal&&$i->installed()['installed']]);""")
        self.assertEqual(result, [None, True, True, True])

    def test_timeout_can_only_drop_the_optional_group_after_mandatory_groups_finished(self):
        result = test_strategy_picker.PickerTests().php(r"""
        require $argv[1].'/strategy-synthesis-runtime.php';
        $runtime=new class {
            use NfqwsStrategySynthesisRuntime;
            public function accepts(array $record):bool {return self::synthesisSniWarmupTimeout($record);}
        };
        $context=['nfqws'=>'running'];
        $group=fn($g,$k)=>['group'=>$g,'document'=>['schema_version'=>1,'results'=>[$k=>[['verified'=>true]]]]];
        $record=['type'=>'nfqws2_dpi_native','origin'=>'router','state'=>'timed_out','selected_tests'=>[2,3,4],
            'context'=>['changed'=>false,'before'=>$context,'after'=>$context],
            'groups'=>[$group(2,'domain_inspection'),$group(3,'tcp16')]];
        $tests=[$record,array_replace($record,['selected_tests'=>[2,3]]),
            array_replace($record,['groups'=>[$group(2,'domain_inspection')]]),
            array_replace($record,['state'=>'cancelled']),
            array_replace($record,['context'=>['changed'=>true,'before'=>$context,'after'=>[]]]),
            array_replace($record,['groups'=>[$group(2,'domain_inspection'),$group(4,'whitelist_sni')]])];
        echo json_encode(array_map($runtime->accepts(...),$tests));""")
        self.assertEqual(result, [True, False, False, False, False, False])

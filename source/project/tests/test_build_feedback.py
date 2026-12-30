"""Router-side payload and the offline collector must agree for every topic."""
import importlib.util
import json
import re
import subprocess
import unittest
from pathlib import Path
from test_dpi_normalize import PUBLIC, PHP

SOURCE=PUBLIC.parents[2]
path=SOURCE/'support-relay/feedback/feedback.py'
spec=importlib.util.spec_from_file_location('build_votes',path)
votes=importlib.util.module_from_spec(spec)
spec.loader.exec_module(votes)


class BuildFeedbackTests(unittest.TestCase):
    def test_vote_is_bound_to_verified_build(self):
        php=r"""
require $argv[1].'/build-feedback.php';
$f=['platform'=>'asus-entware','model'=>'RT-AX86U','firmware'=>'3.0.0.4.390.1','build'=>160,
    'password'=>'test','ip'=>'192.0.2.1','secret'=>'test'];
$choice=['vote'=>'down','topic'=>'','comment'=>''];
$seed=str_repeat('f',32);
$run=fn($v,$facts)=>BuildFeedback::ballot($v,$facts,$seed);
$items=[];
foreach(json_decode($argv[2],true) as $topic){
    $items[]=$run(array_replace($choice,['topic'=>$topic]),$f);
}
$items[]=$run(['vote'=>'up','topic'=>'','comment'=>''],$f);
$items[]=$run(array_replace($choice,['comment'=>str_repeat('Я',500)]),array_replace($f,['build'=>161]));
foreach([['vote'=>'x'],['topic'=>'preset'],['comment'=>["invalid"]],['comment'=>"a\0b"],
          ['comment'=>str_repeat('и',501)],['topic'=>'mtproto','vote'=>'up']]as $invalid){
   try{$run(array_replace($choice,$invalid),$f);exit(18);}catch(RuntimeException $e){}
}
if(BuildFeedback::build('1.3.2-asus6+b160','asus-entware')!==160||
   BuildFeedback::build('1.6.2+b159-6','keenetic-entware')!==159)exit(21);
foreach(['','1.3.2-asus6+b160-2','1.3.2-asus6+b0160']as $v){
   try{BuildFeedback::build($v,'asus-entware');exit(42);}catch(RuntimeException $e){}
}
foreach(['up','down'] as $vote){
    $post=['installed'=>'1.3.2-asus6+b160','cmd'=>'buildfeedbacksend','build'=>'161','csrf_token'=>'lab',
        'topic'=>'','vote'=>$vote,'comment'=>''];
    try{handleBuildFeedback($post['installed'],$post,new AsusSupportMail());exit(52);}
    catch(RuntimeException $e){if($e->getMessage()!=='version_changed')throw $e;}
}
echo json_encode($items,JSON_THROW_ON_ERROR);
"""
        frontend=PUBLIC.parent/'src/components/BuildFeedback.tsx'
        ids=re.search(r'const topics = \[(.+?)\] as const;',frontend.read_text(),re.S)[1]
        topics=re.findall(r"'([a-z_]*)'",ids)
        self.assertEqual(set(topics),votes.TOPICS)
        for lang in ['ru','en']:
            strings=json.loads((PUBLIC.parent/'src/translations'/f'{lang}.json').read_text())['build_feedback']
            for topic in topics:
                self.assertTrue(strings['topic_'+(topic or 'none')])
        run=subprocess.run([PHP,'-n','-r',php,str(PUBLIC),json.dumps(topics)],text=True,capture_output=True,timeout=12)
        self.assertEqual(run.returncode,0,run.stdout[-160:]+run.stderr[-160:])
        reports=json.loads(run.stdout)
        self.assertEqual(len(reports),len(topics)+2)
        for item in reports:
            self.assertEqual(set(item),votes.FIELDS)
            self.assertEqual(votes.parse(json.dumps(item).encode()),item)
        self.assertEqual(len({report['key'] for report in reports[:-1]}),1)
        self.assertNotEqual(reports[0]['key'],reports[-1]['key'])

    def test_transport_is_separate_from_report_email(self):
        mail=(PUBLIC/'support-mail.php').read_text()
        header=re.search(r'X-[A-Z0-9-]+-Submission-ID',mail)[0]
        self.assertEqual('HTTP_'+header.upper().replace('-','_'),votes.HEADER)
        self.assertTrue(votes.PATH.endswith('/v1/feedback'))
        self.assertIn(votes.PATH.removesuffix('feedback')+'reports',mail)
        self.assertIn("'vote_saved'",mail)
        self.assertIn("'vote_saved'",path.read_text())
        self.assertIn('verify_peer_name',mail)
        self.assertIn('follow_location',mail)
        self.assertNotIn('sendFeedback', (PUBLIC/'index.php').read_text())
        self.assertIn('nfqwsInstalledVersion()!==$version',(PUBLIC/'build-feedback.php').read_text())


if __name__=='__main__':
    unittest.main()

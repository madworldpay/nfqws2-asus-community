"""A title next to Export identifies the running strategy, never a preview."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

from test_dpi_normalize import PHP, PUBLIC, ROOT
from test_import_torrent_sites import fixture, CURRENT
import test_profile_catalog as catalog_tests


SETUP = r"""
require $argv[1].'/import-api.php';
$v=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
$r=$argv[2];$u=(int)$argv[3];$config=$r.'/resources/nfqws2.conf';
$workers=[42=>'123',43=>'987'];
$deps=['strategy_workers'=>function()use(&$workers){return $workers;},
       'resources'=>new AsusShareResources($r.'/resources',$u,$v['manifest'])];
$dns=new AsusSmartDnsStore($r.'/dns',$u);
$tx=new AsusImportTransaction(new AsusImportStore($r.'/journal',$u),$dns,$r.'/resources',$config,$u,$deps);
$net=0;
$catalog=new AsusProfileCatalogTransport($v['key'],function()use(&$net){$net++;throw new RuntimeException('network disabled');},
    $r.'/catalog',$u,fn()=>1000,129,'/unused',$r.'/package');
$api=new AsusImportApi($tx,fn()=>null,$dns,$catalog);
$method=new ReflectionMethod(AsusImportApi::class,'packagedStrategy');
$lookup=fn($docs,$sel)=>$method->invoke($api,$docs,$sel)['title']??null;
$out=[];
"""


class ActiveStrategyTitleTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        catalog_tests.ProfileCatalogTests.setUpClass()

    @classmethod
    def tearDownClass(cls):
        catalog_tests.ProfileCatalogTests.tearDownClass()

    def invoke(self, body, *, presets=False, wrong_hash=False):
        raw, selected, _, _, _ = fixture()
        tests = catalog_tests.ProfileCatalogTests()
        catalog = tests.manifest()
        catalog['profiles'][0].update(title='Тест • Подписанный профиль', size=len(raw.encode()),
                                      sha256='0'*64 if wrong_hash else hashlib.sha256(raw.encode()).hexdigest())
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            public = PUBLIC
            if presets:
                public = root/'webui/web/public'
                public.mkdir(parents=True)
                (root/'support').symlink_to(ROOT/'support', target_is_directory=True)
                for path in PUBLIC.glob('*.php'):
                    shutil.copy(path, public/path.name)
                pack = public/'zapret2-pack'
                shutil.copytree(PUBLIC/'zapret2-pack', pack)
                shutil.copy(ROOT/'webui/zemidala-offline.json', pack/'zemidala-offline.json')
            (root/'package').mkdir()
            (root/'package/catalog.json').write_text(tests.signed(catalog))
            share = root/'resources'
            share.mkdir()
            for kind in ['lua','blobs','lists']:
                (share/kind).mkdir()
            (share/'nfqws2.conf').write_text(CURRENT)
            manifest = {}
            for name in ['zapret-lib.lua','zapret-antidpi.lua']:
                data = ('-- fixture packaged ' + name + '\n').encode()
                (share/'lua'/name).write_bytes(data)
                manifest['lua/'+name] = dict(bytes=len(data), sha256=hashlib.sha256(data).hexdigest())
            shutil.copyfile(ROOT/'asus/blobs/files/tls_clienthello.bin', share/'blobs/tls_clienthello.bin')
            value = dict(document=raw,selection=selected,manifest=manifest,key=tests.public)
            code = SETUP + body + "echo json_encode([$net,$out],JSON_THROW_ON_ERROR);"
            p = subprocess.run([PHP,'-n','-r',code,str(public),str(root),str(os.getuid())],
                               input=json.dumps(value),capture_output=True,text=True,timeout=60)
            self.assertEqual(p.returncode,0,p.stdout+p.stderr)
            self.assertEqual(p.stderr,'')
            hits, result = json.loads(p.stdout)
            self.assertEqual(hits,0)
            return result

    def test_title_waits_for_all_old_processes_and_exact_config(self):
        actual = self.invoke(r"""
$post=['cmd'=>'importprepare','csrf_token'=>'fixture','documents'=>json_encode([$v['document']]),
       'selection'=>json_encode($v['selection'])];
$key=str_repeat('f',64);
$preview=$api->handle($post,$key,1000);
$out[]=$preview['ready']; $out[]=$tx->strategyTitle();
$post['cmd']='importapply';$post['proof']=$preview['proof'];$post['request_id']=str_repeat('a',32);
$out[]=$api->handle($post,$key,1000)['state'];$out[]=$tx->strategyTitle();
$workers=[42=>'124',43=>'987'];$out[]=$tx->strategyTitle();
$workers=[42=>'124'];$out[]=$tx->strategyTitle();
$workers=null;$out[]=$tx->strategyTitle();
$workers=[];$out[]=$tx->strategyTitle();
file_put_contents($config,"# operator edit\n",FILE_APPEND);$out[]=$tx->strategyTitle();
""")
        title = 'Тест • Подписанный профиль'
        self.assertEqual(actual,[True,None,'committed',None,None,title,None,title,None])

    def test_running_catalog_reference_and_legacy_title(self):
        actual = self.invoke(r"""
$post=['cmd'=>'importprepare','csrf_token'=>'fixture','documents'=>json_encode([$v['document']]),
       'selection'=>json_encode($v['selection'])];
$key=str_repeat('f',64);$preview=$api->handle($post,$key,1000);
$post['cmd']='importapply';$post['proof']=$preview['proof'];$post['request_id']=str_repeat('c',32);
$api->handle($post,$key,1000);$workers=[42=>'789'];
$out[]=$tx->activeStrategy();
$store=new AsusImportStore($r.'/journal',$u);$state=$store->state();
unset($state['current']['strategy_ref']);$store->save($state);$out[]=$tx->activeStrategy();
file_put_contents($config,"# changed\n",FILE_APPEND);$out[]=$tx->activeStrategy();
""")
        title = 'Тест • Подписанный профиль'
        self.assertEqual(actual[0]['title'], title)
        self.assertEqual(actual[0]['ref']['source'], 'package')
        self.assertEqual(actual[0]['ref']['id'], catalog_tests.ProfileCatalogTests().manifest()['profiles'][0]['id'])
        self.assertEqual(actual[1:], [{'title': title}, None])

    def test_unmatched_and_partial_documents_get_no_name(self):
        self.assertEqual(self.invoke("""
$d=[$v['document']];$s=$v['selection'];
$out[]=$lookup($d,$s);
$out[]=$lookup([$d[0].' '],$s);
$partial=$s;$partial['shared']=[];$out[]=$lookup($d,$partial);
$s['blocks'][0]['value'].=' --debug=0';$out[]=$lookup($d,$s);
"""), ['Тест • Подписанный профиль',None,None,None])
        self.assertEqual(self.invoke("$out[]=$lookup([$v['document']],$v['selection']);",wrong_hash=True),[None])

    def test_all_selectable_offline_presets_match_both_documents(self):
        result = self.invoke(r"""
require_once $argv[1].'/zapret2-pack.php';
$rows=fn($map)=>array_map(fn($k)=>['key'=>$k,'value'=>$map[$k]],array_keys($map));
$blocks=array_flip(AsusImportConfig::BLOCKS);
$count=0;$bad=[];$vendors=[];$changed=false;
foreach(AsusZapret2Pack::catalog()['entries'] as $entry) {
    if($entry['group']!=='presets'||!empty($entry['resident'])||!empty($entry['unavailable']))continue;
    $d=AsusZapret2Pack::documents($entry['id'],$catalog);
    $parsed=$tx->inspect($d);$values=$parsed['values'];
    $s=['blocks'=>$rows(array_intersect_key($values,$blocks)),'shared'=>$rows(array_diff_key($values,$blocks)),
        'ports'=>$rows($parsed['ports']),'files'=>array_map(fn($f)=>['id'=>$f['id']],$parsed['resources'])];
    $count++;$vendors[$entry['collection']??'default']=true;
    if($method->invoke($api,$d,$s)!==['title'=>$entry['title'],'ref'=>['source'=>'library','id'=>$entry['id']]])$bad[]=$entry['id'];
    if(!$changed && !empty($s['files'])){
        $changed=true;
        $edit=$s;$edit['files'][0]['text']='local change';
        if($lookup($d,$edit)!==null)$bad[]='edited';
        array_pop($s['files']);if($lookup($d,$s)!==null)$bad[]='missing';
    }
}
$out=[$count,$bad,array_keys($vendors),$changed];
""",presets=True)
        count, bad, vendors, changed = result
        self.assertGreater(count,0)
        self.assertIn('zemidala',vendors)
        self.assertTrue(changed)
        self.assertEqual(bad,[],f'{len(bad)} wrong names out of {count}, first cases {bad[:4]}')


if __name__ == '__main__':
    unittest.main()

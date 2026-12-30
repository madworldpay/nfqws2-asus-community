"""Old and new native/saved formats. Only closed projections may cross the sharing boundary."""
import json,subprocess,unittest
from test_dpi_normalize import PHP,PUBLIC,ROOT
from test_dpi_saved_projector import SAMPLE_RU,SAMPLE_EN
PHP_CODE=r"""
require $argv[1].'/dpi-analysis.php';require $argv[1].'/dpi-normalize.php';
require $argv[1].'/dpi-saved-projector.php';require $argv[1].'/strategy-picker-core.php';
$raw=stream_get_contents(STDIN);$id=(int)$argv[3];
try{
  if($argv[2]==='text')$out=AsusDpiSavedProjector::project($raw,hash('sha256',$raw));
  elseif($argv[2]==='score')$out=NfqwsStrategyPickerScore::measure(json_decode($raw,true));
  elseif($argv[2]==='fixed')$out=AsusDpiNormalizer::group($raw,$id,AsusDpiCatalog::load());
  else{
   $g=AsusDpiNative::group($raw,$id);
   $ctx=['nfqws'=>'running','ark'=>'absent','tun_observed'=>false];
   $doc=AsusDpiNative::document(['started_at'=>1760000000,'finished_at'=>1760000001,'state'=>'completed','tests'=>[$id]],[$g],['before'=>$ctx,'after'=>$ctx,'changed'=>false],[],[],[]);
   $native=json_decode($doc,true);
   $out=$argv[2]==='native'?$native:json_decode(AsusDpiAnalysis::report($native),true);
  }
  echo json_encode($out,JSON_THROW_ON_ERROR);
}catch(Throwable $e){echo json_encode(['error'=>$e->getMessage()]);}
"""
class Dpi22Formats(unittest.TestCase):
 def call(self,kind,data,group=0):
  p=subprocess.run([PHP,'-n','-r',PHP_CODE,str(PUBLIC),kind,str(group)],input=data if isinstance(data,str) else json.dumps(data),capture_output=True,text=True,timeout=10)
  self.assertEqual((p.returncode,p.stderr),(0,''),p.stdout+p.stderr);return json.loads(p.stdout)
 def fixture(self,group,tag='22'):
  v=json.loads((ROOT/f'tests/fixtures/dpi/group{group}.json').read_text())['raw']
  v['version']='5.0.0-alpha.'+tag
  if tag=='22':
   v['domain_preset']='default';r=v['results']
   if group==0:r.update(ggc={'client_ip':'192.0.2.4','org':'PRIVATE_CANARY','placement':'local'},ggc_control={'host':'PRIVATE_CANARY','placement':'global'},ggc_ip_mismatch=True)
   if group==1:r['dns_availability']['no_ca_bundle']=1
   if group==2:r['domain_inspection'][0].update(cert_detail='PRIVATE_CANARY')
  return v
 def test_legacy_and_new_json_seven_groups(self):
  for tag in ('21','22'):
   for g in range(7):
    with self.subTest(version=tag,group=g):
     source=self.fixture(g,tag)
     native=self.call('native',source,g)
     self.assertEqual(native['detector_version'],'v'+source['version'])
     self.assertEqual(native['groups'][0]['document']['results'],source['results'])
     safe=self.call('analysis',source,g)
     self.assertEqual(safe['detector_version'],'v'+source['version'])
     self.assertEqual(safe['groups'][0]['group'],g)
     self.assertNotIn('PRIVATE_CANARY',json.dumps(safe));self.assertNotIn('192.0.2.4',json.dumps(safe))
     fixed=self.call('fixed',source,g)
     self.assertEqual(fixed['group'],g)
     self.assertNotIn('PRIVATE_CANARY',json.dumps(fixed))
 def test_unrelated_results_and_incomplete_mappings_still_rejected(self):
  for g,key,value in [(0,'ggc_speed',{}),(0,'extra',{}),(0,'ggc',None),(0,'ggc_ip_mismatch','yes'),(0,'ggc_control',[]),(2,'ggc',{}),(0,'domain_inspection',[])]:
   source=self.fixture(g);source['results'][key]=value
   for mode in ('native','fixed'):self.assertEqual(self.call(mode,source,g),{'error':'invalid_dpi'})
  source=self.fixture(0);del source['results']['network_info']
  self.assertEqual(self.call('native',source),{'error':'invalid_dpi'})
  self.assertEqual(self.call('native',{'schema_version':1,'results':{}},8),{'error':'invalid_dpi'})
 def test_txt_version_and_fingerprint_tenths(self):
  for text,lang in [(SAMPLE_EN,'en'),(SAMPLE_RU,'ru')]:
   for tag in ('21','22'):
    raw=text.replace('alpha.21','alpha.'+tag)
    if tag=='22':raw=raw.replace('5/10','5/10 0.3s')
    report=self.call('text',raw)
    self.assertEqual(report['detector_version'],'v5.0.0-alpha.'+tag)
    self.assertEqual(report['language'],lang)
    self.assertEqual([x['group'] for x in report['groups']],list(range(7)))
    self.assertEqual(report['groups'][-1]['rows'][1]['metrics'].get('elapsed_ms'),300 if tag=='22' else None)
    self.assertNotIn('PRIVATE_CANARY',json.dumps(report))
   self.assertEqual(self.call('text',text.split('\n',1)[1])['detector_version'],'unknown')
  raw='│ Fingerprint │ example.com │ Detail │\n│ RUSTLS │ 1/1 0.3s │ PRIVATE_CANARY │\n'
  self.assertEqual(self.call('text',raw.replace('Detail','Детали'))['language'],'ru')
  self.assertEqual(self.call('text',raw)['groups'][0]['rows'][0]['metrics'],{'answered':1,'attempts':1,'elapsed_ms':300})
  for v in ['2/1 0.3s','1/1 0.3s PRIVATE_CANARY','1/1 .s','1/1 0.33s']:
   self.assertEqual(self.call('text',raw.replace('1/1 0.3s',v)),{'error':'unsupported_report'})
 def test_labels(self):
  source=SAMPLE_EN.replace('alpha.21','alpha.22').replace('OK │ TLS RST │ TIMEOUT │ DROP','— │ RU CA │ NO IPV6 │ TIMEOUT')
  r=self.call('text',source)['groups'][2]['rows'][0]['values']
  self.assertEqual([r[k]['status'] for k in ('http','tls12','tls13','quic')],['unknown','ru_ca','no_ipv6','timeout'])
 def test_ggc_is_not_an_extra_vote_in_comparison(self):
  row=dict(domain='youtube.com',http='ok',tls12='ok',tls13='ok',quic='quic_ok')
  rows=[row];mapped=dict(row,domain='r1.fra16s48.googlevideo.com')
  native={'detector_version':'v5.0.0-alpha.22','state':'completed','settings':{'targets':{'domains':['youtube.com']}},'coverage':{'domains':1,'tcp':1},'groups':[{'group':2,'document':{'results':{'domain_inspection':rows}}},{'group':3,'document':{'results':{'tcp16':[{'id':'TEST','status':'ok'}]}}}]}
  before=self.call('score',native)
  self.assertEqual(before['metrics']['tls13']['total'],1)
  rows.append(mapped);self.assertEqual(self.call('score',native),before)
  for extra in [dict(row,domain='unrelated.test'),row]:
   rows[-1]=extra;self.assertEqual(self.call('score',native),{'error':'incomparable_result'})
  rows[-1]=mapped
  native['settings']['targets']['domains']=['youtube.com',mapped['domain']];native['coverage']['domains']=2
  self.assertEqual(self.call('score',native)['metrics']['tls13']['total'],2)
  native['settings']['targets']['domains']=['youtube.com'];native['coverage']['domains']=1
  native['detector_version']='v5.0.0-alpha.21'
  self.assertEqual(self.call('score',native),{'error':'incomparable_result'})
 def test_explicit_domain_coverage(self):
  raw=self.fixture(2)
  rows=raw['results']['domain_inspection']
  targets=json.loads((ROOT/'support/dpi-catalog.json').read_text())['profile']['domains']
  rows[:]=[dict(rows[0],domain=d) for d in targets]
  mapped=dict(rows[0],domain='r1.fra16s48.googlevideo.com')
  rows.append(mapped)
  self.assertEqual([x['target'] for x in self.call('fixed',raw,2)['rows']],targets)
  self.assertEqual(len(self.call('native',raw,2)['groups'][0]['document']['results']['domain_inspection']),len(targets)+1)
  rows.pop(0)
  self.assertEqual(self.call('fixed',raw,2),{'error':'invalid_dpi'})
  native={'detector_version':'v5.0.0-alpha.22','state':'completed','settings':{'targets':{'domains':targets}},'coverage':{'domains':len(targets),'tcp':1},'groups':[{'group':2,'document':raw},{'group':3,'document':{'results':{'tcp16':[{'id':'TEST','status':'ok'}]}}}]}
  self.assertEqual(self.call('score',native),{'error':'incomparable_result'})
 def test_picker_clean_domain_matches_detector(self):
  from urllib.parse import urlsplit
  defaults=json.loads((ROOT/'support/dpi-native-defaults.json').read_text())
  targets=[x.strip() for x in defaults['files']['domains.txt'].splitlines() if x.strip() and not x.strip().startswith('#')]
  targets+=['www.youtube.com','https://Example.Test.:8443/a?b=c','[2001:db8::1]:80','192.0.2.1:443']
  rows=[dict(domain=urlsplit(x if '://' in x else '//'+x).hostname.strip('.'),http='ok',tls12='ok',tls13='ok',quic='quic_ok') for x in targets]
  native={'detector_version':'v5.0.0-alpha.22','state':'completed','settings':{'targets':{'domains':targets}},'coverage':{'domains':len(targets),'tcp':1},'groups':[{'group':2,'document':{'results':{'domain_inspection':rows}}},{'group':3,'document':{'results':{'tcp16':[{'id':'TEST','status':'ok'}]}}}]}
  before=self.call('score',native)
  self.assertNotIn('error',before)
  self.assertEqual(before['metrics']['tls13']['total'],len(targets))
  rows.append(dict(rows[0],domain='r1.fra16s48.googlevideo.com'))
  self.assertEqual(self.call('score',native),before)

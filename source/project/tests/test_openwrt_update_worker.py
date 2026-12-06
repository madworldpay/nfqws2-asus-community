"""Production native worker with real OPKG transactions and isolated service boundaries."""
import json,os,shlex,subprocess,tempfile,unittest,uuid
from pathlib import Path
from test_openwrt_update_package import ROOT,builder,CACHE,APK_TOOL
CONTAINER=os.environ.get('NFQWS_TEST_DOCKER')
@unittest.skipUnless(CONTAINER and CACHE,'Requires isolated24 native PHP and official IPK tool')
class NativeUpdateWorker(unittest.TestCase):
 def sh(self,code,input=None,check=True):
  p=subprocess.run(['docker','exec','-i',CONTAINER,'sh','-c',code],input=input,text=True,capture_output=True,timeout=40)
  if check:self.assertEqual(p.returncode,0,p.stdout+p.stderr)
  return p.stdout
 def run_case(self,case,mode='running',staged=None,apk_minimum=None):
  self.assertTrue((ROOT/'webui/web/public/openwrt-update-worker.php').exists(),'production native apply worker missing')
  fmt='apk'if'25'in CONTAINER else'ipk';series='25.12'if fmt=='apk'else'24.10';v=lambda n:('1.3.3-' if staged and n==72 else '1.3.2-')+('r'if fmt=='apk'else'')+str(n)
  self.assertTrue(CONTAINER.startswith('nfqws-openwrt'));self.assertNotEqual(json.loads(subprocess.check_output(['docker','inspect',CONTAINER]))[0]['HostConfig']['NetworkMode'],'host')
  self.assertNotIn('nfqws2-native - ',self.sh('opkg list-installed'))if fmt=='ipk'else self.assertEqual(json.loads(self.sh('apk query --installed --format json --fields name nfqws2-native')),[]);self.sh('test ! -e /usr/share/nfqws2/platform.json')
  base='/tmp/native-apply-'+uuid.uuid4().hex;self.addCleanup(lambda:self.sh(('opkg remove'if fmt=='ipk'else'apk del --network=no')+' nfqws2-native >/dev/null 2>&1; if [ -f /usr/share/nfqws2/worker-fixture ]; then case "$(cat /usr/share/nfqws2/worker-fixture)" in 71|72) rm -f /usr/share/nfqws2/worker-fixture /usr/share/nfqws2/platform.json;; esac; fi; rm -rf '+base,check=False))
  self.sh('umask 077; mkdir -p '+base+'/source/app '+base+'/source/resources '+base+'/system/etc/nfqws2; printf %s latest-settings > '+base+'/system/etc/nfqws2/nfqws2.conf; cp '+shlex.quote(str(ROOT/'webui/web/public'))+'/*.php '+base+'/source/app/; chmod 644 '+base+'/source/app/*.php')
  self.sh('printf %s '+shlex.quote('{"schema_version":1,"platform":"openwrt"}')+' > '+base+'/source/app/platform-profile.json; printf %s '+case+' > '+base+'/case')
  intent={'mode':mode,'enabled':mode!='stopped','web_enabled':True,'web_running':True};self.sh('cat > '+base+'/intent.json',json.dumps(intent))
  self.sh('cp '+shlex.quote(str(ROOT/'updates/openwrt-package-manifest.schema.json'))+' '+base+'/source/resources/openwrt-package-manifest.schema.json')
  worker='''<?php
require __DIR__.'/app/openwrt-update-worker.php';$s=new AsusUpdateStore(dirname(__DIR__,3));$id=basename(dirname(__DIR__));$base=dirname(__DIR__,4);$mode=$argv[count($argv)-2];
// APK_PRECOMMIT_FIXTURE
if(str_starts_with($mode,'hook-')){try{$active=(new NfqwsOpenWrtUpdateHook($s,['root'=>$base.'/system','journal'=>$base.'/pkgstate/state']))->run(substr($mode,5));exit($mode==='hook-postinstall'&&!$active?10:0);}catch(Throwable $e){file_put_contents($base.'/hook-error',$e->getMessage());$s->writeFile('operations/'.$id.'/preflight-error.json',json_encode(['code'=>AsusUpdatePrepare::code($e)]));exit(1);}}
class WorkerFixtureSource implements AsusUpdateSource{public function __construct(public string $p){}public function manifest():array{return ['json'=>file_get_contents($this->p.'/manifest.json'),'signature'=>file_get_contents($this->p.'/manifest.sig')];}public function download(array $p,string $destination):void{copy($this->p.'/update.ipk',$destination);chmod($destination,0600);}}
$env=['platform'=>'openwrt','series'=>'24.10','arch'=>'x86_64','format'=>'ipk','installed'=>'1.3.2-71','build'=>71,'root'=>$base.'/system','resources'=>__DIR__.'/resources','ram_free'=>1000000000,'overlay_free'=>1000000000];$prepare=new NfqwsOpenWrtUpdatePrepare($s,new WorkerFixtureSource($base),$env,file_get_contents(__DIR__.'/resources/update-release-key.pem'));
$services=['root'=>$base.'/system','journal'=>$base.'/pkgstate/state','intent'=>fn()=>json_decode(file_get_contents($base.'/intent.json'),true),'restore'=>function($intent)use($base){file_put_contents($base.'/restored',json_encode($intent));return $intent['mode'];},'dns_resume'=>function()use($base){file_put_contents($base.'/dns-resumed','resumed');return ['state'=>'confirmed'];},'web_health'=>fn()=>true];
echo json_encode((new NfqwsOpenWrtUpdateWorker($s,$prepare,$services))->apply($id));
'''
  if fmt=='apk':
   # Use the shipped hook branch with the disposable store instead of bypassing its manager check.
   entry=(ROOT/'openwrt/update/worker.php').read_text()
   branch="    if($mode==='hook-apk-precommit'){"
   start=entry.index(branch)
   end=entry.index('\n    $active=',start)
   precommit="require_once __DIR__.'/app/openwrt-package-quiesce.php';require_once __DIR__.'/app/openwrt-apk-command.php';\n$store=$s;\n"+entry[start:end]
   worker=worker.replace('// APK_PRECOMMIT_FIXTURE',precommit)
   worker=worker.replace("'series'=>'24.10'","'series'=>'25.12'").replace("'format'=>'ipk'","'format'=>'apk'").replace('1.3.2-71','1.3.2-r71').replace('update.ipk','update.apk')
  if staged:worker=worker.replace('new WorkerFixtureSource($base)','null')
  self.sh('cat > '+base+'/source/worker.php',worker)
  if case.startswith('partial-backup'):
   source=(ROOT/'webui/web/public/openwrt-update-snapshot.php').read_text()
   needle='if(!copy($root.'
   self.assertIn(needle,source)
   injected="throw new RuntimeException('insufficient_space');"
   if case=='partial-backup-drift':injected="file_put_contents(rtrim($root,'/').'/etc/nfqws2/nfqws2.conf','changed-during-copy');"+injected
   if case=='partial-backup-tampered-identity':injected="file_put_contents(dirname($destination).'/quiesced-settings.json','{\"files\":[],\"bytes\":\"0\"}');"+injected
   source=source.replace(needle,injected+needle,1)
   self.sh('cat > '+base+'/source/app/openwrt-update-snapshot.php',source)

  with tempfile.TemporaryDirectory()as td:
   root=Path(td);out=root/'out';out.mkdir();key=root/'key.pem';pub=root/'pub.pem'
   subprocess.run(['openssl','genpkey','-algorithm','RSA','-pkeyopt','rsa_keygen_bits:3072','-out',str(key)],check=True,capture_output=True);key.chmod(0o600);subprocess.run(['openssl','pkey','-in',str(key),'-pubout','-out',str(pub)],check=True,capture_output=True)
   for src,dest in [(key,'private.pem'),(pub,'public.pem')]:subprocess.run(['docker','cp',str(src),CONTAINER+':'+base+'/'+dest],check=True,capture_output=True)
   self.sh('chmod 600 '+base+'/private.pem '+base+'/public.pem')
   tool=builder.pinned_asset(builder.ASSETS['ipkg_build'],CACHE,True)if fmt=='ipk'else None
   library=(ROOT/'openwrt/package-lifecycle.sh').read_text().split('case "$NFQWS_PKG_ACTION" in')[0]
   hook='#!/bin/sh\numask 077\nNFQWS_PKG_FORMAT='+fmt+'\n'+library+'\nnfqws_package_updates_dir='+base+'/store\nnfqws_package_state_dir='+base+'/pkgstate\n'
   pre=hook+'\nnfqws_package_service_state() { printf "enabled='+('1'if mode!='stopped'else'0')+'\\nrunning='+('1'if mode!='stopped'else'0')+'\\nweb_present=1\\nweb_enabled=1\\nweb_running=1\\n"; }\nnfqws_package_service_owner() { return 0; }\nnfqws_package_dns_control() { return 0; }\nnfqws_package_service() { return 0; }\nnfqws_package_snapshot && nfqws_package_stop_services_internal upgrade || exit 1\n'
   if case in ['before-copy-without-state','before-copy-settings-drift']:
    pre=pre.replace('nfqws_package_snapshot && nfqws_package_stop_services_internal upgrade || exit 1', 'nfqws_package_snapshot && nfqws_package_native_update verify || exit 1\nmkdir -p '+base+'/store/operations/\"$NFQWS_FIXTURE_ID\"/backup\nexit 1')
    # Resolve the active operation only from the fixture's protected ticket.
    pre=pre.replace('mkdir -p '+base+'/store/operations/\"$NFQWS_FIXTURE_ID\"/backup', 'NFQWS_FIXTURE_ID=$(jsonfilter -i '+base+'/store/native-transaction.json -e @.id)\nmkdir -p '+base+'/store/operations/\"$NFQWS_FIXTURE_ID\"/backup')
    if case=='before-copy-settings-drift':pre=pre.replace('\nexit 1','\nprintf %s changed-by-hook > '+base+'/system/etc/nfqws2/nfqws2.conf\nexit 1')
   if case=='before-write-settings':pre+='printf %s changed-by-hook > '+base+'/system/etc/nfqws2/nfqws2.conf\n'
   if case in ['before-write','before-write-settings']:pre+='exit 1\n'
   post=hook+'\nnfqws_package_native_update postinstall || exit 1\n'
   if case=='after-write':post+='exit 1\n'
   if case=='settings-changed':post+='printf %s changed-by-hook > '+base+'/system/etc/nfqws2/nfqws2.conf\n'
   for version in [71,72]:
    stage=root/str(version);profile=builder.native_metadata(series,'x86_64',version);profile={k:profile[k]for k in ['series','arch','engine','format','version','application_build']}|{'platform':'openwrt'}
    profile['version']=v(version)
    profile['application_build']=71 if case=='stale-build'else version
    files={'usr/share/nfqws2/platform.json':(json.dumps(profile).encode(),0o644),'usr/share/nfqws2/worker-fixture':(str(version).encode(),0o644)}
    if fmt=='ipk':
     files['CONTROL/control']=(f'Package: nfqws2-native\nVersion: {v(version)}\nArchitecture: x86_64\nDescription: Inert native worker fixture\n'.encode(),0o644)
     if version==72:files|={'CONTROL/preinst':(pre.encode(),0o755),'CONTROL/postinst':(post.encode(),0o755)}
     builder.write_files(stage,files);subprocess.run(['fakeroot','sh',str(tool),str(stage),str(out)],check=True,capture_output=True);pkg=next(out.glob('*-'+str(version)+'_*.ipk'))
    else:
     self.assertTrue(APK_TOOL,'Requires official native APK SDK')
     files['usr/lib/nfqws2/update/quiesce.sh']=(pre.encode(),0o755)
     names=['/'+name for name in files]+['/lib/apk/packages/nfqws2-native.list'];files['lib/apk/packages/nfqws2-native.list']=(('\n'.join(names)+'\n').encode(),0o644);builder.write_files(stage,files)
     sdk=Path(APK_TOOL).parent.parent;env={**os.environ,'STAGING_DIR_HOST':str(sdk),'SOURCE_DATE_EPOCH':'0'};env.pop('LD_PRELOAD',None);pkg=out/('nfqws-'+str(version)+'.apk')
     args=[str(sdk/'bin/fakeroot'),str(APK_TOOL),'mkpkg','--info','name:nfqws2-native','--info','version:'+v(version),'--info','arch:x86_64','--info','license:MIT','--info','description:Inert native worker fixture','--files',str(stage),'--output',str(pkg),'--sign-key',str(key)]
     if version==72:
      if apk_minimum:args+=['--info','depends:libc>='+apk_minimum]
      for name,content in [('pre-upgrade',pre),('post-upgrade',post)]:
       script=root/name;script.write_text(content);args+=['--script',name+':'+str(script)]
     subprocess.run(args,check=True,env=env,capture_output=True)
    subprocess.run(['docker','cp',str(pkg),CONTAINER+':'+base+('/old.'+fmt if version==71 else'/update.'+fmt)],check=True,capture_output=True)
  if fmt=='ipk':self.sh('opkg --nodeps install '+base+'/old.ipk; chmod 600 '+base+'/update.ipk')
  else:self.sh('mkdir -m 700 '+base+'/keys; cp '+base+'/public.pem '+base+'/keys/fixture.pem; apk add --network=no --cache=no --repositories-file /dev/null --keys-dir '+base+'/keys '+base+'/old.apk; chmod 600 '+base+'/update.apk')
  setup='''<?php
$p=$argv[1];require $p.'/source/app/openwrt-update-prepare.php';require $p.'/source/app/openwrt-update-runtime.php';$s=new AsusUpdateStore($p.'/store');
$key=openssl_pkey_get_private(file_get_contents($p.'/private.pem'));$public=file_get_contents($p.'/public.pem');file_put_contents($p.'/source/resources/update-release-key.pem',$public);
$record=['series'=>'24.10','arch'=>'x86_64','format'=>'ipk','version'=>'1.3.2-72','filename'=>'nfqws2-native_1.3.2-72_x86_64.ipk','size'=>filesize($p.'/update.ipk'),'installed_size'=>1048576,'sha256'=>hash_file('sha256',$p.'/update.ipk')];$raw=json_encode(['schema_version'=>1,'platform'=>'openwrt','package'=>'nfqws2-native','core_version'=>'1.3.2','web_version'=>'0.1.4','build'=>72,'notes'=>'Fixture update','packages'=>[$record]]);openssl_sign($raw,$sig,$key,OPENSSL_ALGO_SHA256);file_put_contents($p.'/manifest.json',$raw);file_put_contents($p.'/manifest.sig',base64_encode($sig));
class SetupSource implements AsusUpdateSource{function __construct(public string $p){}function manifest():array{return ['json'=>file_get_contents($this->p.'/manifest.json'),'signature'=>file_get_contents($this->p.'/manifest.sig')];}function download(array $p,string $destination):void{copy($this->p.'/update.ipk',$destination);chmod($destination,0600);}}
$env=['platform'=>'openwrt','series'=>'24.10','arch'=>'x86_64','format'=>'ipk','installed'=>'1.3.2-71','build'=>71,'root'=>$p.'/system','resources'=>$p.'/source/resources','ram_free'=>1000000000,'overlay_free'=>1000000000];$prepare=new NfqwsOpenWrtUpdatePrepare($s,new SetupSource($p),$env,$public);$check=$prepare->check(true);if($check['state']!=='available')throw new RuntimeException(json_encode($check));$j=$prepare->reserveCached($check['candidate']['revision'],str_repeat('a',32));$j=$prepare->completePrepare($j['id'],fn($id)=>NfqwsOpenWrtUpdateRuntime::stage($s->path('operations/'.$id.'/runtime'),['application'=>$p.'/source/app','resources'=>$p.'/source/resources','entry'=>$p.'/source/worker.php']));if($j['state']!=='prepared')throw new RuntimeException(json_encode($j));$s->claimApply($j['id'],$j['revision'],str_repeat('b',32));echo $j['id'];
'''
  if fmt=='apk':setup=setup.replace("'series'=>'24.10'","'series'=>'25.12'").replace("'format'=>'ipk'","'format'=>'apk'").replace('1.3.2-71','1.3.2-r71').replace('1.3.2-72','1.3.2-r72').replace('update.ipk','update.apk').replace('nfqws2-native_1.3.2-r72_x86_64.ipk','nfqws2-native_1.3.2-r72_x86_64.apk')
  if staged:
   stage=r'''$scenario=$argv[2];$directory=$s->directory('openwrt-release');
$sums='openwrt-release/openwrt-release.json';$signature='openwrt-release/openwrt-release.sig';
$s->writeFile($sums,$raw);$s->writeFile($signature,base64_encode($sig)."\n");
$archive=$directory.'/'.$record['filename'];
if(!rename($p.'/update.'.$record['format'],$archive)||!chown($archive,0)||!chgrp($archive,0))throw new RuntimeException('fixture_archive');
switch($scenario){
 case 'missing':unlink($s->path($sums));break;
 case 'unsafe-mode':chmod($directory,0755);break;
 case 'bad-signature':$s->writeFile($signature,base64_encode(str_repeat('x',384)));break;
 case 'tampered-archive':
  $file=fopen($archive,'r+');$byte=fread($file,1);rewind($file);fwrite($file,chr(ord($byte)^1));fclose($file);break;
 case 'unsafe-link':rename($archive,$archive.'.original');symlink($archive.'.original',$archive);break;
}
'''
   setup=setup.replace("$env=['platform'=>'openwrt'",stage+"$env=['platform'=>'openwrt'",1)
   setup=setup.replace('new SetupSource($p)','null').replace('1.3.2-72','1.3.3-72').replace('1.3.2-r72','1.3.3-r72').replace("'core_version'=>'1.3.2'","'core_version'=>'1.3.3'")
   setup=setup.replace("throw new RuntimeException(json_encode($check));","{echo json_encode($check);exit;}",1)
   setup=setup.replace("throw new RuntimeException(json_encode($j));","{echo json_encode($j);exit;}",1)
   setup=setup.replace("echo $j['id'];",r'''if($scenario==='revision-changed'){
 $changed=str_replace('Fixture update','Changed offer',$raw);openssl_sign($changed,$newSignature,$key,OPENSSL_ALGO_SHA256);
 $s->writeFile($sums,$changed);$s->writeFile($signature,base64_encode($newSignature));
}echo $j['id'];''',1)
  if case=='trust-migration':
   # The installed coordinator has the old trust root; only a bootstrap-local
   # overlay may introduce the new verifier key/discovery before sealing.
   setup=setup.replace("file_put_contents($p.'/source/resources/update-release-key.pem',$public);", "file_put_contents($p.'/source/resources/update-release-key.pem',file_get_contents("+json.dumps(str(ROOT/'updates/trusted-release-key-legacy.pem'))+"));")
   point="$env=['platform'=>'openwrt'"
   trust="require "+json.dumps(str(ROOT/'openwrt/install-trust.php'))+";$local=new AsusUpdateStore($p.'/bootstrap');$trust=NfqwsOpenWrtInstallTrust::stage($local,$public,file_get_contents($p.'/source/resources/openwrt-package-manifest.schema.json'),file_get_contents("+json.dumps(str(ROOT/'webui/web/public/update-github.php'))+"),$p.'/source/app');"
   setup=setup.replace(point,trust+point).replace("'resources'=>$p.'/source/resources'","'resources'=>$trust['resources']").replace("['application'=>$p.'/source/app','resources'=>$trust['resources'],'entry'=>$p.'/source/worker.php']","$trust+['entry'=>$p.'/source/worker.php']")
  self.sh('cat > '+base+'/setup.php',setup)
  ident=self.sh('php-cli '+base+'/setup.php '+base+(' '+shlex.quote(staged) if staged else '')).strip()
  if staged and ident.startswith('{'):
   rejected=json.loads(ident)
   rejected['payload']=self.sh('cat /usr/share/nfqws2/worker-fixture')
   rejected['config']=self.sh('cat '+base+'/system/etc/nfqws2/nfqws2.conf')
   return rejected
  result=json.loads(self.sh(base+'/store/operations/'+ident+'/runtime/run.sh apply '+ident))
  service=(ROOT/'openwrt/update/service-guard.php').read_text().replace('/usr/share/nfqws2-web',base+'/source/app').replace('new AsusUpdateStore()', 'new AsusUpdateStore('+json.dumps(base+'/store')+')');self.sh('cat > '+base+'/service-guard.php',service)
  result['journal_retained']=self.sh('test -e '+base+'/pkgstate/state; printf %s $?').strip()=='0'
  result['ordinary_start_allowed']=self.sh('/usr/bin/php8-cgi -d register_argc_argv=1 -q -f '+base+'/service-guard.php -- check core-start; printf %s $?').strip()=='0'
  result['restore']=json.loads(self.sh('cat '+base+'/restored'))if self.sh('test -f '+base+'/restored; echo $?').strip()=='0'else None;result['dns_resumed']=self.sh('test -f '+base+'/dns-resumed; echo $?').strip()=='0';result['manager_log']=self.sh('cat '+base+'/store/operations/'+ident+'/manager.log 2>/dev/null',check=False);result['hook_error']=self.sh('cat '+base+'/hook-error 2>/dev/null',check=False);result['native_record']=self.sh('opkg status nfqws2-native'if fmt=='ipk'else'apk query --installed --format json nfqws2-native',check=False);result['payload']=self.sh('cat /usr/share/nfqws2/worker-fixture');result['config']=self.sh('cat '+base+'/system/etc/nfqws2/nfqws2.conf');return result
 def test_bootstrap_trust_migration_reaches_real_manager_and_sealed_apply(self):
  r=self.run_case('trust-migration','stopped');self.assertEqual(r['state'],'succeeded',r);self.assertEqual(r['payload'],'72');self.assertEqual(r['core_state'],'stopped');self.assertTrue(r['settings_verified']);self.assertTrue(r['dns_resumed']);self.assertEqual(r['config'],'latest-settings')
 def test_real_native_upgrade_verifies_version_settings_and_running_intent(self):
  r=self.run_case('ok');self.assertEqual(r['state'],'succeeded',r);self.assertEqual(r['payload'],'72');self.assertEqual(r['core_state'],'running');self.assertTrue(r['ordinary_start_allowed'],r);self.assertFalse(r['journal_retained'],r);self.assertTrue(r['settings_verified']);self.assertTrue(r['dns_resumed']);self.assertEqual(r['config'],'latest-settings')
 def test_replaced_package_with_stale_application_identity_is_not_reported_successful(self):
  r=self.run_case('stale-build');self.assertEqual(r['state'],'failed',r);self.assertEqual(r['code'],'version_mismatch');self.assertIsNone(r['restore']);self.assertFalse(r['dns_resumed'])
 def test_stopped_service_stays_stopped_after_successful_upgrade(self):
  r=self.run_case('ok','stopped');self.assertEqual(r['state'],'succeeded',r);self.assertEqual(r['core_state'],'stopped');self.assertFalse(r['restore']['enabled'])
 def test_manager_failure_before_replacement_restores_exact_old_application(self):
  r=self.run_case('before-write');self.assertEqual(r['state'],'failed',r);self.assertEqual(r['payload'],'71');self.assertIsNotNone(r['restore'],r);self.assertEqual(r['restore']['mode'],'running');self.assertTrue(r['dns_resumed']);self.assertFalse(r['journal_retained'],r);self.assertEqual(r['config'],'latest-settings')
 def test_failed_preinstall_cannot_restart_old_files_with_changed_settings(self):
  r=self.run_case('before-write-settings');self.assertEqual(r['state'],'failed',r);self.assertEqual(r['payload'],'71');self.assertEqual(r['code'],'settings_changed');self.assertIsNone(r['restore']);self.assertEqual(r['config'],'changed-by-hook')
 def test_partial_native_failure_never_starts_replaced_application(self):
  r=self.run_case('after-write');self.assertEqual(r['state'],'failed',r);self.assertFalse(r['ordinary_start_allowed'],r);self.assertTrue(r['journal_retained'],r);self.assertEqual(r['payload'],'72');self.assertIsNone(r['restore']);self.assertFalse(r['dns_resumed']);self.assertEqual(r['config'],'latest-settings')
 def test_settings_change_is_reported_without_overwriting_it(self):
  r=self.run_case('settings-changed');self.assertEqual(r['state'],'failed',r);self.assertEqual(r['code'],'settings_changed');self.assertIsNone(r['restore']);self.assertEqual(r['config'],'changed-by-hook')
 def test_partial_backup_copy_failure_restores_verified_original_service(self):
  r=self.run_case('partial-backup');self.assertEqual(r['state'],'failed',r);self.assertEqual(r['payload'],'71');self.assertIsNotNone(r['restore'],r);self.assertEqual(r['restore']['mode'],'running');self.assertTrue(r['dns_resumed']);self.assertFalse(r['journal_retained']);self.assertEqual(r.get('failure_phase'),'backing_up');self.assertEqual(r.get('failure_code'),'insufficient_space')
 def test_partial_backup_copy_failure_keeps_originally_stopped_service_off(self):
  r=self.run_case('partial-backup','stopped');self.assertEqual(r['state'],'failed',r);self.assertEqual(r['payload'],'71');self.assertIsNotNone(r['restore'],r);self.assertEqual(r['restore']['mode'],'stopped');self.assertFalse(r['restore']['enabled']);self.assertEqual(r.get('failure_code'),'insufficient_space')
 def test_missing_capture_identity_uses_pre_manager_state_without_trusting_partial_directory(self):
  r=self.run_case('before-copy-without-state');self.assertEqual(r['state'],'failed',r);self.assertEqual(r['payload'],'71');self.assertIsNotNone(r['restore'],r);self.assertEqual(r['restore']['mode'],'running');self.assertEqual(r.get('failure_phase'),'stopping')
 def test_pre_manager_identity_fallback_refuses_changed_live_settings(self):
  r=self.run_case('before-copy-settings-drift');self.assertEqual(r['state'],'failed',r);self.assertEqual(r['payload'],'71');self.assertIsNone(r['restore'],r);self.assertEqual(r['code'],'settings_changed');self.assertEqual(r['config'],'changed-by-hook')
 def test_partial_copy_recovery_refuses_live_settings_drift(self):
  r=self.run_case('partial-backup-drift');self.assertEqual(r['state'],'failed',r);self.assertIsNone(r['restore'],r);self.assertEqual(r['code'],'settings_changed');self.assertEqual(r['config'],'changed-during-copy');self.assertEqual(r.get('failure_code'),'insufficient_space')
 def test_invalid_existing_capture_identity_never_falls_back_to_older_state(self):
  r=self.run_case('partial-backup-tampered-identity');self.assertEqual(r['state'],'failed',r);self.assertIsNone(r['restore'],r);self.assertEqual(r['code'],'invalid_state');self.assertEqual(r['config'],'latest-settings');self.assertEqual(r.get('failure_code'),'insufficient_space')
 def test_local_signed_higher_core_reaches_real_manager(self):
  r=self.run_case('ok','stopped',staged='ok')
  self.assertEqual(r['state'],'succeeded',r)
  self.assertIn(r['installed_version'],('1.3.3-72','1.3.3-r72'))
  self.assertEqual(r['payload'],'72')
  self.assertEqual(r['core_state'],'stopped')
  self.assertTrue(r['settings_verified'])
  self.assertEqual(r['config'],'latest-settings')
 def test_local_stage_rejects_bad_inputs_before_manager(self):
  expected={'missing':'download_failed','unsafe-mode':'invalid_channel','bad-signature':'invalid_signature',
   'tampered-archive':'download_hash','unsafe-link':'invalid_state'}
  for scenario,code in expected.items():
   with self.subTest(scenario=scenario):
    try:
     r=self.run_case('ok',staged=scenario)
     self.assertEqual((r['state'],r['code']),('failed',code),r)
     self.assertEqual(r['payload'],'71')
     self.assertEqual(r['config'],'latest-settings')
    finally:self.doCleanups()
 def test_changed_valid_local_offer_rejects_apply(self):
  r=self.run_case('ok',staged='revision-changed')
  self.assertEqual((r['state'],r['code']),('failed','stale_revision'),r)
  self.assertEqual(r['payload'],'71')
  self.assertEqual(r['config'],'latest-settings')
  self.assertIsNone(r['restore'])
 @unittest.skipUnless(CONTAINER and '25' in CONTAINER,'Requires real APK solver')
 def test_apk_solver_enforces_signed_dependency_lower_bound(self):
  accepted=self.run_case('ok','stopped',staged='ok',apk_minimum='1.0.0')
  self.assertEqual((accepted['state'],accepted['installed_version']),('succeeded','1.3.3-r72'),accepted)
  self.assertTrue(self.doCleanups())
  refused=self.run_case('ok','stopped',staged='ok',apk_minimum='999.0.0')
  self.assertEqual((refused['state'],refused['code']),('failed','dependency_change'),refused)
  self.assertEqual(refused['payload'],'71')
  self.assertEqual(refused['config'],'latest-settings')
if __name__=='__main__':unittest.main()

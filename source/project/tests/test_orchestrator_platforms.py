"""The same live catalog compiles against each package's own directories."""
import json
import subprocess
import tempfile
import unittest
from pathlib import Path

from test_dpi_normalize import PHP, PUBLIC


class OrchestratorPlatformTests(unittest.TestCase):


    def test_video_window_only_exports_current_scoped_device_events(self):
        code = r'''
require $argv[1].'/orchestrator-runtime.php';
$run=str_repeat('e',32);
$s=['run'=>$run,'domains'=>['googlevideo.com'],'choices'=>['tls'=>[],'quic'=>[str_repeat('a',24)],'http'=>[]]];
$raw="NFQWS2-ORCH-1\nV2\t$run\t1200\t3\n";
$row="M\tquic\trr7.googlevideo.com\t1\t1201\t1.3\t1\tstart\n";
foreach (["1.3"=>"192.0.2.3","rr7.googlevideo.com"=>"example.com","start"=>"unknown",
          "\t1\tstart"=>"\t2\tstart", "\t1\t1201"=>"\t4\t1201"] as $from=>$to) $raw.=str_replace($from,$to,$row);
foreach (['manifest','redirector'] as $name) $raw.=str_replace('rr7.googlevideo.com',$name.'.googlevideo.com',$row);
$raw.=$row."M\tquic\trr7.googlevideo.com\t2\t1230\t2:abcd\t2\tmedia_gap\n";
$r=AsusLiveOrchestrator::observations($raw,$s);
if($r['events']||$r['hosts']||array_column($r['video']['rows'],'device')!==['1.3','2:abcd'])throw new Exception('scope');
if(isset(AsusLiveOrchestrator::observations(str_replace($run,str_repeat('f',32),$raw),$s)['video']))throw new Exception('stale run');
echo 'ok';
'''
        result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC)], text=True,
                                capture_output=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr+result.stdout)
        self.assertEqual(result.stdout, 'ok')

    def test_media_events_are_scoped_and_do_not_create_trials(self):
        code = r'''
require $argv[1].'/orchestrator-runtime.php';
$settings=['domains'=>['googlevideo.com'],'choices'=>['tls'=>[str_repeat('a',24)],'quic'=>[],'http'=>[]]];
$names=['media_gap','media_resumed','media_reset','media_retry','media_no_reply'];
$state="NFQWS2-ORCH-1\nV\tmedia-sample-1\n";
foreach (array_merge($names,['unknown_test']) as $why) {
    $state.=implode("\t",['E',1234,'tls','demo.googlevideo.com',str_repeat('a',24),'partial',$why,35100,131072])."\n";
}
$state.=str_replace('demo.googlevideo.com','unrelated.invalid',substr($state,strpos($state,"E\t")));
$r=AsusLiveOrchestrator::observations($state,$settings);
if (array_column($r['events'],'reason')!==$names || count($r['hosts'])!==0) throw new Exception('Event filtering');
echo json_encode(array_column($r['events'],'reason'),JSON_THROW_ON_ERROR);
'''
        result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC)], text=True,
                                capture_output=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr+result.stdout)
        self.assertEqual(json.loads(result.stdout), [
            'media_gap', 'media_resumed', 'media_reset', 'media_retry', 'media_no_reply'])

    def test_coverage_is_bounded_and_scoped_to_run(self):
        code = r"""
require $argv[1].'/orchestrator-runtime.php';
$run=str_repeat('a',32);
$id=str_repeat('b',24);
$s=['run'=>$run,'domains'=>['example.org'],'choices'=>['tls'=>[$id],'http'=>[$id],'quic'=>[]]];
$raw="NFQWS2-ORCH-1\nH\ttls\tcdn.example.org\t$id\t0\t0\t0\t1234\n";
$row="D\ttls\tcdn.example.org\t$run\t";
foreach (["2\t1\t2\t0\t0","2\t1\t1\t1\t513","2\t1\t1\t-1\t0","1000001\t0\t1\t0\t0",
          "2\t1\t0\tbad\t0","2\t1\t1\t1\t0\t0"] as $bad)$raw.=$row.$bad."\n";
$raw.=str_replace($run,str_repeat('e',32),$row)."9\t1\t1\t0\t0\n";
$raw.=str_replace('cdn.example.org','outside.invalid',$row)."7\t2\t0\t0\t0\n";
$read=static fn($input)=>AsusLiveOrchestrator::observations($input,$s);
$r=$read($raw);
if(isset($r['hosts'][0]['coverage'])||count($r['hosts'])!==1)throw new Exception('Invalid coverage');
$r=$read($raw.$row."2\t1\t1\t0\t3\n".$row."5\t0\t0\t0\t0\n");
if($r['events']||$r['hosts'][0]['stats']||$r['hosts'][0]['trial_active'])throw new Exception('Statistics changed');
echo json_encode($r['hosts'][0]['coverage'],JSON_THROW_ON_ERROR);
"""
        result = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC)], text=True,
                                capture_output=True, timeout=15)
        self.assertEqual(result.returncode, 0, result.stderr+result.stdout)
        self.assertEqual(json.loads(result.stdout), dict(samples=2, unseen=1, alerts=1, full=0, pending=3))

    def test_slow_merlin_restart_and_transient_status(self):
        code = r'''
class NfqwsPlatform {
    public static string $profile='asus-entware';
    public static array $commands=[];
    public static array $statuses=[];
    public static function current():string{return self::$profile;}
    public static function busybox():string{return '/opt/libexec/nfqws2-asus/busybox';}
    public static function serviceCommand(string $action):array{return ['/opt/etc/init.d/S51nfqws2',$action];}
    public static function run(array $command,float $timeout):array{
        self::$commands[]=[$command,$timeout];
        return ['status'=>$timeout>=60?0:1];
    }
    public static function serviceStatus():array{return array_shift(self::$statuses);}
}
$raw=file_get_contents($argv[1].'/orchestrator-runtime.php');
$raw=preg_replace('/^require_once __DIR__[^;]+;$/m','',$raw);
eval(substr($raw,5));
$restart=new ReflectionMethod(AsusLiveOrchestrator::class,'service');
$running=new ReflectionMethod(AsusLiveOrchestrator::class,'serviceRunning');
$restart->invoke(null,'restart');NfqwsPlatform::$profile='keenetic-entware';$restart->invoke(null,'stop');
$unknown=['service'=>false,'status'=>1];
NfqwsPlatform::$statuses=[$unknown,['service'=>true,'status'=>0]];$settled=$running->invoke(null);
NfqwsPlatform::$statuses=[['service'=>false,'status'=>0]];$stopped=$running->invoke(null);
NfqwsPlatform::$statuses=[$unknown,$unknown];$failure=null;
try{$running->invoke(null);}catch(RuntimeException $e){$failure=$e->getMessage();}
echo json_encode(['commands'=>NfqwsPlatform::$commands,'settled'=>$settled,'stopped'=>$stopped,'failure'=>$failure]);
'''
        run = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC)], text=True,
                             capture_output=True, timeout=15)
        self.assertEqual(run.returncode, 0, run.stderr + run.stdout)
        result = json.loads(run.stdout)
        self.assertEqual(result['commands'], [
            [['/opt/libexec/nfqws2-asus/busybox', 'env', 'NFQWS_CORE_LOCK_WAIT=1',
              '/opt/etc/init.d/S51nfqws2', 'restart'], 90],
            [['/opt/etc/init.d/S51nfqws2', 'stop'], 90],
        ])
        self.assertTrue(result['settled'])
        self.assertFalse(result['stopped'])
        self.assertEqual(result['failure'], 'service_failed')

    def test_entware_runtime_chooses_traversable_parent_without_changing_permissions(self):
        code = r'''
require $argv[1].'/orchestrator-runtime.php';
$root=$argv[2];$select=new ReflectionMethod(AsusLiveOrchestrator::class,'entwareRuntimeDirectory');
$results=[];
mkdir($root.'/var/lib',0755,true);chmod($root.'/var',0755);chmod($root.'/var/lib',0755);
$results[]=$select->invoke(null,$root);
chmod($root.'/var/lib',0700);$results[]=$select->invoke(null,$root);
mkdir($root.'/var/nfqws2-orchestrator',0700);chmod($root.'/var/lib',0755);
$results[]=$select->invoke(null,$root);
chmod($root.'/var',0700);$results[]=$select->invoke(null,$root);
echo json_encode(['paths'=>$results,'var_mode'=>decoct(fileperms($root.'/var')&0777),'lib_mode'=>decoct(fileperms($root.'/var/lib')&0777)]);
'''
        with tempfile.TemporaryDirectory() as name:
            run = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC), name], text=True,
                                 capture_output=True, timeout=15)
            self.assertEqual(run.returncode, 0, run.stderr+run.stdout)
            result=json.loads(run.stdout)
            root=Path(name)
            self.assertEqual(result['paths'], [str(root/'var/lib/nfqws2-orchestrator'),
                str(root/'var/nfqws2-orchestrator'), str(root/'var/nfqws2-orchestrator'),
                str(root/'nfqws2-orchestrator')])
            self.assertEqual(result['var_mode'], '700')
            self.assertEqual(result['lib_mode'], '755')

    def test_platform_specific_paths_and_identical_actions(self):
        code = r'''
require $argv[1].'/orchestrator-runtime.php';
$stock = array_fill_keys(['zapret-antidpi.lua','zapret-auto.lua','zapret-lib.lua'],str_repeat('a',64));
$ids = [str_repeat('1',24),str_repeat('2',24)];
$selection = ['enabled'=>true,'run'=>str_repeat('f',32),'domains'=>['example.com'],
    'choices'=>['tls'=>$ids,'http'=>[],'quic'=>[]]];
$profiles = ['asus-entware','keenetic-entware','openwrt'];
$compiled = [];
foreach ($profiles as $profile) {
    $paths = NfqwsPlatform::settings($profile);
    $blob = '@'.$paths['share'].'/defaults/blobs/tls.bin';
    $row = ['title'=>'fixture','author'=>'fixture','source_url'=>'https://example.com','pass'=>false];
    $catalog = ['schema_version'=>1,'build'=>151,'stock'=>$stock,'pools'=>[]];
    foreach (['tls','http','quic'] as $pool) {
        $catalog['pools'][$pool] = [
            $row+['id'=>$ids[0],'actions'=>['fake:blob=orch_'.str_repeat('a',20)],'blobs'=>['orch_'.str_repeat('a',20)=>$blob]],
            array_replace($row,['id'=>$ids[1],'actions'=>['pass'],'blobs'=>[],'pass'=>true])];
    }
    $verified = AsusLiveOrchestrator::catalogValue(json_encode($catalog),$profile);
    $base = implode(' ',array_map(fn($name)=>'--lua-init=@'.$paths['config'].'/lua/'.$name,array_keys($stock)));
    $plan = AsusLiveOrchestrator::compile($selection,$verified,['NFQWS_BASE_ARGS'=>$base,'TCP_PORTS'=>'80,443'],$profile);
    $other = $profile==='openwrt'?'asus-entware':'openwrt';
    try { AsusLiveOrchestrator::catalogValue(json_encode($catalog),$other); throw new LogicException('cross-platform blob accepted'); }
    catch (RuntimeException $error) { if($error->getMessage()!=='catalog_invalid')throw $error; }
    $compiled[$profile] = $plan;
}
echo json_encode($compiled,JSON_THROW_ON_ERROR);
'''
        run = subprocess.run([PHP, '-n', '-r', code, str(PUBLIC)], text=True,
                             capture_output=True, timeout=15)
        self.assertEqual(run.returncode, 0, run.stderr+run.stdout)
        plans = json.loads(run.stdout)
        asus = plans['asus-entware']
        self.assertEqual(asus, plans['keenetic-entware'])
        native = plans['openwrt']
        self.assertEqual(native['reference'], asus['reference'])
        self.assertIn('--writable=/tmp/nfqws2-orchestrator', native['base'])
        self.assertIn('--lua-init=@/etc/nfqws2/lua/community-orchestrator.lua', native['base'])
        self.assertNotIn('/opt/', native['base'])
        self.assertEqual(native['profiles'].replace('/tmp/nfqws2-orchestrator','/opt/var/lib/nfqws2-orchestrator'),
                         asus['profiles'])


    def test_keenetic_stock_fallback_accepts_only_verified_old_lua(self):
        helper = PUBLIC.parents[2] / 'keenetic' / 'orchestrator-stock.php'
        code = r"""
require $argv[1];
$legacy = [
    'zapret-antidpi.lua'=>'ff6165a12d37915a98caef6462fe5bdd0138e567e447d1f65e33b5bb4e398424',
    'zapret-auto.lua'=>'030eb5e592438f47bc22d8f425f000f193649f80078aaebeb4e2f91622e9f4c6',
    'zapret-lib.lua'=>'79046853613128d8fcba19921a90ec91187f877ead6b893b155c1d7f7804e74e'];
$stock=array_fill_keys(array_keys($legacy),str_repeat('a',64));
$current='/opt/etc/nfqws2/lua/';$factory='/opt/share/nfqws2-asus/factory/lua/';
$check=static function(array $actual,array $provided)use($stock,$current,$factory){
    $hash=static fn(string $path):string=>str_starts_with($path,$current)?$actual[basename($path)]:
        (str_starts_with($path,$factory)?$provided[basename($path)]:str_repeat('?',64));
    try{return NfqwsKeeneticOrchestratorStock::needsFactory($stock,$hash);}
    catch(RuntimeException $e){return $e->getMessage();}
};
$modified=$legacy;$modified['zapret-auto.lua']=str_repeat('b',64);
$corrupt=$stock;$corrupt['zapret-lib.lua']=str_repeat('b',64);
$mixed=$legacy;$mixed['zapret-auto.lua']=$stock['zapret-auto.lua'];
echo json_encode([$check($stock,$corrupt),$check($legacy,$stock),$check($mixed,$stock),
    $check($modified,$stock),$check($legacy,$corrupt)]);
"""
        run = subprocess.run([PHP, '-n', '-r', code, str(helper)], text=True,
                             capture_output=True, timeout=15)
        self.assertEqual(run.returncode, 0, run.stderr)
        self.assertEqual(json.loads(run.stdout), [False, True, True, 'incompatible_lua', 'incompatible_lua'])

    def test_keenetic_orchestrator_uses_verified_factory_helper_for_previous_build(self):
        helper = PUBLIC.parents[2] / 'keenetic' / 'orchestrator-stock.php'
        code = r"""
require $argv[1];
$active='/opt/etc/nfqws2/lua/community-orchestrator.lua';
$factory='/opt/share/nfqws2-asus/factory/lua/community-orchestrator.lua';
$current=str_repeat('a',64);
$previous='b5ce3832fac588ac58f7f041e924d0ba485d743b48a3efede627667e21ca7cf7';
$unknown=str_repeat('b',64);
$check=static function(string $a,string $f)use($active,$factory,$current){
    $digest=static fn(string $path):string=>$path===$active?$a:$f;
    try{return NfqwsKeeneticOrchestratorStock::orchestratorLua($active,$factory,$current,$digest);}
    catch(RuntimeException $e){return $e->getMessage();}
};
echo json_encode([$check($current,$current),$check($previous,$current),
    $check($unknown,$current),$check($previous,$unknown),$check($current,$unknown)]);
"""
        run = subprocess.run([PHP, '-n', '-r', code, str(helper)], text=True,
                             capture_output=True, timeout=15)
        self.assertEqual(run.returncode, 0, run.stderr)
        self.assertEqual(json.loads(run.stdout), [
            '/opt/etc/nfqws2/lua/community-orchestrator.lua',
            '/opt/share/nfqws2-asus/factory/lua/community-orchestrator.lua',
            'incompatible_lua', 'incompatible_lua', 'incompatible_lua'])

    def test_keenetic_factory_lua_launch_preserves_order_and_custom_arguments(self):
        helper = PUBLIC.parents[2] / 'keenetic' / 'orchestrator-stock.sh'
        local = '/opt/etc/nfqws2/lua/'
        factory = '/opt/share/nfqws2-asus/factory/lua/'
        args = [f'--lua-init=@{local}zapret-lib.lua', f'--lua-init=@{local}custom.lua',
                f'--lua-init=@{local}zapret-antidpi.lua', f'--lua-init=@{local}zapret-auto.lua',
                f'--lua-init=@{local}zapret-lib.lua.bak', '--blob=test:0x0102']
        run = subprocess.run(['sh', '-ec', '. "$1"; nfqws_keenetic_factory_lua_args "$2"',
                              'sh', str(helper), ' '.join(args)], text=True, capture_output=True)
        self.assertEqual(run.returncode, 0, run.stderr)
        expected = [arg.replace(local, factory) if index in (0, 2, 3) else arg
                    for index, arg in enumerate(args)]
        self.assertEqual(run.stdout.split(), expected)


if __name__ == '__main__':
    unittest.main()

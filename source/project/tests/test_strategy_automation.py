"""Independent local monthly checks and reserve VPN routing decisions."""
import json
import os
import subprocess
import tempfile
import unittest
from pathlib import Path
from test_dpi_normalize import PHP, PUBLIC


class StrategyAutomationTest(unittest.TestCase):
    def php(self, code):
        with tempfile.TemporaryDirectory() as root:
            prefix = "require $argv[1].'/strategy-automation.php';$root=$argv[2];$uid=(int)$argv[3];umask(0077);"
            result = subprocess.run([PHP, '-n', '-r', prefix+code, str(PUBLIC), root, str(os.getuid())],
                                    capture_output=True, text=True, timeout=60)
            self.assertEqual(result.returncode, 0, result.stdout+result.stderr)
            self.assertEqual(result.stderr, '')
            return json.loads(result.stdout)

    def test_clients_require_existing_complete_ipv4_policy(self):
        result = self.php(r'''
$links=['1: wgc1: <POINTOPOINT,UP,LOWER_UP> mtu 1420','2: wgs1: <UP> mtu 1420','3: awgc2: <UP> mtu 1420','4: tun12: <UP> mtu 1400','5: wg4: <DOWN>'];
$routes=['default dev wgc1 table 100','default dev wgs1 table 200','0.0.0.0/1 dev awgc2 table awg_client','128.0.0.0/1 dev awgc2 table awg_client','default dev tun12 table 101','default dev eth1 table 101','default dev wg4 table 102'];
echo json_encode(AsusStrategyReserveVpn::connectionsFrom($links,$routes));
''')
        self.assertEqual([x['id'] for x in result], ['awgc2@awg_client', 'wgc1@100'])
        self.assertEqual([x['protocol'] for x in result], ['AmneziaWG', 'WireGuard'])

    def test_repeated_direct_failure_reserve_success_expiry_and_foreign_rule(self):
        result = self.php(r'''
$now=1800000000;$direct='fail';$vpnReply='ok';$foreign=['0: from all lookup local','100: from all fwmark 0x10 lookup 99','32766: from all lookup main'];$rules=[];$actions=[];$collision=false;
$driver=function($args,$seconds)use(&$rules,&$actions,&$foreign,&$collision){
    $s=implode(' ',$args);$ok=fn($v)=>['status'=>0,'output'=>$v];
    if($s==='ip -o link show up')return $ok(['1: wgc1: <UP> mtu 1420']);
    if($s==='ip -4 route show table all')return $ok(['default dev wgc1 table 100']);
    if($s==='ip -4 rule show')return $ok(array_merge($foreign,$rules));
    if($s==='nvram get lan_ifname')return $ok(['br0']);
    if($s==='ip -4 neigh show dev br0')return $ok(['192.168.1.30 lladdr 02:00:00:00:00:01 REACHABLE']);
    if($s==='iptables -t nat -S')return $ok(['-A POSTROUTING -o wgc1 -j MASQUERADE']);
    if(str_starts_with($s,'ip -4 route get '))return $ok(['8.8.8.8 dev '.($rules?'wgc1':'eth1')]);
    if(str_starts_with($s,'ip -4 rule add ')||str_starts_with($s,'ip -4 rule del ')){
        $actions[]=$s;$ip=explode('/32',$args[9])[0];$line='32765: from all to '.$ip.' iif br0 lookup 100';
        if($args[3]==='add'&&$collision){$foreign[]=$line;return ['status'=>2,'output'=>[]];}
        if($args[3]==='add')$rules[]=$line;else $rules=array_values(array_diff($rules,[$line]));return $ok([]);
    }
    throw new Exception('unexpected '.$s);
};
$shared=false;$ttl=300;
$resolver=function($host)use(&$shared,&$ttl){return $host==='other.example.com'&&!$shared?['1.1.1.1'=>300]:['8.8.8.8'=>$ttl];};
$probe=function($host,$ip,$iface)use(&$direct,&$vpnReply){return $iface===null?$direct:$vpnReply;};
$state=new NfqwsDeviceProfilesState($root.'/vpn',$uid);
$v=new AsusStrategyReserveVpn($state,['run'=>$driver,'now'=>function()use(&$now){return $now;},'probe'=>$probe,'resolve'=>$resolver]);
$set=['video.example.com'];$known=['video.example.com','other.example.com'];
$v->tick('wgc1@100',$set,$known);$out[]=$state->read('active.json');
$direct='ok';$now+=60;$v->tick('wgc1@100',$set,$known);$out[]=$rules;
$direct='fail';$shared=true;$now+=360;$v->tick('wgc1@100',$set,$known);$out[]=$rules;
$shared=false;$ttl=30;$now+=360;$v->tick('wgc1@100',$set,$known);$out[]=$rules;
$ttl=300;$now+=360;$foreign[]='32765: from all to 1.1.1.1 lookup 88';$v->tick('wgc1@100',$set,$known);$out[]=$rules;
array_pop($foreign);$now+=360;$v->tick('wgc1@100',$set,$known);$out[]=$rules;
$now+=500;$v->tick(null,[],[]);$out[]=$rules;
$out[]=$foreign;$out[]=$actions;
$collision=true;$now+=500;try{$v->tick('wgc1@100',$set,$known);}catch(RuntimeException $e){$out[]=$e->getMessage();}
$out[]=$foreign;$out[]=$state->read('active.json');$out[]=$actions;echo json_encode($out);
''')
        self.assertEqual(result[0][0]['phase'], 'active')
        self.assertEqual(result[0][0]['ip'], '8.8.8.8')
        self.assertEqual(result[0][0]['expires'], 1800000240)
        self.assertEqual(result[1:5], [[], [], [], []])
        self.assertEqual(len(result[5]), 1)
        self.assertEqual(result[6], [])
        self.assertEqual(len(result[7]), 3)
        self.assertEqual(len(result[8]), 4)
        self.assertTrue(all('iif br0 to 8.8.8.8/32 lookup 100' in cmd for cmd in result[8]))
        self.assertEqual(result[9], 'vpn_policy_conflict')
        self.assertIn('32765: from all to 8.8.8.8 iif br0 lookup 100', result[10])
        self.assertEqual(result[11], [])
        self.assertEqual(len(result[12]), 5)

    def test_existing_nat_must_cover_the_lan_and_selected_interface(self):
        result = self.php(r'''
$rules=[];$calls=[];
$driver=function($args,$seconds)use(&$rules,&$calls){
    $key=implode(' ',$args);$calls[]=$key;
    return ['status'=>0,'output'=>match($key){
        'iptables -t nat -S'=>$rules,'nvram get lan_ipaddr'=>['192.168.1.1'],
        'nvram get lan_netmask'=>['255.255.255.0'],default=>throw new Exception('unexpected '.$key)}];
};
$vpn=new AsusStrategyReserveVpn(new NfqwsDeviceProfilesState($root.'/vpn',$uid),['run'=>$driver]);
$nat=new ReflectionMethod(AsusStrategyReserveVpn::class,'natAvailable');$out=[];
foreach([
    ['-A POSTROUTING -o wgc1 -j MASQUERADE'],
    ['-A POSTROUTING -s 192.168.1.0/24 -o wgc1 -j MASQUERADE'],
    ['-A POSTROUTING -s 192.168.1.2/32 -o wgc1 -j MASQUERADE'],
    ['-A POSTROUTING -s 192.168.2.0/24 -o wgc1 -j MASQUERADE'],
    ['-A POSTROUTING -o wgc1 -m mark --mark 0x10 -j MASQUERADE'],
    ['-A POSTROUTING -o wgc2 -j MASQUERADE'],
    ['-A POSTROUTING -o wgc1 -j VPN_OUT','-A VPN_OUT -s 192.168.0.0/16 -j MASQUERADE'],
    ['-A POSTROUTING -j MASQUERADE'],
] as $rules)$out[]=$nat->invoke($vpn,'wgc1');
echo json_encode($out);
''')
        self.assertEqual(result, [True, True, False, False, False, False, True, False])

    def test_keenetic_vpn_discovery_nat_and_primary_lan_on_both_ip_implementations(self):
        result = self.php(r'''
$addresses=['41: br0 inet 192.168.10.1/24 scope global br0'];
$rules=['-A POSTROUTING -o nwg0 -j VPN_OUT','-A VPN_OUT -s 192.168.10.0/24 -j MASQUERADE'];
$driver=function($args,$seconds)use(&$addresses,&$rules){
    $ok=fn($v)=>['status'=>0,'output'=>$v];
    return match(implode(' ',$args)){
        'ip -d -j link show up'=>['status'=>1,'output'=>[]],
        'ip -o link show up'=>$ok(['1: nwg0: <POINTTOPOINT,UP> mtu 1420','2: nwg1: <UP>','3: eth2: <UP>']),
        'ip -4 route show table all'=>$ok(['default dev nwg0 table 100','128.0.0.0/1 dev nwg1 table 101','default dev eth2 table 102']),
        'iptables -t nat -S'=>$ok($rules),
        'ip -4 -o addr show dev br0 scope global'=>$ok($addresses),
        'ip -4 neigh show dev br0'=>$ok(['192.168.10.5 lladdr 02:00:00:00:00:01 STALE']),
        default=>throw new Exception('unexpected '.implode(' ',$args))
    };
};
$vpn=new AsusStrategyReserveVpn(new NfqwsDeviceProfilesState($root.'/vpn',$uid),['run'=>$driver,'platform'=>'keenetic-entware']);
$out[]=$vpn->connections();$out[]=$vpn->status('nwg0@100')['state'];
$lan=new ReflectionMethod(AsusStrategyReserveVpn::class,'lan');$out[]=$lan->invoke($vpn);
$addresses[]='41: br0 inet 192.168.11.1/24 scope global secondary br0';
$out[]=$vpn->status('nwg0@100')['state'];
$rules=['-A POSTROUTING -o nwg0 -j MASQUERADE'];
$out[]=$vpn->status('nwg0@100')['state'];
echo json_encode($out);
''')
        self.assertEqual(result[0], [{'id': 'nwg0@100', 'interface': 'nwg0', 'table': '100', 'protocol': 'WireGuard'}])
        self.assertEqual(result[1], 'ready')
        self.assertEqual(result[2], {'interface': 'br0', 'source': '192.168.10.5'})
        self.assertEqual(result[3:], ['policy_unavailable', 'ready'])

    def test_openwrt_named_wireguard_and_firewall4_nat_proof(self):
        result = self.php(r'''
$base=['family'=>'inet','table'=>'fw4'];
$chain=fn($name,$extra=[])=>['chain'=>$base+['name'=>$name]+$extra];
$rule=fn($name,$expr)=>['rule'=>$base+['chain'=>$name,'expr'=>$expr]];
$oif=fn($name)=>['match'=>['op'=>'==','left'=>['meta'=>['key'=>'oifname']],'right'=>$name]];
$family=['match'=>['op'=>'==','left'=>['meta'=>['key'=>'nfproto']],'right'=>'ipv4']];
$source=fn($addr,$len)=>['match'=>['op'=>'==','left'=>['payload'=>['field'=>'saddr','protocol'=>'ip']],
    'right'=>['prefix'=>['addr'=>$addr,'len'=>$len]]]];
$start=[$chain('srcnat',['type'=>'nat','hook'=>'postrouting']),$chain('srcnat_vpn'),
    $rule('srcnat',[$oif('wan'),['jump'=>['target'=>'srcnat_wan']]]),
    $rule('srcnat',[$oif(['set'=>['vpn_home','vpn_work']]),['jump'=>['target'=>'srcnat_vpn']]])];
$entries=[];
$driver=function($args,$seconds)use(&$entries){
    $ok=fn($v)=>['status'=>0,'output'=>$v];
    $json=fn($v)=>$ok([json_encode($v)]);
    return match(implode(' ',$args)){
        'ip -d -j link show up'=>['status'=>1,'output'=>[]],
        'ubus call network.interface dump'=>$json(['interface'=>[['up'=>true,'l3_device'=>'vpn_home','proto'=>'wireguard']]]),
        'ip -o link show up'=>$ok(['2: vpn_home: <UP> mtu 1420','3: wan: <UP>']),
        'ip -4 route show table all'=>$ok(['default dev vpn_home table 100','default dev wan table 200']),
        'ubus call network.interface.lan status'=>$json(['up'=>true,'l3_device'=>'br-lan']),
        'ip -4 -o addr show dev br-lan scope global'=>$ok(['4: br-lan inet 192.168.20.1/24 scope global br-lan']),
        'nft -j list table inet fw4'=>$json(['nftables'=>$entries]),
        default=>throw new Exception('unexpected '.implode(' ',$args))
    };
};
$vpn=new AsusStrategyReserveVpn(new NfqwsDeviceProfilesState($root.'/vpn',$uid),['run'=>$driver,'platform'=>'openwrt']);
$out[]=$vpn->connections();
foreach([
    [[$family,['masquerade'=>null]]],
    [[$family,$source('192.168.20.0',24),['masquerade'=>null]]],
    [[$family,$source('192.168.20.2',32),['masquerade'=>null]]],
    [[$oif('vpn_work'),['masquerade'=>null]]],
    [[['return'=>null]],[$family,['masquerade'=>null]]],
    [[['match'=>['op'=>'==','left'=>['meta'=>['key'=>'mark']],'right'=>10]],['masquerade'=>null]]],
] as $rows){
    $entries=$start;
    foreach($rows as $expr)$entries[]=$rule('srcnat_vpn',$expr);
    $out[]=$vpn->status('vpn_home@100')['state'];
}
echo json_encode($out);
''')
        self.assertEqual(result[0], [{'id': 'vpn_home@100', 'interface': 'vpn_home', 'table': '100', 'protocol': 'WireGuard'}])
        self.assertEqual(result[1:], ['ready', 'ready', 'policy_unavailable', 'policy_unavailable',
                                      'policy_unavailable', 'policy_unavailable'])

    def test_two_independent_probes_monthly_baseline_degradation_and_optional_apply(self):
        result = self.php(r'''
$clock=1800000000;$degrade=false;$launches=0;$ref=['config'=>'same','resources'=>'same','orchestrator'=>null];
$native=function()use(&$degrade){
  $rows=[['domain'=>'www.youtube.com','http'=>'ok','tls12'=>'ok','tls13'=>$degrade?'timeout':'ok','quic'=>'unsupported']];
  return ['state'=>'completed','coverage'=>['domains'=>1,'tcp'=>1],'groups'=>[
    ['group'=>2,'document'=>['results'=>['domain_inspection'=>$rows]]],['group'=>3,'document'=>['results'=>['tcp16'=>[['id'=>'a','status'=>'ok']]]]]]];
};
$store=new AsusDpiStore($root.'/dpi',$uid);
$jobs=new AsusDpiJobs($store,['available'=>fn()=>['available'=>true],'installed'=>fn()=>true,
    'terminal_gate'=>new class{function idle($fn){return $fn();}},'launch'=>function($id,$kind)use($store,$native,&$launches){
        $launches++;$store->update($id,['state'=>'running']);$store->update($id,['state'=>'completed','finished_at'=>time(),'native'=>$native()]);
    }]);
$pState=new NfqwsStrategyPickerState($root.'/picker',$uid,$root);
$picker=new NfqwsStrategyPickerRuntime($pState,new NfqwsStrategyPickerConfig($pState,$root.'/config',$uid));
$state=new NfqwsDeviceProfilesState($root.'/auto',$uid);
$vpn=new AsusStrategyReserveVpn(new NfqwsDeviceProfilesState($root.'/vpn',$uid),['run'=>fn()=>['status'=>0,'output'=>[]]]);
$a=new AsusStrategyAutomation($state,$vpn,['now'=>function()use(&$clock){return $clock;},'reference'=>function()use(&$ref){return $ref;},
    'scheduler'=>fn()=>true,'dpi'=>$jobs,'picker'=>$picker]);
$method=new ReflectionMethod(AsusStrategyAutomation::class,'monthly');
$out[]=$a->status()['settings'];$a->save(str_repeat('0',32),true,false,null);
for($i=0;$i<6;$i++)$method->invoke($a);
$out[]=$state->read('job.json')['phase'];$out[]=$launches;$out[]=$state->read('active.json')['next_at'];
$method->invoke($a);$out[]=$launches;
$clock+=30*86400;$degrade=true;for($i=0;$i<5;$i++)$method->invoke($a);
$j=$state->read('job.json');$out[]=$j['phase'];$out[]=$j['degraded'];$out[]=$launches;
$stable=$state->read('last-good.json')['runs'];$weaker=$j['runs'];
$out[]=AsusStrategyAutomation::acceptable($stable,$weaker);$out[]=AsusStrategyAutomation::acceptable($weaker,$stable);
$out[]=$state->read('active.json')['auto_apply'];echo json_encode($out);
''')
        self.assertEqual(result[0]['monthly'], False)
        self.assertEqual(result[0]['auto_apply'], False)
        self.assertEqual(result[0]['interval_days'], 30)
        self.assertEqual(result[1:5], ['baseline_saved', 2, 1802592000, 2])
        self.assertEqual(result[5], 'waiting_for_generator')
        self.assertEqual(result[6], [{'host': 'www.youtube.com', 'protocol': 'tls13'}])
        self.assertEqual(result[7:], [4, False, True, False])

    def test_editable_interval_migrates_reschedules_and_survives_old_clients(self):
        result = self.php(r'''
$clock=1800000000;
$state=new NfqwsDeviceProfilesState($root.'/auto',$uid);
$vpn=new AsusStrategyReserveVpn(new NfqwsDeviceProfilesState($root.'/vpn',$uid),['run'=>fn()=>['status'=>0,'output'=>[]]]);
$a=new AsusStrategyAutomation($state,$vpn,['now'=>function()use(&$clock){return $clock;},'scheduler'=>fn()=>true]);
$legacy=['revision'=>str_repeat('1',32),'monthly'=>true,'auto_apply'=>false,'vpn'=>null,'next_at'=>$clock+30*86400];
$state->write('active.json',$legacy);$state->write('job.json',['phase'=>'baseline_saved','finished_at'=>$clock]);
$out[]=$a->status()['settings'];
$s=$a->save($legacy['revision'],true,false,null,7)['settings'];$out[]=$s;
$s=$a->save($s['revision'],true,true,null)['settings'];$out[]=$s;
foreach([0,-1,3651] as $days){
    try{$a->save($s['revision'],true,true,null,$days);$out[]='accepted';}catch(RuntimeException $e){$out[]=$e->getMessage();}
}
$out[]=$a->status()['settings'];
$clock+=86400;$job=['id'=>'test','phase'=>'probe_wait'];$state->write('job.json',$job);
$s=$a->save($s['revision'],true,true,null,12)['settings'];$out[]=$s['next_at'];
$finish=new ReflectionMethod(AsusStrategyAutomation::class,'finish');
$finish->invokeArgs($a,[&$job,'healthy']);$s=$a->status()['settings'];$out[]=$s;
$s=$a->save($s['revision'],false,true,null,3)['settings'];$out[]=$s;
$s=$a->save($s['revision'],true,true,null)['settings'];$out[]=$s;
echo json_encode($out);
''')
        start = 1800000000
        self.assertEqual(result[0]['interval_days'], 30)
        self.assertEqual(result[1]['interval_days'], 7)
        self.assertEqual(result[1]['next_at'], start + 7 * 86400)
        self.assertEqual(result[2]['interval_days'], 7)
        self.assertEqual(result[3:6], ['invalid_request'] * 3)
        self.assertEqual(result[6], result[2])
        self.assertEqual(result[7], start + 7 * 86400)
        self.assertEqual(result[8]['interval_days'], 12)
        self.assertEqual(result[8]['next_at'], start + 13 * 86400)
        self.assertEqual(result[9]['interval_days'], 3)
        self.assertIsNone(result[9]['next_at'])
        self.assertEqual(result[10]['interval_days'], 3)
        self.assertEqual(result[10]['next_at'], start + 86400)

if __name__ == '__main__':
    unittest.main()

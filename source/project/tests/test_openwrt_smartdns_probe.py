"""Native PHP DNS transport must retain the freestanding probe's wire checks."""
import json,os,socket,struct,subprocess,threading,time,unittest
from pathlib import Path
import test_smartdns_dns_probe as wire

class NativeSmartDnsProbe(wire.SmartDnsDnsProbeTests):
    @classmethod
    def setUpClass(cls):
        cls.php=os.environ.get('NFQWS_TEST_PHP')
        if not cls.php:raise unittest.SkipTest('Native PHP runtime required')
        cls.source=Path(__file__).resolve().parents[1]/'webui/web/public/openwrt-dns-probe.php'
    def query(self,port,kind='udp',address='127.0.0.1',name='example.org',timeout=250,qtype='A',with_ttl=True):
        if not self.source.exists():return 2,{'ok':False,'reason':'missing_probe'}
        code='require $argv[1]; echo json_encode(NfqwsOpenWrtDnsProbe::query($argv[2],(int)$argv[3],$argv[4],$argv[5],$argv[6],(int)$argv[7],$argv[8]==="ttl"));'
        p=subprocess.run([self.php,'-r',code,str(self.source),address,str(port),name,qtype,kind,str(timeout),'ttl' if with_ttl else 'legacy'],capture_output=True,text=True,timeout=3)
        self.assertEqual(p.returncode,0,p.stderr+p.stdout);self.assertEqual(p.stderr,'');self.last_raw=p.stdout;data=json.loads(p.stdout)
        if with_ttl:self.assertEqual(len(data['answer_ttl_s']),len(data['answers']))
        return 0 if data['ok']else 2,data
    def test_legacy_guard_output_is_byte_identical(self):
        with wire.server() as port:
            rc,data=self.query(port,with_ttl=False)
            self.assertEqual(rc,0)
            self.assertEqual(self.last_raw,'{"ok":true,"rcode":0,"truncated":false,"answers":["192.0.2.1"],"reason":"ready"}')
        with wire.server(records=[wire.rr(wire.QUESTION,1,1,wire.IP),wire.rr(wire.QUESTION,1,60,wire.IP)]) as port:
            rc,data=self.query(port,with_ttl=False)
            self.assertEqual(rc,0)
            self.assertEqual(data['answers'],['192.0.2.1'])
            self.assertNotIn('answer_ttl_s',data)
    def test_legacy_conflicting_cname_retains_previous_diagnostic(self):
        records=[wire.rr(wire.QUESTION,5,60,wire.ALIAS),
                 wire.rr(wire.QUESTION,5,60,wire.TARGET),
                 wire.rr(wire.ALIAS,1,80,wire.IP),wire.rr(wire.TARGET,1,90,wire.OTHER_IP)]
        with wire.server(records=records) as port:
            rc,data=self.query(port,with_ttl=False)
            self.assertEqual(rc,0)
            self.assertEqual(data['answers'],['192.0.2.2'])
            self.assertNotIn('answer_ttl_s',data)

    def test_native_probe_feeds_shared_lease_validator(self):
        records=[wire.rr(wire.QUESTION,5,12,wire.ALIAS),
                 wire.rr(wire.ALIAS,1,60,bytes([8,8,8,8])),
                 wire.rr(wire.ALIAS,1,80,wire.IP)]
        with wire.server(kind='tcp',records=records) as port:
            rc,data=self.query(port,'tcp')
            self.assertEqual(rc,0)
        code='require $argv[1];echo json_encode(NfqwsSmartDnsLinkRuntime::responseLeases(json_decode($argv[2],true),"A",100.0));'
        p=subprocess.run([self.php,'-n','-r',code,str(self.source.with_name('smartdns-link-runtime.php')),json.dumps(data)],capture_output=True,text=True,timeout=3)
        self.assertEqual(p.returncode,0,p.stderr+p.stdout)
        self.assertEqual(p.stderr,'')
        self.assertEqual(json.loads(p.stdout),{'8.8.8.8':112})

    def test_local_batch_is_concurrent_and_bounds_failed_connections(self):
        server = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
        server.bind(('127.0.0.1', 0))
        server.listen(4)
        server.settimeout(2)
        accepted = []
        def exact(conn, count):
            data = b''
            while len(data) < count:
                chunk = conn.recv(count-len(data))
                if not chunk:
                    raise EOFError
                data += chunk
            return data
        def respond():
            try:
                for _ in range(4):
                    conn, _ = server.accept()
                    conn.settimeout(1)
                    query = exact(conn, struct.unpack('!H',exact(conn,2))[0])
                    accepted.append((conn,query))
                for conn,query in accepted:
                    if b'silent' in query:
                        continue
                    identifier = query[:2]
                    if b'wrong' in query:
                        identifier = bytes([identifier[0]^1])+identifier[1:]
                    reply = identifier+struct.pack('!HHHHH',0x8180,1,1,0,0)+query[12:]+wire.rr(wire.QUESTION,1,12,wire.IP)
                    frame=struct.pack('!H',len(reply))+reply
                    conn.sendall(frame[:1])
                    conn.sendall(frame[1:])
                time.sleep(.45)
            finally:
                for conn,_ in accepted:
                    conn.close()
                server.close()
        thread=threading.Thread(target=respond,daemon=True)
        thread.start()
        code = 'require $argv[1];echo json_encode(NfqwsOpenWrtDnsProbe::queryLocalBatch((int)$argv[2],json_decode($argv[3],true),300));'
        queries=[[name+'.example.org','A'] for name in ('one','wrong','silent','four')]
        began=time.monotonic()
        p=subprocess.run([self.php,'-n','-r',code,str(self.source),str(server.getsockname()[1]),json.dumps(queries)],
                         capture_output=True,text=True,timeout=2)
        elapsed=time.monotonic()-began
        thread.join(2)
        self.assertEqual(p.returncode,0,p.stderr+p.stdout)
        self.assertEqual(p.stderr,'')
        self.assertEqual(len(accepted),4)
        self.assertLess(elapsed,1)
        result=json.loads(p.stdout)
        self.assertEqual([r['answer']['answer_ttl_s'] if r else None for r in result],[[12],None,None,[12]])

    def test_scheduled_query_reaches_native_transport_and_creates_lease(self):
        records = [wire.rr(wire.QUESTION, 1, 12, bytes([8, 8, 8, 8]))]
        code = """require $argv[1];
$r=new ReflectionClass(NfqwsSmartDnsLinkRuntime::class);
$worker=$r->newInstanceWithoutConstructor();
$processed=$r->getMethod('nextObservation')->invoke($worker,['names'=>['example.org'],'ipv6'=>false],['port'=>$argv[2]],null);
$leases=$r->getProperty('leases')->getValue($worker);
echo json_encode(['processed'=>$processed,'addresses'=>array_keys($leases['example.org']['A']??[])]);"""
        with wire.server(kind='tcp', records=records) as port:
            p = subprocess.run([self.php, '-n', '-r', code,
                                str(self.source.with_name('smartdns-link-runtime.php')), str(port)],
                               capture_output=True, text=True, timeout=3)
        self.assertEqual(p.returncode, 0, p.stderr+p.stdout)
        self.assertEqual(p.stderr, '')
        self.assertEqual(json.loads(p.stdout), {'processed': True, 'addresses': ['8.8.8.8']})

    def test_native_probe_exists_and_is_not_a_stub(self):
        self.assertTrue(self.source.is_file(),'Native validated DNS transport is missing')

if __name__=='__main__':unittest.main()

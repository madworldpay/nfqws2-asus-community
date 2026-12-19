"""Run the real freestanding DNS client against bounded loopback fixtures."""
import contextlib
import json
import os
import socket
import struct
import subprocess
import tempfile
import threading
import unittest
from pathlib import Path
from test_dpi_normalize import ROOT


QUESTION = b'\xc0\x0c'
ALIAS = b'\x05alias\xc0\x0c'
TARGET = b'\x06target\xc0\x0c'
IP = socket.inet_aton('192.0.2.1')
OTHER_IP = socket.inet_aton('192.0.2.2')
IP6 = socket.inet_pton(socket.AF_INET6, '2001:db8::10')


def rr(owner, kind, ttl, payload):
    return owner + struct.pack('!HHIH', kind, 1, ttl, len(payload)) + payload


@contextlib.contextmanager
def server(kind='udp', mode='valid', ipv6=False, records=None):
    family=socket.AF_INET6 if ipv6 else socket.AF_INET
    sock=socket.socket(family,socket.SOCK_STREAM if kind=='tcp' else socket.SOCK_DGRAM)
    sock.bind(('::1' if ipv6 else '127.0.0.1',0));sock.settimeout(0.8)
    if kind=='tcp':sock.listen(1)
    def respond():
        conn=None
        try:
            if kind=='tcp':
                conn,_=sock.accept();conn.settimeout(0.8);n=conn.recv(2)
                if len(n)!=2:return
                query=conn.recv(struct.unpack('!H',n)[0])
            else:query,peer=sock.recvfrom(4096)
            if len(query)<17:return
            flags=0x8380 if mode=='truncated' else (0x8183 if mode=='nxdomain' else 0x8180)
            qtype=struct.unpack('!H',query[-4:-2])[0]
            answers = records if records is not None else [rr(QUESTION, qtype, 60, IP6 if qtype==28 else IP)]
            if mode in ['nxdomain','nodata']:answers=[]
            response=query[:2]+struct.pack('!HHHHH',flags,1,len(answers),0,0)+query[12:]+b''.join(answers)
            if mode=='wrong_id':response=bytes([response[0]^1])+response[1:]
            if mode=='wrong_question':response=response[:13]+b'X'+response[14:]
            if mode=='compression_loop':
                at=len(query);response=response[:at]+bytes([0xc0|(at>>8),at&255])+response[at+2:]
            if mode=='bad_length':response=response[:-2]
            if mode=='silent':return
            if kind=='tcp':
                payload=struct.pack('!H',len(response))+response
                # Deliberately split the length prefix and body across writes.
                for part in [payload[:1],payload[1:7],payload[7:]]:conn.sendall(part)
            elif mode=='wrong_source':
                with socket.socket(family,socket.SOCK_DGRAM) as other:other.sendto(response,peer)
            else:sock.sendto(response,peer)
        except (OSError,ValueError):pass
        finally:
            if conn:conn.close()
    thread=threading.Thread(target=respond,daemon=True);thread.start()
    try:yield sock.getsockname()[1]
    finally:sock.close();thread.join(1)


class SmartDnsDnsProbeTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        binary=os.environ.get('SMARTDNS_DNS_PROBE_TEST_BINARY')
        cls.binary=Path(binary) if binary else Path(cls.enterClassContext(tempfile.TemporaryDirectory()))/'dns-probe-host'
        source=ROOT/'asus/smartdns/dns-probe.c'
        cls.available=source.is_file()
        if cls.available and not os.environ.get('SMARTDNS_DNS_PROBE_TEST_BINARY'):
            p=subprocess.run(['gcc','-Os','-nostdlib','-static','-fno-builtin','-fno-stack-protector','-fno-pie','-no-pie','-Wl,--build-id=none','-Wl,-z,noexecstack','-Wall','-Wextra',str(source),'-o',str(cls.binary)],capture_output=True,text=True)
            if p.returncode:raise AssertionError(p.stderr)

    def query(self, port, kind='udp', address='127.0.0.1', name='example.org', timeout=250, qtype='A'):
        if not self.available:return 2,{'ok':False,'reason':'missing_probe'}
        p=subprocess.run([str(self.binary),address,str(port),name,qtype,kind,str(timeout),'ttl'],capture_output=True,text=True,timeout=2)
        self.assertEqual(p.stderr,'')
        value=json.loads(p.stdout)
        self.assertEqual(len(value['answer_ttl_s']),len(value['answers']))
        return p.returncode,value

    def test_legacy_guard_output_is_byte_identical(self):
        with server() as port:
            run=subprocess.run([str(self.binary),'127.0.0.1',str(port),'example.org','A','udp','250'],
                               capture_output=True,text=True,timeout=2,check=True)
            self.assertEqual(run.stdout,'{"ok":true,"rcode":0,"truncated":false,"answers":["192.0.2.1"],"reason":"ready"}\n')

    def test_valid_reply_and_fragmented_tcp_are_accepted(self):
        for kind in ['udp','tcp']:
            with self.subTest(kind=kind),server(kind=kind) as port:
                rc,value=self.query(port,kind)
                self.assertEqual(rc,0);self.assertTrue(value['ok']);self.assertEqual(value['answers'],['192.0.2.1'])
                self.assertEqual(value['answer_ttl_s'],[60])
                self.assertEqual(value['rcode'],0);self.assertFalse(value['truncated'])

    def test_ttl_follows_only_the_matching_chain_and_each_terminal_record(self):
        records = [rr(TARGET,1,90,IP), rr(QUESTION,5,120,ALIAS), rr(ALIAS,5,33,TARGET),
                   rr(TARGET,1,25,OTHER_IP), rr(QUESTION,5,100,ALIAS),
                   rr(b'\x05other\xc0\x0c',5,1,TARGET)]
        for kind in ['udp','tcp']:
            with self.subTest(kind=kind),server(kind=kind,records=records) as port:
                rc,value=self.query(port,kind)
                self.assertEqual(rc,0)
                self.assertEqual(value['answers'],['192.0.2.1','192.0.2.2'])
                self.assertEqual(value['answer_ttl_s'],[33,25])

    def test_aaaa_and_repeated_alias_use_the_shortest_ttl(self):
        records=[rr(QUESTION,5,100,ALIAS),rr(QUESTION,5,15,ALIAS),rr(ALIAS,28,90,IP6)]
        with server(kind='tcp',records=records) as port:
            rc,value=self.query(port,'tcp',qtype='AAAA')
            self.assertEqual(rc,0)
            self.assertEqual(socket.inet_pton(socket.AF_INET6,value['answers'][0]),IP6)
            self.assertEqual(value['answer_ttl_s'],[15])

    def test_duplicate_addresses_keep_order_and_share_the_minimum(self):
        records=[rr(QUESTION,1,60,IP),rr(QUESTION,1,23,OTHER_IP),
                 rr(QUESTION,1,40,IP),rr(QUESTION,1,200,IP)]
        with server(records=records) as port:
            rc,value=self.query(port)
            self.assertEqual(rc,0)
            self.assertEqual(value['answers'],['192.0.2.1','192.0.2.2','192.0.2.1','192.0.2.1'])
            self.assertEqual(value['answer_ttl_s'],[40,23,40,40])

    def test_zero_and_out_of_range_ttl_never_grant_a_lifetime(self):
        for ttl in [0,0x80000000,0xffffffff]:
            for records in [[rr(QUESTION,1,ttl,IP)], [rr(QUESTION,5,ttl,ALIAS),rr(ALIAS,1,90,IP)]]:
                with self.subTest(ttl=ttl,chain=len(records)),server(records=records) as port:
                    rc,value=self.query(port)
                    self.assertEqual(rc,0)
                    self.assertEqual(value['answer_ttl_s'],[0])

    def test_ambiguous_names_remain_diagnostic_only(self):
        alias=rr(QUESTION,5,60,ALIAS)
        for records,expected in [
                ([alias,rr(QUESTION,5,60,TARGET),rr(ALIAS,1,80,IP),rr(TARGET,1,90,OTHER_IP)],['192.0.2.1']),
                ([rr(QUESTION,1,90,IP),alias,rr(ALIAS,1,80,OTHER_IP)],['192.0.2.1','192.0.2.2']),
                ([alias,rr(ALIAS,5,10,TARGET),rr(ALIAS,28,30,IP6),rr(TARGET,1,60,IP)],['192.0.2.1'])]:
            with self.subTest(records=records),server(records=records) as port:
                rc,value=self.query(port)
                self.assertEqual(rc,0)
                self.assertEqual(value['answers'],expected)
                self.assertEqual(value['answer_ttl_s'],[0]*len(expected))

    def test_https_hints_are_never_probe_addresses(self):
        hints=rr(QUESTION,65,240,b'\x00\x01\x00\x00\x04\x00\x04'+IP+b'\x00\x06\x00\x10'+IP6)
        for qtype in ['A','AAAA']:
            with self.subTest(qtype=qtype),server(records=[hints]) as port:
                rc,value=self.query(port,qtype=qtype)
                self.assertNotEqual(rc,0)
                self.assertEqual(value['reason'],'no_address')
                self.assertEqual(value['answer_ttl_s'],[])

    def test_largest_ipv6_output_is_complete(self):
        records=[rr(QUESTION,28,0x7fffffff,b'\xff'*16) for _ in range(64)]
        with server(kind='tcp',records=records) as port:
            rc,value=self.query(port,'tcp',qtype='AAAA')
            self.assertEqual(rc,0)
            self.assertEqual(value['answer_ttl_s'],[0x7fffffff]*64)

    def test_valid_empty_answer_is_distinct_from_malformed_packet(self):
        with server(mode='nodata') as port:
            rc,value=self.query(port)
            self.assertNotEqual(rc,0);self.assertFalse(value['ok']);self.assertEqual(value['rcode'],0);self.assertEqual(value['answers'],[]);self.assertEqual(value['reason'],'no_address')

    def test_wrong_id_source_question_and_truncation_fail(self):
        for mode in ['wrong_id','wrong_source','wrong_question','truncated','compression_loop','bad_length','nxdomain','silent']:
            with self.subTest(mode=mode),server(mode=mode) as port:
                rc,value=self.query(port)
                self.assertNotEqual(rc,0);self.assertFalse(value['ok'])
                self.assertNotEqual(value.get('reason'),'missing_probe')
                if mode=='truncated':self.assertTrue(value['truncated'])

    def test_ipv6_transport_does_not_need_system_resolver(self):
        with server(ipv6=True) as port:
            rc,value=self.query(port,address='::1')
            self.assertEqual(rc,0);self.assertEqual(value['answers'],['192.0.2.1'])

    def test_aaaa_reply_is_preserved_over_both_transports(self):
        for kind in ['udp','tcp']:
            with self.subTest(kind=kind),server(kind=kind) as port:
                rc,value=self.query(port,kind,qtype='AAAA')
                self.assertEqual(rc,0);self.assertTrue(value['ok'])
                self.assertEqual([socket.inet_pton(socket.AF_INET6,a).hex() for a in value['answers']],
                                 ['20010db8000000000000000000000010'])

    def test_invalid_arguments_never_become_options_or_queries(self):
        for address,port,name in [('not-an-ip',53,'example.org'),('127.0.0.1',0,'example.org'),
                                  ('127.0.0.1',53,'-host-ip'),('127.0.0.1',53,'a..example'),
                                  ('127.0.0.1',53,'a\nserver.example')]:
            with self.subTest(address=address,port=port,name=name):
                rc,value=self.query(port,address=address,name=name)
                self.assertNotEqual(rc,0);self.assertEqual(value.get('reason'),'invalid_arguments')


if __name__=='__main__':unittest.main()

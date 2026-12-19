"""Opt-in loopback test of the exact bundled ASUS resolver with its real config."""
import hashlib
import json
import os
from http.client import parse_headers
from pathlib import Path
import shutil
import socket
import ssl
import struct
import subprocess
import tempfile
import threading
import time
import unittest


ROOT = Path(__file__).resolve().parents[1]
BUNDLE = os.environ.get('SMARTDNS_AARCH64_BUNDLE')
QEMU = os.environ.get('QEMU_AARCH64')
PHP = os.environ.get('PHP_TEST_BINARY', 'php')


def issue_certificates(tmp):
    """Ephemeral CA trusted only by the test instance, not the host."""
    def openssl(*args):
        subprocess.run(['openssl', *args], cwd=tmp, check=True, capture_output=True, timeout=5)

    key = ['-newkey', 'ec', '-pkeyopt', 'ec_paramgen_curve:prime256v1', '-nodes']
    openssl('req', '-new', '-x509', *key, '-keyout', 'ca.key', '-out', 'ca.pem',
            '-days', '1', '-subj', '/CN=Loopback Test CA',
            '-addext', 'basicConstraints=critical,CA:TRUE',
            '-addext', 'keyUsage=critical,keyCertSign,cRLSign')
    openssl('req', '-new', *key, '-keyout', 'dns.key', '-out', 'dns.csr',
            '-subj', '/CN=resolver.example')
    (tmp / 'leaf.ext').write_text('basicConstraints=critical,CA:FALSE\n'
                                  'extendedKeyUsage=serverAuth\n'
                                  'subjectAltName=DNS:resolver.example\n')
    openssl('x509', '-req', '-in', 'dns.csr', '-CA', 'ca.pem', '-CAkey', 'ca.key',
            '-set_serial', '42', '-days', '1', '-extfile', 'leaf.ext', '-out', 'dns.pem')
    openssl('verify', '-CAfile', 'ca.pem', '-purpose', 'sslserver', '-verify_hostname',
            'resolver.example', 'dns.pem')


class Resolver:
    """Loopback upstream that records each DNS question, even when silent."""
    def __init__(self, number, protocol, tmp):
        self.protocol = protocol
        self.names = set()
        self.tls_closed = threading.Event()
        self.context = None
        if protocol != 'udp':
            self.context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            self.context.load_cert_chain(tmp / 'dns.pem', tmp / 'dns.key')
            self.context.set_servername_callback(lambda conn, name, ctx: self.names.add(name))
            if protocol == 'doh':
                self.context.set_alpn_protocols(['http/1.1'])
        self.socket = socket.socket(socket.AF_INET, socket.SOCK_STREAM if self.context else socket.SOCK_DGRAM)
        self.socket.bind((f'127.0.0.{number + 2}', 0))
        if self.context:
            self.socket.listen(4)
        self.socket.settimeout(0.1)
        self.address, self.port = self.socket.getsockname()
        self.ip = socket.inet_aton(f'192.0.2.{number + 11}')
        self.ipv6 = socket.inet_pton(socket.AF_INET6, f'2001:db8::{number + 11}')
        self.seen = set()
        self.silent = True
        self.done = threading.Event()
        self.thread = threading.Thread(target=self.serve, daemon=True)
        self.thread.start()

    def answer(self, query):
        end = query.find(b'\x00', 12) + 5
        if end < 17 or end > len(query):
            return None
        kind, cls = struct.unpack('!HH', query[end-4:end])
        if kind not in (1, 28) or cls != 1:
            return None
        address = self.ip if kind == 1 else self.ipv6
        self.seen.add(query[12:end])
        if self.silent:
            return None
        answer = query[:2] + struct.pack('!HHHHH', 0x8180, 1, 1, 0, 0) + query[12:end]
        return answer + b'\xc0\x0c' + struct.pack('!HHIH', kind, 1, 30, len(address)) + address

    def serve_tls(self, raw):
        with raw:
            raw.settimeout(2)
            with self.context.wrap_socket(raw, server_side=True) as conn, conn.makefile('rb') as stream:
                while not self.done.is_set():
                    if self.protocol == 'dot':
                        prefix = stream.read(2)
                        if len(prefix) != 2:
                            return
                        size = int.from_bytes(prefix, 'big')
                    else:
                        if not stream.readline(2048).startswith(b'POST /dns-query HTTP/1.'):
                            return
                        headers = parse_headers(stream)
                        if headers.get_content_type() != 'application/dns-message':
                            return
                        size = int(headers.get('Content-Length', 0))
                    if not (12 <= size <= 4096):
                        return
                    reply = self.answer(stream.read(size))
                    if reply:
                        prefix = (struct.pack('!H', len(reply)) if self.protocol == 'dot' else
                                  b'HTTP/1.1 200 OK\r\nContent-Type: application/dns-message\r\n'
                                  b'Content-Length: %d\r\n\r\n' % len(reply))
                        conn.sendall(prefix + reply)

    def serve(self):
        while not self.done.is_set():
            try:
                if self.context:
                    raw, _ = self.socket.accept()
                    try:
                        self.serve_tls(raw)
                    finally:
                        self.tls_closed.set()
                else:
                    query, sender = self.socket.recvfrom(4096)
                    answer = self.answer(query)
                    if answer:
                        self.socket.sendto(answer, sender)
            except (TimeoutError, ConnectionError, ssl.SSLError):
                continue

    def close(self):
        self.done.set()
        self.thread.join()
        self.socket.close()


def question(name, kind):
    labels = b''.join(bytes([len(label)]) + label.encode('ascii') for label in name.split('.'))
    return labels + b'\x00' + struct.pack('!HH', kind, 1)


@unittest.skipUnless(BUNDLE and QEMU, 'set SMARTDNS_AARCH64_BUNDLE and QEMU_AARCH64')
class SmartDnsGroupFailover(unittest.TestCase):
    def install(self, tmp):
        catalog = json.loads((ROOT / 'support/smartdns-catalog.json').read_text())
        engine = catalog['artifacts']['aarch64']
        (tmp / 'lib').mkdir()
        for name, metadata in engine['files'].items():
            data = (Path(BUNDLE) / name).read_bytes()
            self.assertEqual(len(data), metadata['size'])
            self.assertEqual(hashlib.sha256(data).hexdigest(), metadata['sha256'])
            (tmp / name).write_bytes(data)
        for name, target in engine['links'].items():
            self.assertEqual(os.readlink(Path(BUNDLE) / name), target)
            (tmp / name).symlink_to(target)
        (tmp / 'smartdns').chmod(0o700)

    def render(self, port, tmp, protocol, wrong_name, suppress_aaaa):
        servers = []
        for i, r in enumerate(self.resolvers):
            name = 'wrong.example' if wrong_name and i % 2 == 0 else 'resolver.example'
            url = f'https://{r.address}:{r.port}/dns-query' if protocol == 'doh' else ''
            servers.append(dict(id=f'local{i}', label='', protocol=protocol, address=r.address,
                                port=r.port, tls_name='' if protocol == 'udp' else name,
                                url=url, bootstrap=[], default=i < 2, domains=[]))
        route = dict(id='a' * 32, enabled=True, upstreams=['local2', 'local3'],
                     domains=[dict(name='media.example', include_subdomains=True)])
        if suppress_aaaa:
            route['suppress_aaaa'] = True
        profile = dict(schema_version=1, upstreams=servers, records=[], category_routes=[route])
        code = ('require "webui/web/public/smartdns-profile.php";'
                'echo AsusSmartDnsProfile::render(json_decode(stream_get_contents(STDIN),true),'
                '(int)$argv[1])["config"];')
        config = subprocess.check_output([PHP, '-r', code, str(port)], cwd=ROOT, timeout=5,
                                         input=json.dumps(profile), text=True)
        lines = config.splitlines()
        for directive in ('speed-check-mode none', 'response-mode fastest-response', 'cache-size 0'):
            self.assertIn(directive, lines)
        self.assertEqual([x for x in lines if x.startswith('bind')],
                         [f'bind 127.0.0.1:{port}', f'bind-tcp 127.0.0.1:{port}'])
        directive = {'udp': 'server', 'dot': 'server-tls', 'doh': 'server-https'}[protocol]
        upstreams = [x for x in lines if x.startswith('server')]
        self.assertEqual(len(upstreams), len(servers))
        for line, server in zip(upstreams, servers):
            address = server['address']
            endpoint = server['url'] or f"{address}:{server['port']}"
            self.assertEqual(line.split()[:2], [directive, endpoint])
            self.assertIn(f' -host-ip {address}', line)
            if protocol != 'udp':
                name = server['tls_name']
                self.assertIn(f' -host-name {name} -tls-host-verify {name}', line)
        if protocol != 'udp':
            ca = 'ca-file /opt/etc/ssl/certs/ca-certificates.crt'
            self.assertIn(ca, lines)
            config = config.replace(ca, f'ca-file {tmp}/ca.pem')
        return config

    def query(self, name, winner, wrong_name=False, kind=1):
        body = question(name, kind)
        packet = struct.pack('!HHHHHH', 42, 256, 1, 0, 0, 0) + body
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as client:
            client.settimeout(3)
            client.connect(self.endpoint)
            client.send(packet)
            reply = client.recv(4096)
        identifier, flags, questions, answers = struct.unpack_from('!HHHH', reply)
        self.assertEqual((identifier, flags & 0x800f, questions), (42, 0x8000, 1))
        self.assertEqual(reply[12:12+len(body)], body)
        if winner is None:
            self.assertEqual(answers, 0)
            self.assertTrue(all(body not in r.seen for r in self.resolvers))
            return
        self.assertEqual(answers, 1)
        expected = self.resolvers[winner].ip if kind == 1 else self.resolvers[winner].ipv6
        self.assertIn(struct.pack('!H', len(expected)) + expected, reply)
        # Allow the silent upstream's thread to record the parallel request.
        pair = {winner} if wrong_name else {winner, winner ^ 1}
        for _ in range(50):
            if all(body in self.resolvers[i].seen for i in pair):
                break
            time.sleep(0.01)
        self.assertEqual({i for i, r in enumerate(self.resolvers) if body in r.seen}, pair)

    def test_selected_resolvers_survive_silence_and_recovery(self):
        self.exercise('udp')

    @unittest.skipUnless(shutil.which('openssl'), 'requires openssl for temporary CA')
    def test_encrypted_resolvers_survive_silence_and_recovery(self):
        for protocol in ('dot', 'doh'):
            with self.subTest(protocol=protocol):
                self.exercise(protocol)

    @unittest.skipUnless(shutil.which('openssl'), 'requires openssl for temporary CA')
    def test_wrong_tls_name_never_receives_dns_questions(self):
        for protocol in ('dot', 'doh'):
            with self.subTest(protocol=protocol):
                self.exercise(protocol, wrong_name=True)

    def test_suppress_aaaa_applies_only_to_selected_domains(self):
        self.exercise('udp', suppress_aaaa=True)

    def exercise(self, protocol, wrong_name=False, suppress_aaaa=False):
        tmpdir = tempfile.TemporaryDirectory()
        self.addCleanup(tmpdir.cleanup)
        tmp = Path(tmpdir.name)
        self.install(tmp)
        if protocol != 'udp':
            issue_certificates(tmp)
        self.resolvers = []
        for i in range(4):
            upstream = Resolver(i, protocol, tmp)
            self.addCleanup(upstream.close)
            self.resolvers.append(upstream)
        with socket.socket() as tcp, socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as udp:
            tcp.bind(('127.0.0.1', 0))
            self.endpoint = tcp.getsockname()
            udp.bind(self.endpoint)
        config = self.render(self.endpoint[1], tmp, protocol, wrong_name, suppress_aaaa)
        path = tmp / 'smartdns.conf'
        path.write_text(config)
        with subprocess.Popen([QEMU, './smartdns', '-f', '-c', str(path),
                               '-p', str(tmp / 'smartdns.pid')], cwd=tmp,
                              env={'LD_LIBRARY_PATH': './lib', 'HOME': str(tmp), 'TMPDIR': str(tmp)}) as dns:
            try:
                for _ in range(100):
                    self.assertIsNone(dns.poll(), 'SmartDNS exited at startup')
                    try:
                        with socket.create_connection(self.endpoint, timeout=0.1):
                            break
                    except OSError:
                        time.sleep(0.05)
                else:
                    self.fail('SmartDNS did not start')
                for first, suffix in [(1, 'backup'), (0, 'restored')]:
                    if wrong_name and first == 0:
                        break
                    for i, upstream in enumerate(self.resolvers):
                        upstream.silent = not wrong_name and i % 2 != first
                    self.query(suffix + '.media.example', 2 + first, wrong_name)
                    self.query(suffix + '.default.example', first, wrong_name)
                    if suppress_aaaa:
                        self.query(suffix + '.media.example', None, kind=28)
                        self.query(suffix + '.default.example', first, kind=28)
                if protocol != 'udp':
                    for i, upstream in enumerate(self.resolvers):
                        name = 'wrong.example' if wrong_name and i % 2 == 0 else 'resolver.example'
                        if name == 'wrong.example':
                            # A valid peer may answer before the bad TLS session finishes.
                            self.assertTrue(upstream.tls_closed.wait(3))
                            self.assertFalse(upstream.seen)
                        self.assertEqual(upstream.names, {name})
                self.assertIsNone(dns.poll())
                self.assertEqual(path.read_text(), config)
            finally:
                dns.terminate()
                try:
                    dns.wait(timeout=3)
                except subprocess.TimeoutExpired:
                    dns.kill()


if __name__ == '__main__':
    unittest.main()

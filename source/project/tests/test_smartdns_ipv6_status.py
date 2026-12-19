"""IPv6 status reports only scoped facts and never evaluates router settings."""
import json
import subprocess
import unittest

from test_dpi_normalize import PHP, PUBLIC


class SmartDnsIpv6StatusTests(unittest.TestCase):
    def collect(self, lines, config, route_state='available', config_state='available'):
        script = r'''
require $argv[1].'/smartdns-ipv6-status.php';
$fixture = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$io = new class($fixture) extends AsusReportIO {
    public function __construct(private array $fixture) {}
    public function streamCommand(string $id, callable $line, float $timeout = 1.0): array {
        if ($id !== 'route6') throw new RuntimeException('unexpected command');
        foreach ($this->fixture['lines'] as $route) $line($route);
        return ['state'=>$this->fixture['route_state']];
    }
    public function read(string $id, int $limit = 262144): array {
        if ($id !== 'config') throw new RuntimeException('unexpected source');
        return ['state'=>$this->fixture['config_state'], 'value'=>$this->fixture['config']];
    }
};
echo json_encode((new NfqwsSmartDnsIpv6Status($io))->read(), JSON_THROW_ON_ERROR);
'''
        result = subprocess.run(
            [PHP, '-n', '-r', script, str(PUBLIC)],
            input=json.dumps({
                'lines': lines, 'config': config, 'route_state': route_state,
                'config_state': config_state,
            }),
            capture_output=True, text=True, timeout=8, check=True,
        )
        self.assertEqual(result.stderr, '')
        return json.loads(result.stdout)

    def test_only_status_leaves_the_router(self):
        value = self.collect(['default via fe80::42 dev ppp0 metric 1'], 'IPV6_ENABLED="0"\nSECRET_KEY=private')
        self.assertEqual(value, {
            'schema_version': 1, 'default_route': 'present', 'nfqws2_setting': 'disabled',
        })

    def test_local_unreachable_and_link_down_are_not_default_connectivity(self):
        value = self.collect([
            'default dev lo metric 1024',
            'default via fe80::1 dev eth0 metric 512 linkdown',
            'unreachable default dev eth2 metric 2048',
            '2001:db8::/32 dev ppp0',
        ], 'export IPV6_ENABLED=1')
        self.assertEqual(value['default_route'], 'absent')
        self.assertEqual(value['nfqws2_setting'], 'enabled')

    def test_failed_or_partial_probes_and_ambiguous_values_stay_unknown(self):
        for config, state in [
            ('IPV6_ENABLED="$(echo 1)"', 'available'),
            ('IPV6_ENABLED=1\nIPV6_ENABLED=0', 'available'),
            ('IPV6_ENABLED=1', 'truncated'),
        ]:
            with self.subTest(config=config, state=state):
                value = self.collect(['default dev ppp0'], config, 'timeout', state)
                self.assertEqual(value['default_route'], 'unknown')
                self.assertEqual(value['nfqws2_setting'], 'unknown')


if __name__ == '__main__':
    unittest.main()

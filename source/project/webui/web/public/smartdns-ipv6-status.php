<?php
require_once __DIR__.'/support-report-io.php';
require_once __DIR__.'/support-report-values.php';

/** Read the router's IPv6 configuration without probing clients or public hosts. */
final class NfqwsSmartDnsIpv6Status
{
    public function __construct(private AsusReportIO $io) {}

    public function read(): array
    {
        $defaultRoute = false;
        $read = $this->io->streamCommand('route6', static function (string $line) use (&$defaultRoute): void {
            $fields = preg_split('/\s+/', trim($line));
            if (($fields[0] ?? null) !== 'default' || in_array('linkdown', $fields, true) ||
                in_array('dead', $fields, true)) return;
            $device = array_search('dev', $fields, true);
            if ($device !== false && isset($fields[$device + 1]) &&
                $fields[$device + 1] !== 'lo' && preg_match('/^[a-zA-Z0-9_.-]{1,32}$/D', $fields[$device + 1])) {
                $defaultRoute = true;
            }
        });
        $config = $this->io->read('config', 131072);
        $settings = $config['state'] === 'available' ? AsusReportValues::referenceSettings($config['value']) : [];
        return [
            'schema_version' => 1,
            'default_route' => $read['state'] !== 'available' ? 'unknown' : ($defaultRoute ? 'present' : 'absent'),
            'nfqws2_setting' => match ($settings['IPV6_ENABLED'] ?? null) {
                '1' => 'enabled',
                '0' => 'disabled',
                default => 'unknown',
            },
        ];
    }
}

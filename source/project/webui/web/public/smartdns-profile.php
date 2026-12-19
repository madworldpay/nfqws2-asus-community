<?php
require_once __DIR__.'/platform.php';
/** A closed structured profile. User text can never become SmartDNS directives. */
final class AsusSmartDnsProfileError extends RuntimeException
{
    public function __construct(public readonly string $field) { parent::__construct('invalid_profile'); }
}

final class AsusSmartDnsProfile
{
    public const MAX_CATEGORY_DOMAINS=32;
    private const CATEGORY_OPTIONS=['suppress_aaaa','suppress_https','tcp_443'];
    private static function fail(string $field): never { throw new AsusSmartDnsProfileError($field); }
    private static function keys(array $value, array $keys, string $field): void
    {
        $actual = array_keys($value); sort($actual); sort($keys);
        if ($actual !== $keys) self::fail($field);
    }
    public static function domain(mixed $value, string $field): string
    {
        if (!is_string($value) || strlen($value) > 254) self::fail($field);
        $name = strtolower(str_ends_with($value, '.') ? substr($value, 0, -1) : $value);
        if ($name === '' || strlen($name) > 253 || self::isIp($name)) self::fail($field);
        foreach (explode('.', $name) as $label) {
            if (!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label)) self::fail($field);
        }
        return $name;
    }
    private static function isIp(mixed $value): bool
    { return is_string($value) && strlen($value) <= 45 && @inet_pton($value) !== false; }
    private static function ip(mixed $value, string $field): string
    {
        if (!is_string($value) || !self::isIp($value)) self::fail($field);
        return strtolower(inet_ntop(inet_pton($value)));
    }
    private static function ips(mixed $value, string $field, bool $required): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 8 || ($required && !$value)) self::fail($field);
        $out = [];
        foreach ($value as $i => $ip) $out[] = self::ip($ip, "$field.$i");
        return array_values(array_unique($out));
    }
    private static function match(array $value, string $field): array
    {
        self::keys($value, ['name', 'include_subdomains'], $field);
        if (!is_bool($value['include_subdomains'])) self::fail($field.'.include_subdomains');
        return ['name'=>self::domain($value['name'], $field.'.name'), 'include_subdomains'=>$value['include_subdomains']];
    }
    private static function performance(mixed $value): array
    {
        $booleanKeys=['cache','fastest_ip'];
        $allowed=[...$booleanKeys,'cache_size','cache_warmup_domains','speedcheck_domains'];
        if (!is_array($value) || array_is_list($value) || array_diff(array_keys($value),$allowed)) self::fail('performance');
        $enabled=[];
        foreach ($booleanKeys as $key) {
            if (!array_key_exists($key,$value)) continue;
            if (!is_bool($value[$key])) self::fail('performance.'.$key);
            if ($value[$key]) $enabled[$key]=true;
        }
        if (array_key_exists('cache_size',$value)) {
            if (!isset($enabled['cache']) || !in_array($value['cache_size'],[2048,4096],true)) self::fail('performance.cache_size');
            $enabled['cache_size']=$value['cache_size'];
        }
        if (array_key_exists('cache_warmup_domains',$value)) {
            if ($value['cache_warmup_domains'] && !isset($enabled['cache'])) self::fail('performance.cache_warmup_domains');
            $domains=self::warmupDomains($value['cache_warmup_domains']);
            if ($domains) $enabled['cache_warmup_domains']=$domains;
        }
        if (array_key_exists('speedcheck_domains',$value)) {
            $domains=self::speedcheckDomains($value['speedcheck_domains']);
            if ($domains && isset($enabled['fastest_ip'])) self::fail('performance.speedcheck_domains');
            if ($domains) $enabled['speedcheck_domains']=$domains;
        }
        return $enabled;
    }
    public static function warmupDomains(mixed $names): array
    {
        $field='performance.cache_warmup_domains';
        if (!is_array($names) || !array_is_list($names) || count($names)>8) self::fail($field);
        $domains=[];
        foreach ($names as $index=>$name) $domains[]=self::domain($name,$field.'.'.$index);
        $domains=array_unique($domains,SORT_STRING);
        sort($domains,SORT_STRING);
        return $domains;
    }
    private static function speedcheckDomains(mixed $value): array
    {
        $field='performance.speedcheck_domains';
        if (!is_array($value) || !array_is_list($value) || count($value)>32) self::fail($field);
        $domains=[];
        foreach ($value as $index=>$domain) {
            if (!is_array($domain)) self::fail($field.'.'.$index);
            $match=self::match($domain,$field.'.'.$index);
            $domains[self::pattern($match)]=$match;
        }
        ksort($domains,SORT_STRING);
        return array_values($domains);
    }
    private static function scopesOverlap(array $a, array $b): bool
    {
        return $a['name']===$b['name']
            || ($a['include_subdomains'] && str_ends_with($b['name'],'.'.$a['name']))
            || ($b['include_subdomains'] && str_ends_with($a['name'],'.'.$b['name']));
    }
    /** Category memberships are profile snapshots. Editor layout never opts into routing. */
    private static function categoryRoutes(mixed $value, array $servers, array $records, int $assignments, bool $globalSpeedcheck): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value)>16) self::fail('category_routes');
        if (!$value) return [];
        $known=array_fill_keys(array_column($servers,'id'),true);
        $reserved=$records;
        foreach ($servers as $server) foreach ($server['domains'] as $domain) $reserved[]=$domain;
        $routes=[];
        foreach ($value as $i=>$route) {
            $field='category_routes.'.$i;
            if (!is_array($route)) self::fail($field);
            $fields=['id','enabled','upstreams','domains'];
            foreach (self::CATEGORY_OPTIONS as $option) {
                if (!array_key_exists($option,$route)) continue;
                $fields[]=$option;
                if (!is_bool($route[$option])) self::fail($field.'.'.$option);
            }
            $ignoreAddresses=[];
            if (array_key_exists('ignore_addresses',$route)) {
                $fields[]='ignore_addresses';
                $ignoreAddresses=self::ips($route['ignore_addresses'],$field.'.ignore_addresses',false);
                sort($ignoreAddresses,SORT_STRING);
            }
            self::keys($route,$fields,$field);
            $id=$route['id'];$enabled=$route['enabled'];
            if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id) || isset($routes[$id])) self::fail($field.'.id');
            if (!is_bool($enabled)) self::fail($field.'.enabled');
            if ($enabled && ($route['tcp_443']??false) && $globalSpeedcheck) self::fail($field.'.tcp_443');
            $upstreams=$route['upstreams'];
            if (!is_array($upstreams) || !array_is_list($upstreams) || count($upstreams)>32 || ($enabled && !$upstreams)) self::fail($field.'.upstreams');
            $members=[];
            foreach ($upstreams as $j=>$upstream) {
                if (!is_string($upstream) || !isset($known[$upstream]) || isset($members[$upstream])) self::fail($field.'.upstreams.'.$j);
                $members[$upstream]=true;
            }
            sort($upstreams,SORT_STRING);
            $inputDomains=$route['domains'];
            if (!is_array($inputDomains) || !array_is_list($inputDomains) || count($inputDomains)>self::MAX_CATEGORY_DOMAINS || ($enabled && !$inputDomains)) self::fail($field.'.domains');
            if ($enabled) {
                $assignments+=count($inputDomains);
                if ($assignments>256) self::fail($field.'.domains');
            }
            $domains=[];
            foreach ($inputDomains as $j=>$domain) {
                $path=$field.'.domains.'.$j;
                if (!is_array($domain)) self::fail($path);
                $domain=self::match($domain,$path);
                if ($enabled) foreach ($reserved as $scope) {
                    if (self::scopesOverlap($domain,$scope)) self::fail($path.'.overlap');
                }
                $domains[self::pattern($domain)]=$domain;
            }
            ksort($domains,SORT_STRING);
            if ($enabled) foreach ($domains as $domain) $reserved[]=$domain;
            $routes[$id]=['id'=>$id,'enabled'=>$enabled,'upstreams'=>$upstreams,'domains'=>array_values($domains)];
            foreach (self::CATEGORY_OPTIONS as $option) if ($route[$option]??false) $routes[$id][$option]=true;
            if ($ignoreAddresses) $routes[$id]['ignore_addresses']=$ignoreAddresses;
        }
        ksort($routes,SORT_STRING);
        return array_values($routes);
    }
    public static function normalize(array $input): array
    {
        $keys=['schema_version','upstreams','records'];
        $performance=[];
        if (array_key_exists('performance',$input)) {
            $keys[]='performance';
            $performance=self::performance($input['performance']);
        }
        $hasCategoryRoutes=array_key_exists('category_routes',$input);
        if ($hasCategoryRoutes) $keys[]='category_routes';
        self::keys($input, $keys, 'profile');
        if (strlen(json_encode($input, JSON_THROW_ON_ERROR)) > 65536 || $input['schema_version'] !== 1) self::fail('profile');
        if (!is_array($input['upstreams']) || !array_is_list($input['upstreams']) || count($input['upstreams']) < 1 || count($input['upstreams']) > 32) self::fail('upstreams');
        $servers = []; $ids = []; $default = false; $assignments = 0;
        foreach ($input['upstreams'] as $i => $server) {
            $f = 'upstreams.'.$i;
            if (!is_array($server)) self::fail($f);
            self::keys($server, ['id','label','protocol','address','port','tls_name','url','bootstrap','default','domains'], $f);
            if (!is_string($server['id']) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $server['id']) || isset($ids[$server['id']])) self::fail($f.'.id');
            $ids[$server['id']] = true;
            if (!is_string($server['label']) || !preg_match('//u', $server['label']) || preg_match('/[\x00-\x1f\x7f]/', $server['label']) || preg_match_all('/./us', $server['label']) > 80) self::fail($f.'.label');
            if (!in_array($server['protocol'], ['udp','tcp','dot','doh'], true)) self::fail($f.'.protocol');
            if (!is_int($server['port']) || $server['port'] < 1 || $server['port'] > 65535) self::fail($f.'.port');
            if (!is_bool($server['default'])) self::fail($f.'.default');
            $default = $default || $server['default'];
            $server['bootstrap'] = self::ips($server['bootstrap'], $f.'.bootstrap', false);
            if (is_string($server['address']) && self::isIp($server['address'])) {
                $server['address'] = self::ip($server['address'], $f.'.address');
            } else {
                $server['address'] = self::domain($server['address'], $f.'.address');
                if (!$server['bootstrap']) self::fail($f.'.bootstrap');
            }
            $secure = in_array($server['protocol'], ['dot','doh'], true);
            if ($secure) $server['tls_name'] = self::domain($server['tls_name'], $f.'.tls_name');
            elseif ($server['tls_name'] !== '') self::fail($f.'.tls_name');
            if ($server['protocol'] === 'doh') {
                $url = $server['url'];
                if (!is_string($url) || strlen($url) > 2048 || preg_match('/[^\x21-\x7e]|["\'\\\\#]/', $url)) self::fail($f.'.url');
                $parts = parse_url($url);
                if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) self::fail($f.'.url');
                $host = trim($parts['host'], '[]');
                if (!self::isIp($host)) self::domain($host, $f.'.url');
                if (($parts['port'] ?? 443) !== $server['port']) self::fail($f.'.port');
            } elseif ($server['url'] !== '') self::fail($f.'.url');
            if (!is_array($server['domains']) || !array_is_list($server['domains'])) self::fail($f.'.domains');
            $assignments += count($server['domains']);
            if ($assignments > 256) self::fail('upstreams');
            $domains = [];
            foreach ($server['domains'] as $j => $d) {
                if (!is_array($d)) self::fail($f.'.domains.'.$j);
                $d = self::match($d, $f.'.domains.'.$j);
                $domains[($d['include_subdomains'] ? 'suffix:' : 'exact:').$d['name']] = $d;
            }
            ksort($domains); $server['domains'] = array_values($domains);
            // Stable field order is part of the preview hash, independent of JSON key order.
            $servers[] = array_replace(array_fill_keys(['id','label','protocol','address','port','tls_name','url','bootstrap','default','domains'], null), $server);
        }
        if (!$default) self::fail('upstreams.default');
        if (!is_array($input['records']) || !array_is_list($input['records']) || count($input['records']) > 64) self::fail('records');
        $records = []; $seen = [];
        foreach ($input['records'] as $i => $record) {
            $f = 'records.'.$i;
            if (!is_array($record)) self::fail($f);
            self::keys($record, ['name','include_subdomains','addresses','checked_at'], $f);
            $d = self::match(['name'=>$record['name'], 'include_subdomains'=>$record['include_subdomains']], $f);
            $key = ($d['include_subdomains'] ? 'suffix:' : 'exact:').$d['name'];
            if (isset($seen[$key])) self::fail($f.'.name'); $seen[$key] = true;
            $checked = $record['checked_at'];
            if ($checked !== null && (!is_string($checked) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $checked) || !checkdate((int)substr($checked,5,2),(int)substr($checked,8,2),(int)substr($checked,0,4)))) self::fail($f.'.checked_at');
            $records[] = $d + ['addresses'=>self::ips($record['addresses'], $f.'.addresses', true), 'checked_at'=>$checked];
        }
        $profile=['schema_version'=>1,'upstreams'=>$servers,'records'=>$records];
        if ($performance) $profile['performance']=$performance;
        if ($hasCategoryRoutes) {
            $categoryRoutes=self::categoryRoutes($input['category_routes'],$servers,$records,$assignments,$performance['fastest_ip']??false);
            if ($categoryRoutes) $profile['category_routes']=$categoryRoutes;
        }
        return $profile;
    }
    public static function splitWarmup(array $profile): array
    {
        $profile=self::normalize($profile);
        $names=$profile['performance']['cache_warmup_domains']??[];
        unset($profile['performance']['cache_warmup_domains']);
        return [$profile,$names];
    }
    public static function hash(array $profile): string
    {
        [$base]=self::splitWarmup($profile);
        return self::profileHash($base);
    }
    public static function portableHash(array $profile): string
    { return self::profileHash(self::normalize($profile)); }
    private static function profileHash(array $profile): string
    {
        return hash('sha256',json_encode($profile,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }
    private static function pattern(array $match): string { return ($match['include_subdomains'] ? '' : '-.').$match['name']; }

    private static function categoryRuleGroup(string $id): string
    {
        // Encode all 128 bits within SmartDNS's 31-character group-name limit.
        return 'scope_'.strtr(rtrim(base64_encode(hex2bin($id)),'='),'+/','-_');
    }
    /** Keep SmartDNS's shutdown cleanup inside its own private runtime directory. */
    public static function withPrivateCachePath(string $config, string $privateDirectory): string
    {
        if (!preg_match('~\A/(?:[A-Za-z0-9._-]+/)*[A-Za-z0-9._-]+\z~D',$privateDirectory) ||
            preg_match('~/(?:\.|\.\.)(?:/|$)~',$privateDirectory) ||
            preg_match('/^[ \t]*cache-file(?:[ \t]|$)/mi',$config)) {
            throw new RuntimeException('invalid_configuration');
        }
        $config=rtrim($config,"\n")."\ncache-file ".$privateDirectory."/runtime.cache\n";
        if (strlen($config)>131072) throw new RuntimeException('output_limit');
        return $config;
    }

    public static function render(array $profile, int $port, bool $respectTtl=true): array
    {
        $profile = self::normalize($profile);
        if ($port < 1024 || $port > 65535) self::fail('listen_port');
        $groups = []; $members = []; $answerFilters = [];
        foreach ($profile['upstreams'] as $server) foreach ($server['domains'] as $d) {
            $key = self::pattern($d);
            if (!isset($groups[$key])) $groups[$key] = ['domain'=>$d['name'], 'include_subdomains'=>$d['include_subdomains'], 'servers'=>[]];
            $groups[$key]['servers'][] = $server['id'];
        }
        foreach ($profile['category_routes']??[] as $route) {
            if (!$route['enabled']) continue;
            $group=null;
            if (isset($route['ignore_addresses'])) {
                $group=self::categoryRuleGroup($route['id']);
                $answerFilters[$route['id']]=$group;
            }
            foreach ($route['domains'] as $domain) {
                $key=self::pattern($domain);
                $groups[$key]=['domain'=>$domain['name'],
                    'include_subdomains'=>$domain['include_subdomains'],'servers'=>$route['upstreams']];
                if ($group!==null) $groups[$key]['group']=$group;
            }
        }
        // The bundled OpenWrt 24.10 engine has no scoped rule groups.
        if ($answerFilters && NfqwsPlatform::native()) throw new RuntimeException('unsupported_runtime');
        ksort($groups);
        foreach ($groups as &$g) {
            sort($g['servers']); $g['group'] ??= 'community_'.substr(hash('sha256', implode(',', $g['servers'])), 0, 16);
            foreach ($g['servers'] as $id) $members[$id][$g['group']] = true;
        }
        unset($g);
        $cache=$profile['performance']['cache']??false;
        $cacheSize=$profile['performance']['cache_size']??($cache?256:0);
        $fastest=$profile['performance']['fastest_ip']??false;
        // SmartDNS floors short upstream TTLs even with caching disabled.
        // The NFQWS2 link must have the same expiry semantics in both modes.
        // Release48.4 also needs explicit expiry on cached listeners.
        $listenerOptions=$cache && $respectTtl?' -no-serve-expired':'';
        $lines = ['# Generated by NFQWS2 ASUS Community', 'bind 127.0.0.1:'.$port.$listenerOptions,
            'bind-tcp 127.0.0.1:'.$port.$listenerOptions,
            'cache-size '.$cacheSize, 'cache-persist no', 'serve-expired no', 'prefetch-domain no',
            ...($respectTtl?['rr-ttl-min 0']:[]),
            $fastest?'speed-check-mode tcp:443':'speed-check-mode none',
            $fastest?'response-mode fastest-ip':'response-mode fastest-response', 'dualstack-ip-selection no', 'audit-enable no', 'log-level off',
            'ca-file '.NfqwsPlatform::translate('/opt/etc/ssl/certs/ca-certificates.crt')];
        foreach ($profile['upstreams'] as $s) {
            $directive = ['udp'=>'server', 'tcp'=>'server-tcp', 'dot'=>'server-tls', 'doh'=>'server-https'][$s['protocol']];
            $address = (self::isIp($s['address']) && strlen(inet_pton($s['address'])) === 16) ? '['.$s['address'].']' : $s['address'];
            $line = $directive.' '.($s['protocol'] === 'doh' ? $s['url'] : $address.':'.$s['port']);
            if (in_array($s['protocol'], ['dot','doh'], true)) $line .= ' -host-name '.$s['tls_name'].' -tls-host-verify '.$s['tls_name'];
            foreach (array_keys($members[$s['id']] ?? []) as $group) $line .= ' -group '.$group;
            if (!$s['default']) $line .= ' -exclude-default-group';
            $ips = $s['bootstrap'];
            if (self::isIp($s['address'])) array_unshift($ips, $s['address']);
            // Numeric connection addresses avoid asking the resolver we are configuring
            // to resolve its own upstream. No implicit plaintext bootstrap is added.
            foreach (array_values(array_unique($ips)) as $ip) {
                if (!NfqwsPlatform::native()) { $lines[] = $line.' -host-ip '.$ip; continue; }
                // Release43's -host-ip only adds an internal address rule;
                // without a bootstrap resolver its pending-server path still
                // calls getaddrinfo. Connect directly to the selected numeric
                // endpoint, retaining explicit TLS/HTTP hostname verification.
                $numeric = strlen(inet_pton($ip)) === 16 ? '['.$ip.']' : $ip;
                if ($s['protocol'] === 'doh') {
                    $parts = parse_url($s['url']);
                    $endpoint = 'https://'.$numeric.':'.$s['port'].($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
                } else $endpoint = $numeric.':'.$s['port'];
                $options = substr($line, strlen($directive.' '.($s['protocol'] === 'doh' ? $s['url'] : $address.':'.$s['port'])));
                if ($s['protocol'] === 'doh') $options .= ' -http-host '.$parts['host'];
                $lines[] = $directive.' '.$endpoint.$options;
            }
        }
        foreach ($groups as $key => $g) {
            if (!str_starts_with($g['group'],'scope_')) $lines[] = 'nameserver /'.$key.'/'.$g['group'];
        }
        $overlaps = [];
        foreach ($profile['records'] as $r) {
            $lines[] = 'address /'.self::pattern($r).'/'.implode(',', $r['addresses']);
            foreach ($groups as $g) {
                if ($r['name'] === $g['domain'] || ($g['include_subdomains'] && str_ends_with($r['name'], '.'.$g['domain'])) || ($r['include_subdomains'] && str_ends_with($g['domain'], '.'.$r['name']))) {
                    $overlaps[] = ['record'=>$r['name'], 'dns_domain'=>$g['domain']];
                }
            }
        }
        foreach ($profile['performance']['speedcheck_domains']??[] as $domain) {
            $lines[] = 'domain-rules /'.self::pattern($domain).'/ -speed-check-mode tcp:443 -response-mode fastest-ip';
        }
        $filterLines=[];
        foreach ($profile['category_routes']??[] as $route) {
            if (!$route['enabled']) continue;
            $group=$answerFilters[$route['id']]??null;
            $routeLines=[];
            if ($group!==null) {
                $routeLines[]='group-begin '.$group.' -inherit default';
                foreach ($route['ignore_addresses'] as $address) {
                    $routeLines[]='ignore-ip '.$address.(strlen(inet_pton($address))===4?'/32':'/128');
                }
            }
            foreach ($route['domains'] as $domain) {
                $pattern=self::pattern($domain);
                if ($group!==null) $routeLines[]='group-match -group '.$group.' -domain '.$pattern;
                if ($route['suppress_aaaa']??false) $routeLines[] = 'address /'.$pattern.'/#6';
                if ($route['suppress_https']??false) $routeLines[] = 'https-record /'.$pattern.'/#';
                if ($route['tcp_443']??false) $routeLines[] = 'domain-rules /'.$pattern.'/ -speed-check-mode tcp:443 -response-mode fastest-ip';
            }
            if ($group===null) array_push($lines,...$routeLines);
            else {
                $routeLines[]='group-end';
                array_push($filterLines,...$routeLines);
            }
        }
        array_push($lines,...$filterLines);
        return ['config'=>implode("\n", $lines)."\n", 'groups'=>array_values($groups), 'overlaps'=>$overlaps];
    }
}

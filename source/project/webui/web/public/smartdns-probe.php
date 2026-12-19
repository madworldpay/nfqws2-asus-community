<?php
require_once __DIR__.'/smartdns-profile.php';
require_once __DIR__.'/smartdns-install.php';

final class AsusSmartDnsValidationError extends RuntimeException
{
    public function __construct(string $code, public readonly array $checks=[])
    { parent::__construct($code); }
}

/** Summarize isolated resolver probes for the default group and enabled routes. */
final class NfqwsSmartDnsUpstreamCoverage
{
    /**
     * The caller supplies the normalized profile used in this validation.
     * Group coverage describes answers to the upstream control query only.
     */
    public static function summarize(array $profile, string $hash, array $checks): array
    {
        $groups = ['default' => []];
        foreach ($profile['upstreams'] as $server) {
            if ($server['default']) $groups['default'][] = $server['id'];
        }
        foreach ($profile['category_routes'] ?? [] as $route) {
            if ($route['enabled']) $groups[$route['id']] = $route['upstreams'];
        }

        $outcomes = [];
        foreach ($checks as $check) {
            if (($check['stage'] ?? null) !== 'upstream' ||
                ($check['profile_hash'] ?? null) !== $hash ||
                ($check['name'] ?? null) !== 'example.com' ||
                !is_string($check['server_id'] ?? null)) continue;
            $id = $check['server_id'];
            // Ambiguous observations are unusable. A higher-level candidate
            // timeout may be a budget limit, not a DNS reply from the server.
            if (isset($outcomes[$id])) {
                $outcomes[$id] = 'not_checked';
            } elseif (($check['ok'] ?? null) === true && !isset($check['code'])) {
                $outcomes[$id] = 'answered';
            } elseif (($check['ok'] ?? null) === false &&
                in_array($check['code'] ?? null, ['no_answer', 'no_address'], true)) {
                $outcomes[$id] = 'failed';
            } else {
                $outcomes[$id] = 'not_checked';
            }
        }

        $summary = [];
        foreach ($groups as $id => $servers) {
            $counts = ['answered' => 0, 'failed' => 0, 'not_checked' => 0];
            foreach ($servers as $server) {
                $counts[$outcomes[$server] ?? 'not_checked']++;
            }
            $answered = $counts['answered'] > 0;
            if ($answered) {
                $state = $counts['failed'] > 0 ? 'degraded' : 'available';
            } else {
                $state = $counts['failed'] > 0 && $counts['not_checked'] === 0
                    ? 'no_answer' : 'inconclusive';
            }
            $summary[] = [
                'stage' => 'upstream_group',
                'profile_hash' => $hash,
                'group_id' => (string)$id,
                'name' => 'example.com',
                'ok' => $answered,
                'state' => $state,
                'answered_count' => $counts['answered'],
                'failed_count' => $counts['failed'],
                'not_checked_count' => $counts['not_checked'],
            ];
        }
        return $summary;
    }
}

/**
 * Configuration coordinator. The trusted candidate adapter must run under an
 * independent guardian, own its children, and always stop them in finally.
 * Nothing from HTTP can supply an executable, command, path or adapter.
 */
final class AsusSmartDnsProbe
{
    private const UPSTREAM_CHECK_SECONDS=7;
    private const UPSTREAM_TOTAL_SECONDS=24;
    private const SELECTED_DOMAIN_LIMIT=4;
    private const SELECTED_DOMAIN_SECONDS=14;
    public function __construct(private AsusSmartDnsInstaller $installer, private array $deps=[]) {}
    private function now(): float
    {
        $value=isset($this->deps['uptime']) ? ($this->deps['uptime'])() : (float)explode(' ',file_get_contents('/proc/uptime'))[0];
        if(!is_numeric($value) || !is_finite((float)$value) || $value<0)throw new AsusSmartDnsValidationError('invalid_state');
        return (float)$value;
    }
    private function budget(float $end, array $checks): void
    { if($this->now()>=$end)throw new AsusSmartDnsValidationError('timed_out',$checks); }
    private static function ready(mixed $value, string $type): bool
    {
        if(!is_array($value) || ($value['ok']??null)!==true || ($value['rcode']??null)!==0 || ($value['truncated']??null)!==false || !is_array($value['answers']??null) || !array_is_list($value['answers']) || count($value['answers'])<1 || count($value['answers'])>64)return false;
        foreach($value['answers'] as $address) {
            $packed=is_string($address) && strlen($address)<=45 ? @inet_pton($address) : false;
            if($packed===false || strlen($packed)!==($type==='A'?4:16))return false;
        }
        return true;
    }
    /**
     * Native probe TTLs are optional on older builds. Zero means the address
     * is visible for diagnostics but unusable as a timed observation.
     */
    private static function answerTtls(array $answer): array
    {
        $ttls=$answer['answer_ttl_s']??null;
        if (!is_array($ttls) || !array_is_list($ttls) || count($ttls)!==count($answer['answers'])) return [];
        $out=[];
        foreach ($ttls as $index=>$ttl) {
            if (!is_int($ttl) || $ttl<0 || $ttl>2147483647) return [];
            $address=$answer['answers'][$index];
            $out[$address]=isset($out[$address]) ? min($out[$address],$ttl) : $ttl;
        }
        return $out;
    }

    private static function emptyAnswer(mixed $value): bool
    {
        // Only the trusted native helper can report a parsed, correlated empty
        // NOERROR reply. Timeout, malformed replies, NXDOMAIN and SERVFAIL fail.
        return is_array($value) && ($value['ok']??null)===false && ($value['rcode']??null)===0
            && ($value['truncated']??null)===false && ($value['answers']??null)===[] && ($value['reason']??null)==='no_address';
    }

    private static function familyStatus(mixed $answer, string $type): string
    {
        if (self::ready($answer,$type)) return 'answered';
        if (self::emptyAnswer($answer)) return 'no_address';
        return match($answer['reason']??null) {
            'dns_rcode'=>match($answer['rcode']??null) {2=>'servfail',3=>'nxdomain',5=>'refused',default=>'dns_error'},
            'timeout'=>'timeout','io_failed'=>'io_failed','truncated'=>'truncated',default=>'invalid_response',
        };
    }
    private function candidate(array $profile, array $names, string $stage, ?string $server, string $id, string $hash, string $bundle, float $end, array &$checks): void
    {
        $names=array_values(array_unique($names)); $result=null;
        for($port=16053;$port<=16062;$port++) {
            $this->budget($end,$checks);
            $request=['request_id'=>$id,'profile_hash'=>$hash,'stage'=>$stage,'server_id'=>$server,
                'bundle'=>$bundle,'port'=>$port,'config'=>AsusSmartDnsProfile::render($profile,$port)['config'],
                'names'=>$names,'query_timeout_ms'=>2500,'max_parallel_queries'=>2,'deadline_uptime'=>$end];
            try { $result=($this->deps['candidate'])($request); break; }
            catch(Throwable $e) {
                if($e->getMessage()==='port_busy')continue;
                $code=in_array($e->getMessage(),['timed_out','guard_unavailable','interrupted','output_limit','unsupported_binary','invalid_configuration','insufficient_memory'],true)?$e->getMessage():'dns_validation_failed';
                throw new AsusSmartDnsValidationError($code,$checks);
            }
        }
        if($result===null)throw new AsusSmartDnsValidationError('port_busy',$checks);
        $this->budget($end,$checks);
        if(!is_array($result) || ($result['started']??false)!==true || ($result['syntax_ok']??false)!==true)throw new AsusSmartDnsValidationError('invalid_configuration',$checks);
        $results=$result['results']??null;
        if(!is_array($results) || !array_is_list($results) || count($results)!==count($names)*2)throw new AsusSmartDnsValidationError('dns_validation_failed',$checks);
        $indexed=[];
        foreach($results as $row) {
            if(!is_array($row) || !is_string($row['name']??null) || !in_array($row['name'],$names,true) || !in_array($row['type']??null,['A','AAAA'],true))throw new AsusSmartDnsValidationError('dns_validation_failed',$checks);
            $key=$row['name'].'/'.$row['type'];
            if(isset($indexed[$key]))throw new AsusSmartDnsValidationError('dns_validation_failed',$checks);
            $indexed[$key]=$row;
        }
        foreach($names as $name) {
            $ok=false; $transport=null; $addresses=[]; $ttls=[]; $empty=0; $times=[]; $families=[];
            foreach(['A','AAAA'] as $type) {
                $row=$indexed[$name.'/'.$type]??[]; $udp=$row['udp']??null; $tcp=$row['tcp']??null;
                $fallback=is_array($udp) && ($udp['truncated']??false)===true;
                $answer=$fallback?$tcp:$udp;
                $families[$type]=self::familyStatus($answer,$type);
                if (self::ready($answer,$type)) {
                    $ok=true;
                    $transport=$fallback?'tcp':($transport??'udp');
                    $addresses=array_merge($addresses,$answer['answers']);
                    if ($stage==='profile') $ttls+=self::answerTtls($answer);
                    $ms=$answer['response_ms']??null;
                    if (is_int($ms) && $ms>=0 && $ms<=self::UPSTREAM_CHECK_SECONDS*1000) $times[]=$ms;
                } elseif (self::emptyAnswer($answer) || self::emptyAnswer($udp)) {
                    $empty++; $transport=$transport??'udp';
                }
            }
            $noAddress=!$ok && $empty===2;
            $check=['stage'=>$stage,'server_id'=>$server,'name'=>$name,'ok'=>$ok || ($noAddress && $name!=='example.com'),
                'transport'=>$transport,'family_status'=>$families];
            if ($times) $check['response_ms']=min($times);
            if ($stage==='profile') {
                $check['answers']=array_values(array_unique($addresses));
                $check['profile_hash']=$hash;
                if ($ttls) $check['answer_ttl_s']=$ttls;
            } else {
                $check['profile_hash']=$hash;
                if (!$ok && !$noAddress) $check['code']='no_answer';
            }
            $checks[]=$check+($noAddress?['code'=>'no_address']:[]);
        }
    }

    private function observeSelectedDomains(array $profile, string $id, string $hash, string $bundle, float $end, array &$checks): void
    {
        $rules=$profile['performance']['speedcheck_domains']??[];
        foreach ($profile['category_routes']??[] as $route) {
            if ($route['enabled'] && ($route['tcp_443']??false)) array_push($rules,...$route['domains']);
        }
        $names=array_slice(array_values(array_unique(array_column($rules,'name'))),0,self::SELECTED_DOMAIN_LIMIT);
        if (!$names) return;
        if (in_array('example.com',$names,true)) $checks[0]['selected_domain']=true;
        $names=array_values(array_diff($names,['example.com']));
        if (!$names) return;
        $observed=[];
        try {
            $this->candidate($profile,$names,'profile',null,$id,$hash,$bundle,
                min($end,$this->now()+self::SELECTED_DOMAIN_SECONDS),$observed);
        } catch (AsusSmartDnsValidationError $error) {
            foreach ($names as $name) $observed[]=['stage'=>'profile','server_id'=>null,'name'=>$name,'ok'=>false,
                'transport'=>null,'code'=>$error->getMessage()==='timed_out'?'timed_out':'not_checked'];
        }
        foreach ($observed as $check) $checks[]=$check+['selected_domain'=>true];
    }
    private function observeUpstreams(array $servers,string $id,string $hash,string $bundle,float $end,array &$checks): void
    {
        $allowed=true;
        $end=min($end,$this->now()+self::UPSTREAM_TOTAL_SECONDS);
        foreach ($servers as $server) {
            $check=['stage'=>'upstream','profile_hash'=>$hash,'server_id'=>$server['id'],'name'=>'example.com','ok'=>false,'transport'=>null];
            $now=$this->now();
            if (!$allowed || $end-$now<1) {
                $checks[]=$check+['code'=>'not_checked'];
                continue;
            }
            // Test the configured connection by itself; the running DNS, other
            // resolvers, static replies, domain rules and cache cannot answer.
            $one=$server;
            $one['default']=true;
            $one['domains']=[];
            $profile=['schema_version'=>1,'upstreams'=>[$one],'records'=>[]];
            try {
                $this->candidate($profile,['example.com'],'upstream',$server['id'],$id,$hash,$bundle,
                    min($end,$now+self::UPSTREAM_CHECK_SECONDS),$checks);
            } catch (AsusSmartDnsValidationError $error) {
                $code=$error->getMessage();
                $allowed=!in_array($code,['guard_unavailable','port_busy','interrupted','output_limit','unsupported_binary','insufficient_memory'],true);
                $checks[]=$check+['code'=>$code==='timed_out'?'timed_out':'not_checked'];
            }
        }
    }
    public function validate(array $profile, string $requestId, bool $observations=true): array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$requestId))throw new AsusSmartDnsValidationError('invalid_request');
        $profile=AsusSmartDnsProfile::normalize($profile); $hash=AsusSmartDnsProfile::hash($profile);
        if(!isset($this->deps['candidate']) || !is_callable($this->deps['candidate']))throw new AsusSmartDnsValidationError('guard_unavailable');
        if(!isset($this->deps['baseline']) || !is_callable($this->deps['baseline']))throw new AsusSmartDnsValidationError('baseline_unavailable');
        $baseline=($this->deps['baseline'])();
        if(!is_array($baseline) || !is_string($baseline['hash']??null) || !preg_match('/^[a-f0-9]{64}$/D',$baseline['hash']))throw new AsusSmartDnsValidationError('baseline_unavailable');
        $bundle=isset($this->deps['bundle']) ? ($this->deps['bundle'])() : $this->installer->binaryDirectory();
        $checks=[]; $end=$this->now()+90;
        $render=AsusSmartDnsProfile::render($profile,6054);
        // Check the exact selected configuration under the guarded engine.
        // Network answers are observations, never a resolver admission policy:
        // an unavailable optional DNS must not reject or rewrite the profile.
        // Connection/confirmation still verify the actual router DNS path.
        $this->candidate($profile,['example.com'],'profile',null,$requestId,$hash,$bundle,$end,$checks);
        $this->budget($end,$checks);
        if ($observations) {
            $this->observeSelectedDomains($profile,$requestId,$hash,$bundle,$end,$checks);
            $this->observeUpstreams($profile['upstreams'],$requestId,$hash,$bundle,$end,$checks);
            array_push($checks, ...NfqwsSmartDnsUpstreamCoverage::summarize($profile, $hash, $checks));
        }
        return ['schema_version'=>1,'id'=>bin2hex(random_bytes(16)),'profile_hash'=>$hash,'baseline_hash'=>$baseline['hash'],
            'config'=>$render['config'],'groups'=>$render['groups'],'overlaps'=>$render['overlaps'],'checks'=>$checks,
            'expires_uptime'=>$this->now()+600,'scope'=>'configuration_only','service_success_tested'=>false];
    }
}

<?php
declare(strict_types=1);

require_once '/opt/share/nfqws-asus-web/core-runtime.php';
require_once '/opt/share/nfqws-asus-web/update-lifecycle.php';
require_once '/opt/share/nfqws-asus-web/import-store.php';
require_once __DIR__.'/core-service-lease.php';
require_once __DIR__.'/core-activation.php';
require_once __DIR__.'/core-queue-proof.php';

/** Adapter for S51 while the package and service lifecycle leases are held. */
final class AsusCoreService
{
    private const RUN = '/tmp/nfqws2-asus';
    private const INIT = '/opt/etc/init.d/S51nfqws2';
    private const CONFIG_LIMIT = 8388608;
    private const COMMAND_LIMIT = 131072;
    private AsusCoreActivation $activation;
    private AsusCoreQueueProof $queue;

    public function __construct(private AsusCoreSelection $selection, AsusCoreTransitionJournal $journal)
    {
        $this->queue = new AsusCoreQueueProof();
        $this->activation = new AsusCoreActivation($journal, [
            'observe'=>$this->observe(...), 'verify'=>$this->verifyTarget(...),
            'stop'=>$this->stop(...), 'select'=>$this->select(...), 'start'=>$this->start(...),
        ]);
    }

    public function activate(?string $id): array
    {
        AsusCoreServiceLease::assertNoOpkgWriter();
        return (new AsusImportStore())->locked(fn()=>$this->activation->activate($id));
    }

    public function recover(): array
    {
        AsusCoreServiceLease::assertNoOpkgWriter();
        return (new AsusImportStore())->locked(fn()=>$this->activation->recover());
    }

    private function observe(?array $checkpoint=null): array
    {
        AsusCoreServiceLease::assertHeld();
        $selection = $this->selection->status();
        $boot = AsusUpdateStore::boot();
        $config = self::stateFile('runtime.conf', self::CONFIG_LIMIT);
        $process = $this->process();
        $queue = $checkpoint['queue'] ?? $process['queue'] ?? null;
        $service = 'unverified';
        $fingerprint = null;
        if ($queue !== null) {
            if ($process === null && $this->queue->queueFree($queue)) {
                $service = 'stopped';
            } elseif ($process !== null && $process['queue'] === $queue && $this->owns($process) &&
                NfqwsPlatform::run([self::INIT,'status'],8,[],4096)['status'] === 0 &&
                $this->process() === $process) {
                $service = 'running';
                $fingerprint = hash('sha256', json_encode($process,JSON_THROW_ON_ERROR));
            }
        }
        return ['boot'=>$boot,'selection'=>$selection,'service'=>$service,'queue'=>$queue,
            'config_sha256'=>$config === null ? null : hash('sha256',$config),'process_fingerprint'=>$fingerprint];
    }

    /** Preserve S51's effective argv, including its selected WAN and stock resources. */
    private function verifyTarget(?string $id,array $before): bool
    {
        if ($this->observe() !== $before || $before['service'] !== 'running') return false;
        $candidate = $this->selection->candidateExecutable($id);
        $process = $this->process();
        if ($process === null || hash('sha256',json_encode($process,JSON_THROW_ON_ERROR)) !== $before['process_fingerprint']) {
            return false;
        }
        $result = NfqwsPlatform::run([$candidate,'--dry-run',...$process['arguments']],12,[],65536);
        if ($result['status'] !== 0 || !in_array('command line parameters verified',$result['output'],true)) return false;
        return $this->selection->candidateExecutable($id) === $candidate;
    }

    private function stop(array $before): void
    {
        if ($before['service'] !== 'running' || $this->observe($before) !== $before) {
            throw new RuntimeException('core_runtime_changed');
        }
        $this->runChild('core-stop-process',$before['process_fingerprint']);
    }

    private function start(array $before): void
    {
        if ($before['service'] !== 'stopped' || $before['config_sha256'] === null ||
            $this->observe($before) !== $before) {
            throw new RuntimeException('core_runtime_changed');
        }
        $this->runChild('core-start-process');
    }

    private function select(array $from,?string $to): void
    {
        $stopped = function () use ($from): bool {
            AsusCoreServiceLease::assertHeld();
            $record = AsusCoreRuntime::transitionJournal()?->read();
            return $record !== null && $this->selection->status() === $from &&
                $this->observe($record)['service'] === 'stopped';
        };
        $this->selection->commitStopped($from['generation'],$to,$stopped);
    }

    private function runChild(string $action,string ...$args): void
    {
        AsusCoreServiceLease::assertHeld();
        $until = hrtime(true) + 35_000_000_000;
        $result = NfqwsPlatform::run([self::INIT,$action,...$args],35,[],32768);
        if ($result['status'] !== 0) {
            if (hrtime(true) >= $until) throw new RuntimeException('core_service_timeout');
            $reasons = [
                'ASUS NFQWS2: Could not verify the selected NFQWS2 core or its running process.'=>'core_service_prepare_failed',
                'ASUS NFQWS2: Daemon failed to start'=>'core_daemon_not_ready',
                'ASUS NFQWS2: Firewall setup failed'=>'core_firewall_apply_failed',
                'ASUS NFQWS2: Could not record the selected core process'=>'core_process_record_failed',
            ];
            $reason = in_array($result['status'], [126, 127], true) ? 'core_service_launch_failed' : 'core_service_action_failed';
            foreach ($result['output'] as $line) {
                if (isset($reasons[$line])) {
                    $reason = $reasons[$line];
                    break;
                }
            }
            throw new RuntimeException($reason);
        }
    }

    private function owns(array $process): bool
    {
        $expected = $this->selection->executable();
        return $process['executable'] === $expected &&
            @hash_file('sha256',$expected) === $process['sha256'] &&
            $this->queue->owns($process['queue'],$process['identity']['pid'],$expected);
    }

    public function proveProcess(string $fingerprint): void
    {
        AsusCoreServiceLease::assertHeld();
        $process = $this->process();
        if ($process === null || !$this->owns($process) ||
            hash('sha256',json_encode($process,JSON_THROW_ON_ERROR)) !== $fingerprint ||
            $this->process() !== $process) throw new RuntimeException('core_runtime_changed');
    }

    private function process(): ?array
    {
        $raw = self::stateFile('pid',64);
        if ($raw === null) return null;
        $value = trim($raw);
        if (!preg_match('/^[1-9][0-9]{0,8}$/D',$value) || (int)$value < 2) throw new RuntimeException('core_runtime_unverified');
        $pid = (int)$value;
        clearstatcache(true,'/proc/'.$pid);
        if (@lstat('/proc/'.$pid) === false) return null;
        $identity = AsusUpdateLifecycle::identity($pid);
        $args = @file_get_contents('/proc/'.$pid.'/cmdline',false,null,0,self::COMMAND_LIMIT+1);
        if ($identity === null || !is_string($args) || $args === '' || strlen($args)>self::COMMAND_LIMIT ||
            !str_ends_with($args,"\0") || !AsusUpdateLifecycle::alive($identity)) {
            throw new RuntimeException('core_runtime_unverified');
        }
        $arguments = explode("\0",substr($args,0,-1));
        $invoked = array_shift($arguments);
        if (array_shift($arguments) !== '--daemon' || array_shift($arguments) !== '--pidfile='.self::RUN.'/pid' ||
            !is_string($invoked) || realpath($invoked) !== $identity['exe']) throw new RuntimeException('core_runtime_unverified');
        $queues = preg_grep('/^--qnum(?:=|$)/D',$arguments);
        if (count($queues) !== 1 || !preg_match('/^--qnum=([1-9][0-9]{0,4})$/D',(string)reset($queues),$m) ||
            (int)$m[1]>65535 || preg_grep('/^--(?:daemon|pidfile|dry-run)(?:=|$)/D',$arguments)) {
            throw new RuntimeException('core_runtime_unverified');
        }
        $sha = @hash_file('sha256','/proc/'.$pid.'/exe');
        if (!is_string($sha) || !AsusUpdateLifecycle::alive($identity)) throw new RuntimeException('core_runtime_unverified');
        return ['identity'=>$identity,'executable'=>$identity['exe'],'sha256'=>$sha,'queue'=>(int)$m[1],'arguments'=>$arguments];
    }

    private static function stateFile(string $name,int $limit): ?string
    {
        $path = self::RUN.'/'.$name;
        clearstatcache(true,$path);
        if (@lstat($path) === false) return null;
        $path = NfqwsPlatform::guardFile(self::RUN,$name);
        $file = @lstat($path);
        if ($file === false) throw new RuntimeException('core_runtime_unverified');
        if ($file['uid'] !== 0 || ($file['mode'] & 0177777)!==0100600 || $file['size']>$limit) {
            throw new RuntimeException('core_runtime_unverified');
        }
        $stream = @fopen($path,'rbe');
        if ($stream === false) throw new RuntimeException('core_runtime_unverified');
        $fields = array_flip(['dev','ino','mode','uid','gid','nlink','size','mtime','ctime']);
        $expected = array_intersect_key($file,$fields);
        try {
            $opened = fstat($stream);
            if ($opened === false || array_intersect_key($opened,$fields)!==$expected) {
                throw new RuntimeException('core_runtime_unverified');
            }
            $data = stream_get_contents($stream,$limit+1);
            clearstatcache(true,$path);
            $after = @lstat($path);
            if (!is_string($data) || strlen($data)!==$file['size'] || $after===false ||
                array_intersect_key($after,$fields)!==$expected) throw new RuntimeException('core_runtime_unverified');
            return $data;
        } finally {
            fclose($stream);
        }
    }

    /** A raw opkg hook fences an in-flight switch before changing DNS or packages. */
    public static function guardPackage(): void
    {
        $path = AsusCoreServiceLease::controlLock();
        $mask = umask(0077);
        try { $lease = @fopen($path,'c+be'); }
        finally { umask($mask); }
        if ($lease === false) throw new RuntimeException('core_runtime_unverified');
        try {
            clearstatcache(true,$path);
            $locked = fstat($lease);
            $named = @lstat($path);
            if ($locked === false || $named === false || $locked['dev']!==$named['dev'] ||
                $locked['ino']!==$named['ino'] || $named['uid']!==0 || $named['nlink']!==1 ||
                ($named['mode'] & 0177777)!==0100600) throw new RuntimeException('core_runtime_unverified');
            if (!flock($lease,LOCK_EX|LOCK_NB) || AsusCoreRuntime::hasPendingTransition()) {
                throw new RuntimeException('core_transition_pending');
            }
        } finally {
            fclose($lease);
        }
    }
}

if (!in_array(PHP_SAPI,['cli','cgi-fcgi'],true) || isset($_SERVER['REQUEST_METHOD']) ||
    !preg_match('/^Uid:[\t ]+0[\t ]+0[\t ]+0[\t ]+0[\t ]*$/m',(string)@file_get_contents('/proc/self/status'))) exit(2);
try {
    $args = array_slice($argv,1);
    if ($args === ['pending']) exit(AsusCoreRuntime::hasPendingTransition()?0:1);
    if ($args === ['guard-package']) { AsusCoreService::guardPackage(); exit(0); }
    if ($args === ['lock-path']) { echo AsusCoreServiceLease::controlLock(),"\n"; exit(0); }
    AsusCoreServiceLease::assertHeld();
    if ($args === ['prove-lease']) exit(0);
    if ($args === ['recover'] && !AsusCoreRuntime::hasPendingTransition()) exit(0);
    $selection = AsusCoreRuntime::selection(AsusCoreServiceLease::assertHeld(...));
    $journal = AsusCoreRuntime::transitionJournal();
    if ($selection === null || $journal === null) throw new RuntimeException('invalid_core_environment');
    $service = new AsusCoreService($selection,$journal);
    if (count($args) === 2 && $args[0] === 'prove-process') { $service->proveProcess($args[1]); exit(0); }
    if ($args === ['recover']) $result = $service->recover();
    elseif (count($args) === 2 && $args[0] === 'activate') $result = $service->activate($args[1] === 'factory' ? null : $args[1]);
    else exit(2);
    echo json_encode($result,JSON_THROW_ON_ERROR),"\n";
    exit(empty($result['activation_failed'])?0:1);
} catch (Throwable $error) {
    $code = $error->getMessage();
    file_put_contents('php://stderr',preg_match('/^[a-z0-9_]{1,64}$/D',$code)?$code."\n":"core_service_failed\n");
    exit(2);
}

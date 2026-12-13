<?php
declare(strict_types=1);

require_once __DIR__.'/../asus/core-component/core-activation.php';

function assertCore(bool $success, string $test): void
{
    if (!$success) throw new RuntimeException($test);
}

function rejects(callable $fn, string $reason): void
{
    try { $fn(); }
    catch (RuntimeException $error) {
        assertCore($error->getMessage() === $reason, 'Unexpected failure '.$error->getMessage());
        return;
    }
    throw new RuntimeException('Unexpected acceptance of '.$reason);
}

$base = $argv[1];
$owner = (int)$argv[2];
$boot = '12345678-9abc-4def-8123-456789abcdef';
$target = str_repeat('a',64);
$original = ['generation'=>0,'active'=>null,'previous'=>null];
$selected = ['generation'=>1,'active'=>$target,'previous'=>null];
$restored = ['generation'=>2,'active'=>null,'previous'=>$target];
$state = ['boot'=>$boot,'selection'=>$original,'service'=>'running','queue'=>300,
    'config_sha256'=>str_repeat('c',64),'process_fingerprint'=>str_repeat('e',64)];
$record = ['schema'=>1,'boot'=>$boot,'queue'=>$state['queue'],'config_sha256'=>$state['config_sha256'],
    'selection'=>$original,'target'=>$target];

function exercise(string $name, array $state, ?array $interrupted=null, ?string $fail=null): array
{
    global $base,$owner;
    $root = $base.'/'.$name;
    mkdir($root,0700);
    $journal = new AsusCoreTransitionJournal($root,$owner);
    if ($interrupted !== null) $journal->begin($interrupted);
    $events = [];
    $runtime = [
        'observe'=>function() use (&$state): array { return $state; },
        'verify'=>function(?string $target,array $view) use (&$state,&$events,$journal,$fail): bool {
            assertCore($journal->read() === null, 'Preflight must precede the journal');
            $events[]='verify';
            if ($fail === 'process') $state['process_fingerprint'] = str_repeat('f',64);
            return $fail !== 'verify';
        },
        'stop'=>function(array $view) use (&$state,&$events,$journal): void {
            assertCore($state === $view && $journal->read() !== null, 'Stop needs a durable matching record');
            $events[]='stop';
            $state['service']='stopped';
            $state['process_fingerprint']=null;
        },
        'select'=>function(array $from,?string $to) use (&$state,&$events,$journal): void {
            assertCore($from === $state['selection'] && $state['service'] === 'stopped' &&
                $journal->read() !== null, 'Selection requires a stopped matching generation');
            $state['selection']=['generation'=>$from['generation']+1,'active'=>$to,'previous'=>$from['active']];
            $events[]=$to===null?'restore':'select';
        },
        'start'=>function(array $view) use (&$state,&$events,&$fail): void {
            assertCore($state === $view && $state['service'] === 'stopped', 'Start requires the observed state');
            $events[]='start';
            if ($fail === 'candidate' && $state['selection']['active'] !== null) {
                $fail = null;
                throw new RuntimeException('synthetic_start_failed');
            }
            if ($fail === 'restored' && $state['selection']['active'] === null) {
                $fail = null;
                throw new RuntimeException('synthetic_restore_failed');
            }
            $state['service'] = 'running';
            $state['process_fingerprint'] = hash('sha256','service '.$state['selection']['generation']);
        },
    ];
    $controller = new AsusCoreActivation($journal,$runtime);
    $snapshot = function() use (&$state,&$events): array { return [$state,$events]; };
    return [$controller,$journal,$snapshot];
}

[$op,$journal,$snapshot] = exercise('activate',$state);
assertCore($op->activate($target) === ['state'=>'activated'], 'Activation outcome');
[$view,$events] = $snapshot();
assertCore($view['selection'] === $selected && $events === ['verify','stop','select','start'], 'Activation order');
assertCore($op->recover() === ['state'=>'idle'] && $journal->read() === null, 'Activation clears its record');

[$op,$journal,$snapshot] = exercise('failed-start',$state,null,'candidate');
assertCore($op->activate($target) === ['state'=>'rolled_back','start_on_boot'=>false,'activation_failed'=>true,
    'failure_phase'=>'start','failure_code'=>'core_activation_failed'],
    'A failed start restores its predecessor');
[$view,$events] = $snapshot();
assertCore($view['selection'] === $restored && $view['service'] === 'running' &&
    $events === ['verify','stop','select','start','restore','start'], 'Rollback restarts the previous service');
assertCore($journal->read() === null, 'A verified rollback clears its record');

[$op,$journal,$snapshot] = exercise('interrupted-before-stop',$state,$record);
assertCore($op->recover() === ['state'=>'rolled_back','start_on_boot'=>false] && $journal->read() === null,
    'Recovery leaves the still-running original alone');
assertCore($snapshot() === [$state,[]], 'An interruption before stop leaves the running service intact');

[$op,$journal] = exercise('interrupted-after-select',array_replace($state,
    ['selection'=>$selected,'service'=>'stopped','process_fingerprint'=>null]),$record);
assertCore($op->recover() === ['state'=>'rolled_back','start_on_boot'=>false] && $journal->read() === null,
    'Recovery restarts the previous selection after an interruption');

[$op,$journal] = exercise('repeated-recovery',array_replace($state,
    ['selection'=>$restored,'service'=>'stopped','process_fingerprint'=>null]),$record,'restored');
rejects(fn()=>$op->recover(),'synthetic_restore_failed');
assertCore($journal->read() === $record, 'An unfinished rollback keeps its record');
assertCore($op->recover() === ['state'=>'rolled_back','start_on_boot'=>false] && $journal->read() === null,
    'Recovery retries the restored selection without selecting twice');

[$op,$journal,$snapshot] = exercise('later-boot',array_replace($state,
    ['boot'=>'99999999-9abc-4def-8123-456789abcdef','selection'=>$selected,'service'=>'stopped',
        'queue'=>null,'config_sha256'=>null,'process_fingerprint'=>null]),$record);
assertCore($op->recover() === ['state'=>'rolled_back','start_on_boot'=>true] && $journal->read() === null,
    'New boot restores selection and defers ordinary startup to S51');
[$view,$events] = $snapshot();
assertCore($view['service'] === 'stopped' && $events === ['restore'], 'Recovery only restores the selector after a reboot');

[$op,$journal] = exercise('unknown-queue-owner',array_replace($state,
    ['selection'=>$selected,'service'=>'unverified','process_fingerprint'=>null]),$record);
rejects(fn()=>$op->recover(),'core_runtime_unverified');
assertCore($journal->read() === $record, 'Never discard a record for an unknown queue owner');

[$op,$journal] = exercise('foreign-selection',array_replace($state,
    ['selection'=>['generation'=>1,'active'=>str_repeat('b',64),'previous'=>null]]),$record);
rejects(fn()=>$op->recover(),'core_selection_conflict');
assertCore($journal->read() === $record, 'Never replace a different selection');

[$op,$journal] = exercise('changed-config',array_replace($state,
    ['config_sha256'=>str_repeat('d',64)]),$record);
rejects(fn()=>$op->recover(),'core_runtime_changed');
rejects(fn()=>$op->activate($target),'core_transition_pending');
assertCore($journal->read() === $record, 'A changed runtime config blocks mutation and replay');

foreach (['verify'=>'incompatible_core','process'=>'core_runtime_changed'] as $fault=>$reason) {
    [$op,$journal,$snapshot] = exercise('before-'.$fault,$state,null,$fault);
    rejects(fn()=>$op->activate($target),$reason);
    [$view,$events] = $snapshot();
    assertCore($journal->read() === null && $view['service'] === 'running' &&
        $events === ['verify'], 'Reject an incompatible target or changed process before stopping');
}

$runningAlternate = array_replace($state, ['selection'=>[
    'generation'=>4,'active'=>$target,'previous'=>str_repeat('b',64),
]]);
[$op,$journal,$snapshot] = exercise('choose-factory',$runningAlternate);
assertCore($op->activate(null) === ['state'=>'activated'], 'Activate the verified factory core');
[$view,$events] = $snapshot();
assertCore($view['selection'] === ['generation'=>5,'active'=>null,'previous'=>$target] &&
    $view['service'] === 'running' && $events === ['verify','stop','restore','start'] &&
    $journal->read() === null, 'Factory selection is independent of the previous alternate');

[$op,$journal,$snapshot] = exercise('failed-factory-start',$runningAlternate,null,'restored');
assertCore($op->activate(null) === ['state'=>'rolled_back','start_on_boot'=>false,'activation_failed'=>true,
    'failure_phase'=>'start','failure_code'=>'core_activation_failed'],
    'A failed factory start restores the running alternate');
[$view,$events] = $snapshot();
assertCore($view['selection'] === ['generation'=>6,'active'=>$target,'previous'=>null] &&
    $view['service'] === 'running' && $events === ['verify','stop','restore','start','select','start'] &&
    $journal->read() === null, 'Factory rollback retains the alternate until it runs again');

[$op,$journal,$snapshot] = exercise('factory-already-running',$state);
rejects(fn()=>$op->activate(null),'core_already_selected');
assertCore($snapshot() === [$state,[]] && $journal->read() === null, 'Do not restart the active factory core');

echo "Core activation and recovery assertions passed\n";

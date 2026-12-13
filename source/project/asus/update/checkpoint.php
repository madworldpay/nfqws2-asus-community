<?php
// Private Entware maintenance entry. It never invokes a package manager.
if (!in_array(PHP_SAPI, ['cli', 'cgi-fcgi'], true) || isset($_SERVER['REQUEST_METHOD']) ||
    getenv('REQUEST_METHOD') !== false || getenv('FCGI_ROLE') !== false) {
    exit(2);
}

$arguments = array_slice($argv ?? [], 1);
if (($arguments[0] ?? null) === '--') array_shift($arguments);
$command = $arguments[0] ?? null;
$reconcile = $command === 'reconcile' && count($arguments) === 2 && preg_match('/^[a-f0-9]{32}$/D', $arguments[1]) === 1;
if (!$reconcile && (count($arguments) !== 1 || !in_array($command, ['pin', 'status', 'preflight'], true))) {
    echo "{\"code\":\"invalid_request\"}\n";
    exit(2);
}
$process = @file_get_contents('/proc/self/status');
if (!is_string($process) || !preg_match('/^Uid:[\t ]+0[\t ]+0[\t ]+0[\t ]+0[\t ]*$/m', $process)) {
    echo "{\"code\":\"auth_required\"}\n";
    exit(2);
}

try {
    require_once '/opt/share/nfqws-asus-web/update-checkpoint.php';
    $store = new AsusUpdateStore();
    $checkpoint = new AsusUpdateCheckpoint($store);
    if ($reconcile) {
        set_time_limit(0);
        $state = $checkpoint->reconcilePrepared(new AsusUpdatePrepare($store), $arguments[1]) ? 'published' : 'skipped';
        echo json_encode(['schema'=>1,'state'=>$state], JSON_THROW_ON_ERROR)."\n";
        exit(0);
    }
    $entry = match ($command) {
        'pin' => $checkpoint->pinLatestSuccessful(new AsusUpdatePrepare($store)),
        'status' => $checkpoint->current(),
        'preflight' => $checkpoint->preflight(new AsusUpdatePrepare($store)),
    };
    $state = match ($command) {
        'status' => $entry === null ? 'empty' : 'present',
        'pin' => 'pinned',
        'preflight' => 'preflight_passed',
    };
    $fields = ['source_operation', 'previous_version', 'installed_version', 'architecture'];
    echo json_encode(['schema'=>1, 'state'=>$state, 'restore_available'=>false,
        'checkpoint'=>$entry === null ? null : array_intersect_key($entry, array_flip($fields))], JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    $known = ['busy', 'dependency_change', 'insufficient_space', 'invalid_state', 'pending_packages',
        'rollback_failed', 'rollback_unavailable', 'settings_changed', 'unsupported_abi',
        'unsupported_runtime', 'unsupported_version', 'version_mismatch'];
    $code = in_array($error->getMessage(), $known, true) ? $error->getMessage() : 'invalid_state';
    echo json_encode(['schema'=>1, 'state'=>'refused', 'restore_available'=>false, 'code'=>$code], JSON_THROW_ON_ERROR)."\n";
    exit(1);
}

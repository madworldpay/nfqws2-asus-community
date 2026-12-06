<?php
require_once __DIR__.'/live-ack.php';
require_once __DIR__.'/live-commit.php';

/** Complete one already authorized live edit while the caller owns the
 * update and configuration leases. Native state is read outside its lock
 * until the acknowledgement publisher acquires that lock itself. */
final class AsusSmartDnsLiveWorker
{
    public function __construct(
        private AsusSmartDnsStore $store,
        private AsusSmartDnsLiveResult $results,
        private AsusSmartDnsLiveCommit $commit,
        private AsusSmartDnsLiveAck $acks,
        private Closure $nativeState,
    ) {}

    public function finish(): ?array
    {
        $view = $this->store->view();
        $operation = $view['live_operation'];
        if (!in_array($operation['state'] ?? null, ['applying', 'applied', 'rolled_back'], true)) return null;

        $job = $view['job'];
        $request = $operation['request_id'];
        $guard = $job['request_id'] ?? null;
        $native = ($this->nativeState)();
        $boot = $native['boot_id'] ?? null;
        if (($job['state'] ?? null) !== 'confirmed' || !is_string($guard) || !is_string($boot) ||
            ($native['schema'] ?? null) !== '2' || ($native['phase'] ?? null) !== 'confirmed' ||
            ($native['request_id'] ?? null) !== $guard) throw new RuntimeException('stale_state');

        $claim = $this->acks->readClaimed($boot, $guard, $request);
        if ($claim === null) return null;
        if ($claim['active_profile_hash'] !== $operation['active_profile_hash'] ||
            $claim['profile_hash'] !== $operation['profile_hash']) throw new RuntimeException('stale_state');

        $claimSha = $claim['claim_sha256'];
        if ($this->results->read($boot, $guard, $request, $claimSha) === null) return null;
        $ack = $this->commit->reconcile($boot, $guard, $request, $claimSha, $this->nativeState);
        $this->acks->publish($ack, $claim, $this->nativeState);
        $finished = $this->store->liveOperation();
        if (($finished['request_id'] ?? null) !== $request ||
            !in_array($finished['state'], ['applied', 'rolled_back'], true)) throw new RuntimeException('stale_state');
        return $finished;
    }
}

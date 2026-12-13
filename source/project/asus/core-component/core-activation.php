<?php
declare(strict_types=1);

require_once __DIR__.'/core-transition-journal.php';

/**
 * Coordinates the selection and running-service checkpoint under the caller's
 * package and core leases. The runtime adapter owns process and queue proofs.
 */
final class AsusCoreActivation
{
    /**
     * observe receives a checkpoint during recovery and reports boot,
     * selection, service, queue, config_sha256 and process_fingerprint.
     * running requires verified executable and queue ownership; stopped
     * requires the service and its queue to have cleared.
     */
    public function __construct(private AsusCoreTransitionJournal $journal, private array $runtime) {}

    public function activate(?string $target): array
    {
        if ($target !== null && !self::digest($target)) throw new RuntimeException('invalid_core_input');
        if ($this->journal->read() !== null) throw new RuntimeException('core_transition_pending');

        $before = $this->observe();
        if ($before['service'] !== 'running' || $before['queue'] === null ||
            $before['config_sha256'] === null) {
            throw new RuntimeException('core_runtime_unverified');
        }
        if ($before['selection']['active'] === $target) throw new RuntimeException('core_already_selected');

        if (($this->runtime['verify'])($target, $before) !== true) {
            throw new RuntimeException('incompatible_core');
        }
        if ($this->observe() !== $before) throw new RuntimeException('core_runtime_changed');

        $record = [
            'schema'=>1, 'boot'=>$before['boot'], 'queue'=>$before['queue'],
            'config_sha256'=>$before['config_sha256'], 'selection'=>$before['selection'],
            'target'=>$target,
        ];
        $this->journal->begin($record);

        $phase = 'stop';
        try {
            ($this->runtime['stop'])($before);
            $phase = 'verify_stopped';
            $this->expect($record, 'original', 'stopped');
            $phase = 'select';
            ($this->runtime['select'])($before['selection'], $target);
            $phase = 'verify_selected';
            $selected = $this->expect($record, 'target', 'stopped');
            $phase = 'start';
            ($this->runtime['start'])($selected);
            $phase = 'verify_started';
            $this->expect($record, 'target', 'running');
        } catch (Throwable $failure) {
            $code = $failure->getMessage();
            if (!($failure instanceof RuntimeException) || !in_array($code, [
                'core_runtime_changed', 'core_runtime_unverified', 'core_selection_conflict',
                'core_service_action_failed', 'core_service_launch_failed', 'core_service_prepare_failed',
                'core_daemon_not_ready', 'core_firewall_apply_failed', 'core_process_record_failed',
                'core_service_timeout',
                'factory_core_changed', 'stale_core_generation', 'unsafe_core_path',
            ], true)) $code = 'core_activation_failed';
            return $this->recoverRecord($record) + [
                'activation_failed'=>true, 'failure_phase'=>$phase, 'failure_code'=>$code,
            ];
        }

        $this->journal->clear($record);
        return ['state'=>'activated'];
    }

    public function recover(): array
    {
        $record = $this->journal->read();
        return $record === null ? ['state'=>'idle'] : $this->recoverRecord($record);
    }

    private function recoverRecord(array $record): array
    {
        $observed = $this->observe($record);
        $sameBoot = $observed['boot'] === $record['boot'];
        $phase = self::selectionPhase($record, $observed['selection']);
        if ($observed['service'] === 'unverified' ||
            (!$sameBoot && $observed['service'] !== 'stopped')) {
            throw new RuntimeException('core_runtime_unverified');
        }
        if ($sameBoot) self::checkContext($record, $observed);

        if ($phase === 'target') {
            if ($observed['service'] === 'running') ($this->runtime['stop'])($observed);
            $observed = $this->expect($record, 'target', 'stopped', $sameBoot);
            ($this->runtime['select'])($observed['selection'], $record['selection']['active']);
            $observed = $this->expect($record, 'restored', 'stopped', $sameBoot);
            $phase = 'restored';
        }
        if ($sameBoot && $observed['service'] === 'stopped') {
            ($this->runtime['start'])($observed);
            $this->expect($record, $phase, 'running');
        }

        $this->journal->clear($record);
        return ['state'=>'rolled_back', 'start_on_boot'=>!$sameBoot];
    }

    private function expect(array $record, string $phase, string $service, bool $sameBoot=true): array
    {
        $observed = $this->observe($record);
        if (self::selectionPhase($record, $observed['selection']) !== $phase ||
            ($observed['boot'] === $record['boot']) !== $sameBoot ||
            $observed['service'] !== $service) {
            throw new RuntimeException('core_runtime_changed');
        }
        if ($sameBoot) self::checkContext($record, $observed);
        return $observed;
    }

    private static function selectionPhase(array $record, array $selection): string
    {
        $original = $record['selection'];
        if ($selection === $original) return 'original';
        if ($selection === ['generation'=>$original['generation']+1,
            'active'=>$record['target'], 'previous'=>$original['active']]) return 'target';
        if ($selection === ['generation'=>$original['generation']+2,
            'active'=>$original['active'], 'previous'=>$record['target']]) return 'restored';
        throw new RuntimeException('core_selection_conflict');
    }

    private static function checkContext(array $record, array $observed): void
    {
        if ($observed['queue'] !== $record['queue'] ||
            $observed['config_sha256'] !== $record['config_sha256']) {
            throw new RuntimeException('core_runtime_changed');
        }
    }

    private function observe(?array $checkpoint=null): array
    {
        $state = ($this->runtime['observe'])($checkpoint);
        if (!is_array($state) || count($state) !== 6 ||
            !is_string($state['boot'] ?? null) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $state['boot']) ||
            !in_array($state['service'] ?? null, ['running','stopped','unverified'], true) ||
            !array_key_exists('queue',$state) || ($state['queue'] !== null &&
                (!is_int($state['queue']) || $state['queue'] < 1 || $state['queue'] > 65535)) ||
            !array_key_exists('config_sha256',$state) ||
            ($state['config_sha256'] !== null && !self::digest($state['config_sha256'])) ||
            !array_key_exists('process_fingerprint',$state) ||
            ($state['service'] === 'running' ? !self::digest($state['process_fingerprint']) :
                $state['process_fingerprint'] !== null) ||
            !self::selection($state['selection'] ?? null)) {
            throw new RuntimeException('core_runtime_unverified');
        }
        return $state;
    }

    private static function selection(mixed $value): bool
    {
        if (!is_array($value) || array_keys($value) !== ['generation','active','previous'] ||
            !is_int($value['generation']) || $value['generation'] < 0 ||
            ($value['active'] !== null && !self::digest($value['active'])) ||
            ($value['previous'] !== null && !self::digest($value['previous']))) return false;
        if ($value['generation'] === 0) return $value['active'] === null && $value['previous'] === null;
        return $value['active'] !== $value['previous'];
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }
}

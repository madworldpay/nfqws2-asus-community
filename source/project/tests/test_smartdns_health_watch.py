"""Exercise the ASUS guardian's idle health policy with a controlled clock."""

from pathlib import Path
import subprocess
import tempfile
import unittest


SOURCE = Path(__file__).resolve().parents[1] / 'asus' / 'smartdns'
RUNTIME_ID = 'b' * 32

HARNESS = r'''
set -e
source=$1
slj_root=$2;sd_root=$2
. "$source/live-leases.sh"
. "$source/live-probes.sh"
. "$slj_root/live-watch.sh"

sd_boot_id=local-boot
sd_runtime_request_id=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
sd_runtime_port=6055;sd_runtime_pid=104;sd_runtime_ticks=15
sd_profile_hash=profile;sd_runtime_exe=/fixture/smartdns
sd_runtime_pointer=owned;sd_hook=$slj_root/hook
slr_directory=$slj_root;frontend=firmware
slg_guard_current() { [ "$1:$2" = guardian:local-boot ]; }
sd_runtime_alive() { return 0; }
sd_live_forward_port() { printf '%s\n' "$sd_runtime_port"; }
slr_pointer() { printf '%s\n' owned; }
slr_frontend() { [ "$frontend" != foreign ] && printf '%s\n' "$frontend"; }
slj_stat() { printf '%s\n' hook-generation; }
sd_protected() { return 0; }
slg_health_engine() { printf '%s\n' listening; }
slc_nonce() { printf '%s\n' 0123456789abcdef; }
slg_try_leases() {
    [ "${busy:-0}" = 0 ] && exec 6</dev/null 8</dev/null 9</dev/null
}
slc_run_probe() {
    printf '%s %s %s\n' "$1" "$2" "$4" >> "$slj_root/probes"
    if [ "${failed_probe:-}" = "$1:$4" ]; then
        if [ -n "${finished_at:-}" ]; then printf '%s.00 0.00\n' "$finished_at" > "$slj_root/clock";fi
        return 1
    fi
    case "$sd_runtime_port" in
        6054) answer=1.1.1.1;;
        6055) answer=1.0.0.1;;
    esac
    printf '{"ok":true,"rcode":0,"truncated":false,"answers":["%s"],"reason":"ready"}\n' "$answer"
}
sd_log() { printf '%s\n' "$1" >> "$slj_root/events"; }
slb_complete_restore() {
    [ "$#:$1" = 1:owned-hook ] && [ ! -e /proc/$$/fd/6 ] &&
        [ -e /proc/$$/fd/8 ] && [ -e /proc/$$/fd/9 ] || return 1
    printf '%s\n' fallback >> "$slj_root/events"
    sd_phase=rolled_back
}
slg_work() { printf '%s\n' mutation >> "$slj_root/events"; }

at() {
    printf '%s.00 0.00\n' "$1" > "$slj_root/clock"
    slg_tick guardian local-boot
    [ "${sd_stalled:-0}" = 0 ]
}
untouched() { [ ! -e "$slj_root/events" ]; }
'''


class SmartDnsHealthWatchTests(unittest.TestCase):
    def run_watch(self, scenario):
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            (root / 'live-watch.sh').write_text(
                (SOURCE / 'live-watch.sh').read_text().replace('/proc/uptime', f'{root}/clock'),
            )
            result = subprocess.run(
                ['/bin/sh', '-c', HARNESS + scenario, 'watch', str(SOURCE), directory],
                capture_output=True, timeout=5,
            )
            self.assertEqual(result.returncode, 0, result.stderr.decode())
            probes = (root / 'probes').read_text().splitlines() if (root / 'probes').exists() else []
            events = (root / 'events').read_text().splitlines() if (root / 'events').exists() else []
            return probes, events

    def test_requires_three_timed_failures_with_separate_local_transports(self):
        probes, events = self.run_watch('''
            failed_probe=53:tcp
            at 100; untouched
            at 105; untouched
            at 106; untouched
            at 111; untouched
            at 112
            [ "$sd_phase" = rolled_back ]
        ''')
        name = f'0123456789abcdef.nfqws2-{RUNTIME_ID}.invalid'
        self.assertEqual(probes, [
            f'{port} {name} {protocol}' for _ in range(3)
            for port in (6055, 53) for protocol in ('udp', 'tcp')
        ])
        self.assertEqual(events, ['dns_validation_failed', 'fallback'])

    def test_a_good_sample_clears_the_previous_misses(self):
        _, events = self.run_watch('''
            failed_probe=6055:udp; at 100; at 106
            failed_probe=; at 112
            failed_probe=6055:udp; at 122; at 128; untouched
            at 134
        ''')
        self.assertEqual(events, ['dns_validation_failed', 'fallback'])

    def test_changes_in_owned_resolver_and_frontend_require_new_evidence(self):
        probes, events = self.run_watch('''
            failed_probe=53:udp; at 100; at 106
            sd_runtime_request_id=cccccccccccccccccccccccccccccccc
            sd_runtime_port=6054; sd_runtime_pid=105; at 112
            frontend=new-firmware; at 118
            at 124; untouched; at 130
        ''')
        self.assertTrue(any(probe.startswith(f'6054 0123456789abcdef.nfqws2-{"c"*32}.invalid')
                            for probe in probes))
        self.assertEqual(events, ['dns_validation_failed', 'fallback'])

    def test_busy_or_unowned_dns_prevents_fallback(self):
        _, events = self.run_watch('''
            failed_probe=53:udp; at 100; at 106
            busy=1; at 112; untouched
            busy=0; at 122; at 128
            frontend=foreign; at 134; at 144; untouched
            frontend=firmware; at 154; at 160
            : > "$slj_root/live-restore"; at 166; at 176; untouched
        ''')
        self.assertEqual(events, [])

    def test_pending_candidate_is_serviced_without_a_health_probe(self):
        probes, events = self.run_watch('''
            failed_probe=53:udp; at 100; at 106
            : > "$slj_root/live-request"; at 112
            rm "$slj_root/live-request"
            at 113; at 119
        ''')
        self.assertEqual(len(probes), 12)
        self.assertEqual(events, ['mutation'])

    def test_long_gap_between_samples_discards_stale_misses(self):
        _, events = self.run_watch('''
            failed_probe=53:udp; at 100; at 106
            at 150; at 156; untouched; at 162
        ''')
        self.assertEqual(events, ['dns_validation_failed', 'fallback'])

    def test_slow_proofs_do_not_discard_consecutive_completed_misses(self):
        _, events = self.run_watch('''
            failed_probe=53:tcp
            finished_at=112; at 100
            finished_at=130; at 118; untouched
            finished_at=148; at 136
        ''')
        self.assertEqual(events, ['dns_validation_failed', 'fallback'])

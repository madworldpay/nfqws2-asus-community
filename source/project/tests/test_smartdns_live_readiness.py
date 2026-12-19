"""Exercise the hot handoff with synthetic proc tables, time and child identity."""
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


SOURCE = Path(__file__).resolve().parents[1] / 'asus' / 'smartdns'
HARNESS = r'''
set -efu
. "$1/live-request.sh"
mode=$2; ready=$3; tick=0; sd_bb=bb; slj_bb=bb
slg_port=6055; slg_executable=engine; slg_profile=profile
slg_request=request; slg_frontend=frontend; slg_old=old; slg_pointer=ptr
slg_base=base; slg_claim_digest=claim; sd_root=.; sd_guard_ticks=9
slg_config=config; slg_bundle=bundle; slq_expires=190.000
sd_protected() { :; }
slg_prepare() { :; }
slo_start() { slo_child_pid=423; slo_child_ticks=77; }
sd_startof() { echo 77; }
sd_same() { [ "$1:$2" = 423:77 ] && [ "$mode:$tick" != reused:1 ]; }
slg_still_fresh() { [ "$mode" != stale ]; }
sle_record() {
    sle_socket_pair "$(sle_loopback_address "$1")" >/dev/null || return 1
    echo proof >&2
    [ "$*" = "6055 423 77 engine profile" ] && [ "$mode" != rejected ] && echo attested
}
slc_change_route() { echo change >&2; [ "$5" = attested ] && echo promoted; }
slt_publish() { echo published; }
clock() {
    printf '%d.%02d 123.00\n' "$((100+tick/10))" "$((tick%10*10))" > uptime
    if [ "$tick" -ge "$ready" ]; then
        printf '0: 0100007F:17A7 00000000:0000 07 a b c d e 222\n' >> udp
    fi
}
bb() {
    if [ "$1" = awk ]; then
        if [ "$0" = ash ]; then busybox "$@"; else shift; awk "$@"; fi
        return
    fi
    case "$1:$2" in
        usleep:100000) [ "$mode" != coarse ] || return 1; tick=$((tick+1));;
        sleep:1) tick=$((tick+10));;
        *) exit 99;;
    esac
    clock
    case "$mode" in
        signal) sd_signal=1;; missing) : > uptime;; stalled) echo 100.00 > uptime;;
        backward) echo 99.90 > uptime;; malformed) echo broken > uptime;;
    esac
}
printf 'sl local_address\n' > tcp; cp tcp udp
printf '0: 0100007F:17A7 00000000:0000 0A a b c d e 111\n' >> tcp
clock
if [ "$mode" = expires ]; then slq_expires=100.300; fi
if slg_run_next guard boot; then echo "ok $tick"; else echo "stop $tick"; fi
'''


class SmartDnsLiveReadiness(unittest.TestCase):
    def check(self, mode, ready, result, events=''):
        source = '\n'.join((SOURCE / f).read_text() for f in ('live-engine-proof.sh', 'live-guardian.sh'))
        source = source.replace('/proc/uptime', 'uptime').replace('/proc/net/', '')
        shells = [['/bin/sh']] + ([['busybox', 'ash']] if shutil.which('busybox') else [])
        for shell in shells:
            with self.subTest(shell=shell, mode=mode), tempfile.TemporaryDirectory() as work:
                run = subprocess.run([*shell, '-c', source + HARNESS, shell[-1], str(SOURCE), mode, str(ready)],
                                     cwd=work, timeout=5, capture_output=True, text=True)
                self.assertEqual((run.returncode, run.stdout.split(), run.stderr.split()),
                                 (0, result.split(), events.split()))

    def test_waits_for_both_sockets(self):
        for tick in (0, 35, 49):
            self.check('normal', tick, f'published ok {tick}', 'proof change')
        self.check('normal', 50, 'stop 50')
        self.check('coarse', 99, 'stop 50')
        self.check('expires', 3, 'stop 3')

    def test_stops_on_signal_child_change_or_unusable_clock(self):
        for mode in ('signal', 'reused', 'missing', 'stalled', 'backward', 'malformed'):
            self.check(mode, 1, 'stop 1')

    def test_failed_identity_or_stale_request_never_switches(self):
        for mode in ('rejected', 'stale'):
            self.check(mode, 0, 'stop 0', 'proof')


if __name__ == '__main__':
    unittest.main()

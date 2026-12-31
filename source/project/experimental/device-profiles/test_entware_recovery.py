"""End-to-end profile recovery in a disposable, unconnected Linux network namespace."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import entware_overlay

HERE = Path(__file__).resolve().parent
PROJECT = HERE.parents[1]
PHP = os.getenv('PHP_TEST_BINARY') or shutil.which('php')
TOOLS = ('unshare', 'busybox', 'iptables', 'ip6tables', 'iptables-restore', 'ip6tables-restore')


@unittest.skipUnless(PHP and all(map(shutil.which, TOOLS)), 'requires Linux netns, xtables and PHP CLI')
class ProfileRecovery(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        test = subprocess.run(['unshare', '-Urn', 'true'], capture_output=True)
        if test.returncode:
            raise unittest.SkipTest('unprivileged network namespaces unavailable')

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.path = Path(tmp.name)
        parts = {k: (PROJECT / 'asus' / name).read_text() for k, name in
                 [('init', 'S51nfqws2'), ('platform', 'platform.sh'), ('lifecycle', 'lifecycle.sh')]}
        for k, value in entware_overlay.patch_entware(parts).items():
            (self.path / k).write_text(value)
        # Render real rules. Two selectors can share a process and need 22 rules.
        code = '''
        require $argv[1].'/platform.php';require $argv[2].'/device-profiles-plan.php';
        $p=['selectors'=>[]];
        foreach([1,2] as $i)$p['selectors'][]=['tcp'=>'80,443','udp'=>'443','queue'=>41000,
            'addresses4'=>['192.0.2.'.$i],'addresses6'=>['2001:db8::'.$i]];
        echo NfqwsDeviceProfilesPlan::entwareRules($p,(int)$argv[3]);'''
        for family in (4, 6):
            fragment = subprocess.check_output([PHP, '-n', '-r', code, PROJECT/'webui/web/public',
                                                HERE, str(family)])
            self.assertEqual(fragment.count(b'-A nfqa_dp_'), 22)
            (self.path / f'fragment{family}').write_bytes(fragment)

    def scenario(self, commands, family=4):
        # Never fall back to caller's network, even when run as root.
        code = r"""
        set -ef
        [ "$(readlink /proc/self/ns/net)" != "$OUTER" ] || exit 99
        umask 077
        export XTABLES_LOCKFILE="$PWD/xtables.lock" LC_ALL=C
        RUN_DIR=$(mktemp -d "$PWD/run.XXXXXX")
        mkdir -p "$RUN_DIR/device-profiles/active"
        active=$RUN_DIR/device-profiles/active
        file=$active/rules-entware$FAMILY.restore
        snapshot=$RUN_DIR/device-profiles/firewall$FAMILY.snapshot
        cat "fragment$FAMILY" >"$file"
        . "$PWD/platform"
        . "$PWD/lifecycle"
        . "$HELPER"
        ASUS_WAN=wan0 ASUS_CLIENT_MODE=all ASUS_CLIENTS4= ASUS_CLIENTS6=
        TCP_PORTS=80,443 UDP_PORTS=443 NFQUEUE_NUM=300 IPV6_ENABLED=0
        cmd=iptables
        if [ "$FAMILY" = 6 ]; then cmd=ip6tables; fi
        fw() { "$cmd" -w -t mangle "$@"; }
        # A foreign chain must stay byte-for-byte unchanged.
        fw -N unrelated
        fw -A unrelated -j RETURN
        fw -S unrelated > other.before
        asus_firewall_family "$FAMILY"
        cp "$snapshot" good
        [ "$(grep -c '^-A nfqa_dp_' good)" = 22 ]
        chains="nfqa_dp_0_in nfqa_dp_0_out nfqa_dp_1_in nfqa_dp_1_out"
        orphan() {
            fw -F nfqa_in
            fw -F nfqa_out
            for c in $chains; do fw -F "$c"; done
        }
        check_restored() {
            nfqws_lab_entware_snapshot "$cmd" > observed
            cmp good observed
            cmp good "$snapshot"
            for c in $chains; do
                fw -L "$c" -n | grep -Fx "Chain $c (1 references)" >/dev/null
            done
        }
        """ + commands + """
        fw -S unrelated > other.after
        cmp other.before other.after
        """
        p = subprocess.run(['unshare', '-Urn', 'busybox', 'sh', '-c', code],
                           cwd=self.path, capture_output=True, text=True, timeout=25,
                           env={'PATH': os.environ['PATH'], 'HELPER':str(HERE/'device-profiles-entware.sh'),
                                'FAMILY':str(family), 'OUTER':os.readlink('/proc/self/ns/net')})
        self.assertEqual(p.returncode, 0, (p.returncode, p.stdout, p.stderr))

    def test_scheduled_reconcile_recovers_four_empty_chains_and_is_idempotent(self):
        self.scenario("""
        touch "$RUN_DIR/enabled"
        echo wan0 > "$RUN_DIR/wan"
        asus_running() { return 0; }
        asus_restart_scheduled() { return 1; }
        asus_interfaces() { echo wan0; }
        nfqws_lab_entware_php() { [ "$1" = reconcile ]; }
        orphan
        asus_reconcile || exit 41
        check_restored
        asus_reconcile || exit 42
        check_restored
        """)

    def test_restart_can_remove_empty_chains_and_rebuild_from_active(self):
        self.scenario("""
        orphan
        asus_detach_family "$cmd" || exit 43
        [ ! -e "$snapshot" ]
        for c in $chains; do if fw -S "$c" 2>/dev/null; then exit 44; fi; done
        asus_firewall_family "$FAMILY"
        check_restored
        """)

    def test_ipv6_mixed_intact_empty_and_absent_profiles(self):
        self.scenario("""
        fw -F nfqa_out
        fw -F nfqa_dp_0_out
        fw -F nfqa_dp_1_out
        fw -X nfqa_dp_1_out
        asus_firewall_family 6 || exit 45
        check_restored
        """, family=6)

    def test_one_foreign_chain_blocks_repair_of_entire_set(self):
        self.scenario("""
        orphan
        fw -A nfqa_dp_1_out -j DROP
        if asus_firewall_family "$FAMILY"; then exit 46; fi
        if nfqws_lab_entware_detach "$cmd"; then exit 47; fi
        fw -C nfqa_dp_1_out -j DROP
        [ "$(fw -S nfqa_dp_0_in)" = '-N nfqa_dp_0_in' ]
        cmp good "$snapshot"
        """)

    def test_referenced_empty_chain_is_never_reclaimed(self):
        self.scenario("""
        orphan
        fw -N outside
        fw -A outside -j nfqa_dp_1_out
        if asus_firewall_family "$FAMILY"; then exit 48; fi
        if nfqws_lab_entware_detach "$cmd"; then exit 49; fi
        fw -C outside -j nfqa_dp_1_out
        for c in $chains; do [ "$(fw -S "$c")" = "-N $c" ]; done
        """)

    def test_missing_or_untrusted_proof_never_authorizes_recovery(self):
        for fault in ('rm "$snapshot"', 'rm "$file"', 'chmod 666 "$snapshot"',
                      'chmod 755 "$active"', 'ln "$file" second-link',
                      "sed -i '/^-A nfqa_dp_1_in /d' \"$file\"",
                      "sed -i '/^-A nfqa_dp_1_in /d' \"$snapshot\"",
                      'mv "$snapshot" saved; ln -s "$PWD/saved" "$snapshot"'):
            with self.subTest(fault=fault):
                self.scenario('orphan\n'+fault+"""
                if asus_firewall_family "$FAMILY"; then exit 50; fi
                for c in $chains; do [ "$(fw -S "$c")" = "-N $c" ]; done
                """)

    def test_incomplete_listing_or_query_failure_fails_closed(self):
        for fault in ('-S', '-L'):
            with self.subTest(fault=fault):
                self.scenario("""
                orphan
                iptables() {
                    if [ "$4" = """ + fault + """ ] && [ "$5" = nfqa_dp_1_out ]; then
                        echo 'Chain nfqa_dp_1_out (0 references)'
                        return 1
                    fi
                    command iptables "$@"
                }
                if asus_firewall_family "$FAMILY"; then exit 51; fi
                unset -f iptables
                for c in $chains; do [ "$(fw -S "$c")" = "-N $c" ]; done
                """)

    def test_rules_added_after_orphan_check_survive_detach_and_reapply(self):
        for operation in ('nfqws_lab_entware_detach iptables', 'asus_firewall_family 4'):
            with self.subTest(operation=operation):
                self.scenario("""
                orphan
                iptables() {
                    if [ "$4" = -X ] && [ "$5" = nfqa_dp_0_in ]; then
                        command iptables -w -t mangle -A nfqa_dp_0_in -j DROP || exit 52
                    fi
                    command iptables "$@"
                }
                if """ + operation + """; then exit 53; fi
                fw -C nfqa_dp_0_in -j DROP
                cmp good "$snapshot"
                """)

    def test_bad_queues_and_untrusted_runtime_are_not_ownership_proof(self):
        for fault in ('chmod 777 "$RUN_DIR"',
                      'sed -i "s/41000/42000/g" "$file" "$snapshot"',
                      'sed -i "s/41000/41001/g" "$file"',
                      'sed -i "1,/41000/s/41000/41001/" "$file" "$snapshot"'):
            with self.subTest(fault=fault):
                self.scenario('orphan\n'+fault+"""
                if nfqws_lab_entware_firewall_recover 4; then exit 54; fi
                for c in $chains; do [ "$(fw -S "$c")" = "-N $c" ]; done
                """)

    def test_valid_last_selector_repeated_reset_and_user_stop(self):
        for family in (4, 6):
            with self.subTest(family=family):
                self.scenario("""
                [ ! -e "$RUN_DIR/enabled" ]
                orphan
                asus_reconcile
                for c in $chains; do [ "$(fw -S "$c")" = "-N $c" ]; done
                asus_detach_family "$cmd"
                sed -i 's/nfqa_dp_1_/nfqa_dp_15_/g;s/41000/41003/g' "$file"
                chains="nfqa_dp_0_in nfqa_dp_0_out nfqa_dp_15_in nfqa_dp_15_out"
                asus_firewall_family "$FAMILY"
                cp "$snapshot" good
                for pass in 1 2 3; do
                    orphan
                    asus_firewall_family "$FAMILY"
                    check_restored
                done
                """, family=family)

#!/bin/sh
# Load only the private modules installed alongside a schema-2 guardian.
# The caller holds the state lock inside the protected JFFS directory.
# Check the entire fixed list before sourcing the first module. Running
# ls and awk once per module can exhaust the native forward deadline.
slb_check_modules() (
    local IFS=' '
    cd "$sd_root" || exit 1
    LC_ALL=C "$sd_bb" ls -ldn "$@" 2>/dev/null |
        "$sd_bb" awk -v owner="$sd_owner" -v files="$*" '
            BEGIN {
                n=split(files, names, " ")
                for (i=1; i<=n; i++) want[names[i]]=1
            }
            {
                if ($1!="-rwx------" || $2!=1 || $3!=owner || !($NF in want)) bad=1
                delete want[$NF]
            }
            END { exit (bad || !n || NR!=n) }'
)

slb_load() {
    local slb_module
    set -- live-journal.sh live-recover.sh live-migration.sh live-engine-proof.sh \
        live-engine-record.sh live-request.sh live-context.sh live-probes.sh live-switch.sh \
        live-promote.sh live-controller.sh live-terminal.sh live-reconcile.sh live-admission.sh \
        live-guardian.sh live-leases.sh live-owner-channel.sh live-ack.sh live-retire.sh \
        live-cleanup.sh live-unchanged.sh live-watch.sh live-restore.sh
    slb_check_modules "$@" || return 1
    for slb_module do
        [ ! -L "$sd_root/$slb_module" ] && . "$sd_root/$slb_module" || return 1
    done
    slj_root=$sd_root
    slj_use_stat_proof=1
    slj_dir && sd_protected "$sd_root/live-process-owner" - -rwx------ &&
        sd_protected "$sd_root/live-child.sh" - -rwx------ &&
        sd_protected "$sd_root/live-handoff.lock" - -rw------- || return 1
}

slb_start_initial() {
    local slb_runtime=/opt/lib/nfqws2-asus/smartdns/runtime.sh
    [ "$#" = 1 ] && sd_protected "$slb_runtime" - -rwx------ && slj_runtime_prepare || return 1
    slo_start "$1" /bin/sh "$slb_runtime" start "$1" || return "$?"
    sd_owned_child=$slo_child_pid
    sd_owned_ticks=$slo_child_ticks
}

# Invoked in the long-lived guardian after releasing its lease for the tick.
# The completing PHP process acquires its own mutation and native locks.
slb_maybe_finish() {
    local slb_program=/opt/lib/nfqws2-asus/smartdns/live-finish.sh
    [ "$#" = 2 ] || return 1
    if ! slg_has live-result || slg_has live-ack || slg_has live-cleanup; then return 0;fi
    if [ -n "${slb_finisher_pid:-}" ]; then
        if sd_same "$slb_finisher_pid" "$slb_finisher_ticks"; then return 0;fi
        wait "$slb_finisher_pid" 2>/dev/null || :
    fi
    sd_protected "$slb_program" - -rwx------ || return 1
    /bin/sh "$slb_program" "$@" </dev/null >/dev/null 2>&1 3>&- 4>&- 5>&- 6>&- 7>&- 8>&- 9>&- &
    slb_finisher_pid=$!
    slb_finisher_ticks=$(sd_startof "$slb_finisher_pid") || slb_finisher_ticks=
}

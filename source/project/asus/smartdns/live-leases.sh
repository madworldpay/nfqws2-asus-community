#!/bin/sh
# The guardian already holds its native state lock on FD 7. Since clients
# take their mutation leases first, abort immediately on any occupied lock.

slg_try_leases() {
    local slg_update=$sd_updates/apply.lock slg_config_lock=$sd_opt/smartdns/config.lock
    local slg_forward=$slr_directory/switch.lock slg_ul slg_cl slg_fl
    slr_protected_directory && sd_config_file "$slg_update" && sd_config_file "$slg_config_lock" || return 1
    slg_ul=$(slj_stamp "$slg_update" 0) && slg_cl=$(slj_stamp "$slg_config_lock" 0) &&
        slg_fl=$(slj_stamp "$slg_forward" 0) || return 1
    exec 8<"$slg_update" 9<"$slg_config_lock" 6<"$slg_forward" || return 1
    "$slj_flock" -s -n 8 && "$slj_flock" -n 9 && "$slj_flock" -n 6 &&
        [ "$slg_ul" = "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6 6<&8)" ] &&
        [ "$slg_cl" = "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6 6<&9)" ] &&
        [ "$slg_fl" = "$(slj_stat -Lc '%u %a %h %s %d %i %Y %Z' /proc/self/fd/6)" ] &&
        slr_protected_directory && sd_config_file "$slg_update" && sd_config_file "$slg_config_lock" &&
        [ "$slg_ul" = "$(slj_stamp "$slg_update" 0)" ] && [ "$slg_cl" = "$(slj_stamp "$slg_config_lock" 0)" ] &&
        [ "$slg_fl" = "$(slj_stamp "$slg_forward" 0)" ]
}

# Only a trusted local function is passed by the guardian. It runs in the
# calling shell, so spawning a known foreground owner cannot reparent it.
slg_with_leases() {
    local slg_rc=3
    if slg_try_leases; then
        if "$@"; then slg_rc=0;else slg_rc=$?;fi
    fi
    exec 6>&- 8>&- 9>&-
    return "$slg_rc"
}

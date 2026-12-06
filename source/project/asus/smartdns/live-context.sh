#!/bin/sh
# Preserve the original live frontend and runtime before a candidate launches.
# The caller holds the guardian state and forwarding locks.

slx_line() {
    printf '1\t%s\t%s\t%s\t%s\t%s\t%s\n' \
        "$slx_request" "$slx_boot" "$slx_guard" "$slx_claim" "$slx_base" "$slx_frontend"
}

slx_valid() {
    slx_line | "$slj_bb" awk -F '\t' '
        function hex(s,n) {return length(s)==n && s ~ /^[a-f0-9]+$/}
        function boot(s,parts,n) {
            n=split(s,parts,"-")
            return n==5 && hex(parts[1],8) && hex(parts[2],4) && hex(parts[3],4) &&
                hex(parts[4],4) && hex(parts[5],12)
        }
        function frontend(s,parts,i) {
            if (split(s,parts," ")!=11 || !hex(parts[11],64)) return 0
            for (i=1;i<=10;i++) if (length(parts[i])>20 || parts[i]!~/^(0|[1-9][0-9]*)$/) return 0
            return parts[1]>1 && parts[1]<=2147483647 && parts[2]>0 && parts[3]==0 &&
                parts[4] ~ /^[0-7][0-7][0-7]$/ && parts[5]==1 && parts[6]>0 && parts[8]>0
        }
        NR==1 && NF==7 {
            ok=$1=="1" && hex($2,32) && boot($3) && hex($4,32) && $2!=$4 &&
                hex($5,64) && hex($6,32) && $2!=$6 && frontend($7)
        }
        END {exit !(NR==1 && ok)}
    '
}

slx_exact() {
    [ "$2" = "$(slj_stamp "$1" 512)" ] &&
        slx_line | "$slj_bb" cmp -s "$1" - &&
        [ "$2" = "$(slj_stamp "$1" 512)" ]
}

# slx_load REQUEST BOOT GUARD CLAIM_SHA256
# Replays only the recorded frontend. The caller must reprove it before HUP.
slx_load() {
    local slx_file=$slj_root/live-context slx_schema slx_tab
    [ "$#" = 4 ] && slj_dir || return 1
    slx_generation=$(slj_stamp "$slx_file" 512) || return 1
    slx_tab=$(printf '\t')
    IFS="$slx_tab" read -r slx_schema slx_request slx_boot slx_guard slx_claim slx_base slx_frontend < "$slx_file" &&
        [ "$slx_schema:$slx_request:$slx_boot:$slx_guard:$slx_claim" = "1:$1:$2:$3:$4" ] &&
        slx_valid && slx_exact "$slx_file" "$slx_generation"
}

# slx_capture REQUEST BOOT GUARD CLAIM_SHA256 BASE_RUNTIME
slx_capture() (
    local slx_file=$slj_root/live-context slx_observed
    [ "$#" = 5 ] && slj_lock || exit 1
    slx_observed=$(slr_frontend) || exit 1
    if [ -e "$slx_file" ] || [ -L "$slx_file" ]; then
        slx_load "$1" "$2" "$3" "$4" && [ "$slx_base:$slx_frontend" = "$5:$slx_observed" ] &&
            slj_sync "$slx_file" && slj_sync "$slj_root" && slx_exact "$slx_file" "$slx_generation" &&
            [ "$(slr_frontend)" = "$slx_frontend" ]
        exit $?
    fi

    slx_request=$1;slx_boot=$2;slx_guard=$3;slx_claim=$4;slx_base=$5;slx_frontend=$slx_observed
    slx_valid || exit 1
    umask 077
    slx_temp=$slj_root/.live-context.$$.new
    [ ! -e "$slx_temp" ] && [ ! -L "$slx_temp" ] &&
        (set -C;: > "$slx_temp") 2>/dev/null || exit 1
    slx_temp_inode=$(slj_stat -c '%d:%i' "$slx_temp") || exit 1
    trap 'if [ ! -L "$slx_temp" ] &&
        [ "$(slj_stat -c "%d:%i" "$slx_temp" 2>/dev/null)" = "$slx_temp_inode" ]; then
        "$slj_bb" rm -f "$slx_temp"
    fi' EXIT
    slx_line > "$slx_temp" && slj_sync "$slx_temp" && slj_assert_lock &&
        [ "$(slr_frontend)" = "$slx_frontend" ] && [ ! -e "$slx_file" ] && [ ! -L "$slx_file" ] &&
        "$slj_bb" mv "$slx_temp" "$slx_file" && slj_sync "$slj_root" || exit 1
    slx_load "$1" "$2" "$3" "$4" && [ "$5:$slx_observed" = "$slx_base:$slx_frontend" ] &&
        [ "$(slr_frontend)" = "$slx_frontend" ]
)

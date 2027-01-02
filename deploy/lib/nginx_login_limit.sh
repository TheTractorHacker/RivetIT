#!/usr/bin/env bash
# RivetIT deployment tooling - login rate limit zone and proxy-mode real client address (IT-DS-29).
#
# Sourced (never executed) by deploy/install.sh and deploy/harden.sh. Pure text helpers: nothing here touches /etc.
# deploy/apply-web-routes.sh cannot source this (it runs from a root-owned copy of a fixed file list), so it carries the same
# text; tests/deploy_login_limit_ds29.sh asserts the two stay identical.
#
# Why: the login rate limit used to be keyed on $binary_remote_addr for every method. Behind a reverse proxy that is the proxy's
# address for every user, so one client could empty the single shared bucket and lock everybody out of sign-in, and an ordinary
# morning of GETs of the login page used the bucket up on its own. Now only POST requests are counted (an empty key is not limited),
# and in proxy mode the vhost restores the real client address with real_ip rules for the configured proxy range.

# rivetit_login_limit_conf: the http{}-context file (conf.d/itflow-rate-limit.conf) body. $itflow_login_key is empty for every method
# except POST, so GET/HEAD of /login.php never use the bucket; limit_req ignores an empty key.
rivetit_login_limit_conf() {
    cat <<'CONF'
# Shared across every RivetIT vhost on this box, written once by deploy/install.sh / deploy/harden.sh / deploy/apply-web-routes.sh.
# Do not duplicate this zone name in another file under conf.d/ - nginx refuses to start if it is defined twice.
# Only POST requests (password and MFA submissions) are counted, per client address; an empty key is never limited.
map $request_method $itflow_login_key {
    default "";
    POST    $binary_remote_addr;
}
limit_req_zone $itflow_login_key zone=itflow_login:10m rate=5r/m;
CONF
}

# rivetit_login_limit_directives: a zone file on stdin without comments, blank lines and differences in spacing.
rivetit_login_limit_directives() { sed -e 's/#.*//' -e 's/[[:space:]]\{1,\}/ /g' -e 's/^ //' -e 's/ $//' -e '/^$/d'; }

# rivetit_login_limit_is_current FILE: FILE holds the directives written above; comments and spacing do not count.
rivetit_login_limit_is_current() {
    [[ -f "$1" && "$(rivetit_login_limit_directives < "$1")" == "$(rivetit_login_limit_conf | rivetit_login_limit_directives)" ]]
}

# rivetit_login_limit_is_legacy FILE: succeeds when FILE holds only the old zone (keyed on $binary_remote_addr, every method), i.e.
# a file this tooling wrote before IT-DS-29 and may safely replace. A hand-edited file does not match and is left alone.
rivetit_login_limit_is_legacy() {
    local f="$1" body
    [[ -f "$f" ]] || return 1
    body="$(grep -v -E '^[[:space:]]*(#|$)' "$f" | tr -s '[:space:]' ' ' | sed 's/^ //; s/ $//')"
    [[ "$body" == 'limit_req_zone $binary_remote_addr zone=itflow_login:10m rate=5r/m;' ]]
}

# rivetit_valid_proxy_list LIST: a comma-separated list of IPv4/IPv6 addresses or CIDR ranges. Refuses a range that would trust the
# whole internet (/0, or an IPv4 prefix shorter than /8): X-Forwarded-For from such a source can be forged by anybody.
rivetit_valid_proxy_list() {
    local list="$1" item addr prefix o
    [[ -n "$list" ]] || return 1
    local IFS=','
    for item in $list; do
        item="${item//[[:space:]]/}"
        [[ -n "$item" ]] || return 1
        addr="${item%%/*}"; prefix=""
        [[ "$item" == */* ]] && prefix="${item#*/}"
        if [[ "$addr" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]]; then
            local IFS=.
            for o in $addr; do [[ "$o" -le 255 ]] || return 1; done
            local IFS=','
            if [[ -n "$prefix" ]]; then
                [[ "$prefix" =~ ^[0-9]{1,2}$ && "$prefix" -ge 8 && "$prefix" -le 32 ]] || return 1
            fi
        elif [[ "$addr" == *:* && "$addr" =~ ^[0-9a-fA-F:]+$ ]]; then
            if [[ -n "$prefix" ]]; then
                [[ "$prefix" =~ ^[0-9]{1,3}$ && "$prefix" -ge 8 && "$prefix" -le 128 ]] || return 1
            fi
        else
            return 1
        fi
    done
    return 0
}

# rivetit_real_ip_rules LIST: prints the real_ip directives for the trusted proxy range LIST. Prints nothing and fails when LIST is
# empty or not valid - the caller then emits NO real_ip rules (never trust X-Forwarded-For from an unknown source).
rivetit_real_ip_rules() {
    local list="$1" item
    rivetit_valid_proxy_list "$list" || return 1
    local IFS=','
    for item in $list; do
        item="${item//[[:space:]]/}"
        printf '    set_real_ip_from %s;\n' "$item"
    done
    printf '    real_ip_header X-Forwarded-For;\n    real_ip_recursive on;\n'
}

# rivetit_render_real_ip FILE LIST: replaces the "# __REAL_IP_RULES__" placeholder line in a rendered proxy-mode vhost with the
# real_ip rules, or deletes the line when there is no valid trusted proxy range. Returns 0 when rules were written, 1 when not.
rivetit_render_real_ip() {
    local file="$1" list="${2:-}" rules tmp
    if rules="$(rivetit_real_ip_rules "$list")"; then
        tmp="$(mktemp)"
        printf '%s\n' "$rules" > "$tmp"
        sed -i -e "/# __REAL_IP_RULES__/{r ${tmp}" -e 'd}' "$file"
        rm -f "$tmp"
        return 0
    fi
    sed -i '/# __REAL_IP_RULES__/d' "$file"
    return 1
}

# rivetit_fail2ban_port PROXY_MODE REAL_IP_WRITTEN: the port list for the [itflow-auth] jail. In proxy mode the backend listens on
# 8443, and the jail only means something there once the log carries the real client address (real_ip rules written). Without
# them every logged address is the proxy's: banning it would lock everyone out, so 8443 is NOT added.
rivetit_fail2ban_port() {
    if [[ "${1:-0}" == "1" && "${2:-0}" == "1" ]]; then echo "http,https,8443"; else echo "http,https"; fi
}

# rivetit_render_jail SRC DST PORT: copies the jail template with the [itflow-auth] port replaced.
rivetit_render_jail() {
    sed "/^\[itflow-auth\]/,/^\[/ s/^port = .*/port = $3/" "$1" > "$2"
}

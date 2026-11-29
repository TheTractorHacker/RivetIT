# RR4-9: sourced by every shell test that starts php / redis-server / node (tests/redis_isolation_scan.php enforces it).
# Never let a child reach the LIVE Redis (127.0.0.1:6380): refuse an explicit live port, and when no Redis target was given point the whole
# process tree at an unreachable port. A test that starts its own throwaway redis-server sets RIVETIT_REDIS_PORT to that port before sourcing.
if [ "${RIVETIT_REDIS_PORT:-}" = "6380" ]; then
    echo "Refusing: RIVETIT_REDIS_PORT=6380 is the live Redis. Tests must use their own redis-server or an unreachable port." >&2
    exit 2
fi
export RIVETIT_REDIS_HOST="${RIVETIT_REDIS_HOST:-127.0.0.1}"
export RIVETIT_REDIS_PORT="${RIVETIT_REDIS_PORT:-1}"
# IT-RT17: a database test run (RIVETIT_TEST_DB or DSC_SOCK set) must name its own scratch key file: the key store falls back to the host's LIVE /etc/rivetit/keys.json otherwise.
if { [ -n "${RIVETIT_TEST_DB:-}" ] && [ "${RIVETIT_TEST_DB:-}" != "0" ]; } || [ -n "${DSC_SOCK:-}" ]; then
    _rt_kf="${RIVETIT_KEYFILE:-}"
    if [ -z "$_rt_kf" ]; then
        echo "Refusing: a database test run needs RIVETIT_KEYFILE=<scratch key file>; unset it would use the host's live /etc/rivetit/keys.json." >&2
        exit 2
    fi
    case "$(realpath -m -- "$_rt_kf" 2>/dev/null || echo "$_rt_kf")" in
        /etc/rivetit|/etc/rivetit/*)
            echo "Refusing: RIVETIT_KEYFILE=$_rt_kf is inside /etc/rivetit (the host's live key location). Use a scratch key file." >&2
            exit 2;;
    esac
    unset _rt_kf
fi

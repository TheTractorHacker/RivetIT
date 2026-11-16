# RR4-9: sourced by every shell test that starts php / redis-server / node (tests/redis_isolation_scan.php enforces it).
# Never let a child reach the LIVE Redis (127.0.0.1:6380): refuse an explicit live port, and when no Redis target was given point the whole
# process tree at an unreachable port. A test that starts its own throwaway redis-server sets RIVETIT_REDIS_PORT to that port before sourcing.
if [ "${RIVETIT_REDIS_PORT:-}" = "6380" ]; then
    echo "Refusing: RIVETIT_REDIS_PORT=6380 is the live Redis. Tests must use their own redis-server or an unreachable port." >&2
    exit 2
fi
export RIVETIT_REDIS_HOST="${RIVETIT_REDIS_HOST:-127.0.0.1}"
export RIVETIT_REDIS_PORT="${RIVETIT_REDIS_PORT:-1}"

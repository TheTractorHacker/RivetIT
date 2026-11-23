<?php

/*
 * IT-RMM-7: at most one concurrent long poll (GET agent_jobs?wait=N) per device credential.
 * A poll holds an FPM worker for up to 5 s; the per-device request limit (120/min) alone let one credential pin about ten workers.
 * When the slot is taken the request is not refused: `wait` is dropped, so the device gets an immediate (possibly empty) job list.
 * Slot store: the Redis lock manager (atomic, TTL) when Redis guards are on, else APCu; with neither it fails open (as every guard here does).
 */

/** Seconds a slot lives if the worker dies before releasing it: longer than the longest poll (5 s). */
const RIVET_RMM_LONGPOLL_SLOT_TTL = 10;

/**
 * @param object|null $locks object with acquire(string $name, int $ttl): object{held():bool, release():mixed}; null = use the product's lock manager
 * @return bool true = this request may long-poll (a release is registered at shutdown); false = no slot, the caller must not wait
 */
function rivetRmmLongPollAcquire(string $authorization, ?object $locks = null): bool
{
    if ($authorization === '') {
        return true; // no credential: the device API answers 401 before any wait
    }
    $name = 'rmm_longpoll:' . hash('sha256', $authorization);

    $locks ??= function_exists('rivetLocks') ? rivetLocks() : null;
    if ($locks !== null) {
        $lock = $locks->acquire($name, RIVET_RMM_LONGPOLL_SLOT_TTL);
        if (!$lock->held()) {
            return false;
        }
        register_shutdown_function(static function () use ($lock): void {
            try {
                $lock->release();
            } catch (\Throwable $e) {
            }
        });

        return true;
    }
    if (function_exists('apcu_add') && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN) && (PHP_SAPI !== 'cli' || filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOLEAN))) {
        if (!apcu_add($name, 1, RIVET_RMM_LONGPOLL_SLOT_TTL)) {
            return false;
        }
        register_shutdown_function(static function () use ($name): void {
            apcu_delete($name);
        });
    }

    return true;
}

/** Drop `wait` from the request when this credential already holds a long-poll slot. Call before building the RmmRequest. */
function rivetRmmLongPollGate(string $endpoint, string $method, string $authorization, ?object $locks = null): void
{
    if ($endpoint !== 'agent_jobs' || strtoupper($method) !== 'GET' || !isset($_GET['wait'])) {
        return;
    }
    if ((int) $_GET['wait'] > 0 && !rivetRmmLongPollAcquire($authorization, $locks)) {
        unset($_GET['wait']);
    }
}

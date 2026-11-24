<?php
declare(strict_types=1);
/*
 * RR4-9: the ONE bootstrap every PHP test file under tests/ requires as its first statement (tests/redis_isolation_scan.php enforces it).
 * It loads tests/support/redis_isolation.php, which refuses the LIVE Redis (127.0.0.1:6380, in any spelling) and otherwise points this
 * process and every child it starts at an unreachable port, so no test can write rivetit:* keys to the live Redis by accident.
 * A test that needs a working Redis starts its own throwaway server (rivetitTestStartRedis()).
 * Shell tests (*.sh) and node runners that launch php / redis export RIVETIT_REDIS_PORT=1 (or their own port) instead.
 */
require_once __DIR__ . '/redis_isolation.php';
require_once __DIR__ . '/test_db_guard.php';   // IT-RT3: the host's own database server is never a test target

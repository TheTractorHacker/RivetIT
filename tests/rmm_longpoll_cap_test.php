<?php
// IT-RMM-7: one concurrent long poll per device credential.
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../includes/rmm_longpoll_guard.php';

$fail = 0;
function chk(string $n, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $n . "\n"; if (!$ok) { $fail++; } }

$held = [];
$locks = new class($held) {
    public array $h;
    public function __construct(array &$h) { $this->h = &$h; }
    public function acquire(string $n, int $ttl): object {
        $ok = !isset($this->h[$n]); if ($ok) { $this->h[$n] = true; }
        $h = &$this->h;
        return new class($ok, $n, $h) {
            public function __construct(private bool $ok, private string $n, private array &$h) {}
            public function held(): bool { return $this->ok; }
            public function release(): void { if ($this->ok) { unset($this->h[$this->n]); } }
        };
    }
};
chk('first poll for credential A gets the slot', rivetRmmLongPollAcquire('Bearer A', $locks));
chk('second concurrent poll for A is denied', !rivetRmmLongPollAcquire('Bearer A', $locks));
chk('credential B is independent', rivetRmmLongPollAcquire('Bearer B', $locks));
chk('no credential never waits for a slot', rivetRmmLongPollAcquire('', $locks));

$_GET = ['wait' => '5'];
rivetRmmLongPollGate('agent_jobs', 'GET', 'Bearer A', $locks ?? null);
chk('gate drops wait when slot is taken', !isset($_GET['wait']));
$_GET = ['wait' => '5'];
rivetRmmLongPollGate('agent_checkin', 'GET', 'Bearer A');
chk('gate ignores other endpoints', isset($_GET['wait']));
$_GET = ['wait' => '5'];
rivetRmmLongPollGate('agent_jobs', 'POST', 'Bearer A');
chk('gate ignores POST', isset($_GET['wait']));
exit($fail ? 1 : 0);

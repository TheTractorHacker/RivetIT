<?php

namespace ITFlow\Automation;

use ITFlow\Automation\Actions\ActionRegistry;
use ITFlow\Workflow\ActionGateway;

/**
 * The event-rule engine: which rules match an event, running one rule safely, saving and testing rules.
 *
 *   matching()  enabled rules for the event, in priority order (lower number first), conditions evaluated by ConditionEvaluator;
 *               a matching rule with "stop on first match" ends the list.
 *   run()       loop guard (the same rule never runs twice in one causal chain, and a chain is at most MAX_DEPTH rules long),
 *               per-rule rate limit (state "throttled"), the action, and a row in automation_rule_runs.
 *   test()      the same decisions with nothing written and nothing sent (actions run in dry-run mode).
 *
 * The causal chain travels in the event context as _chain.id / _chain.depth / _chain.rules: while a rule runs, every event its action
 * emits carries the chain (see chainForEmit()), so a rule that triggers itself, directly or through other rules, is cut off.
 */
final class RuleEngine
{
    public const MAX_DEPTH = 3;
    public const DEFAULT_RATE = 30;
    public const STATUSES = ['ok', 'failed', 'throttled', 'loop_blocked', 'skipped'];
    /** The job queue tries a rule's action this many times (rivetEmitEvent enqueues with maxAttempts 3) before it gives up. */
    public const MAX_ATTEMPTS = 3;
    /** Event contexts bigger than this (JSON bytes) are not kept on a failed run, so such a run cannot be re-run by hand. */
    public const MAX_STORED_CONTEXT = 60000;

    /** @var array{id:string,depth:int,rules:list<int>}|null the chain of the rule currently executing */
    private static ?array $active = null;
    private \mysqli $mysqli;
    private ActionGateway $gateway;

    public function __construct(\mysqli $mysqli, ActionGateway $gateway)
    {
        $this->mysqli = $mysqli;
        $this->gateway = $gateway;
    }

    // ---------------------------------------------------------------- the on/off switch

    /** Whether event rules run. RivetMSP keeps its own Core flag; RivetIT stores the switch in settings (default on, as before the switch existed). */
    public static function switchOn(?\mysqli $mysqli): bool
    {
        if (!($mysqli instanceof \mysqli)) {
            return true;
        }
        $res = @mysqli_query($mysqli, 'SELECT config_automation_enabled FROM settings WHERE company_id = 1');
        $row = $res ? mysqli_fetch_row($res) : null;

        return $row === null || (int) $row[0] !== 0;
    }

    public static function setSwitch(\mysqli $mysqli, bool $on): void
    {
        mysqli_query($mysqli, 'UPDATE settings SET config_automation_enabled = ' . ($on ? 1 : 0) . ' WHERE company_id = 1');
    }

    // ---------------------------------------------------------------- causal chain

    /** The chain to attach to an event emitted right now, or null when no rule is executing. @return array{id:string,depth:int,rules:string}|null */
    public static function chainForEmit(): ?array
    {
        return self::$active === null ? null : ['id' => self::$active['id'], 'depth' => self::$active['depth'], 'rules' => implode(',', self::$active['rules'])];
    }

    /** @return array{id:string,depth:int,rules:list<int>} */
    private static function chainOf(array $context): array
    {
        $rules = array_values(array_filter(array_map('intval', explode(',', (string) ($context['_chain.rules'] ?? ''))), static fn ($i) => $i > 0));

        return ['id' => preg_match('/^[a-f0-9]{8,32}$/', (string) ($context['_chain.id'] ?? '')) ? (string) $context['_chain.id'] : bin2hex(random_bytes(6)),
            'depth' => max(0, (int) ($context['_chain.depth'] ?? 0)), 'rules' => $rules];
    }

    // ---------------------------------------------------------------- matching

    /** Whether any enabled rule listens for this event (so enrichment and matching can be skipped when nobody does). */
    public function listens(string $event): bool
    {
        $stmt = mysqli_prepare($this->mysqli, 'SELECT 1 FROM automation_rules WHERE trigger_event = ? AND is_enabled = 1 LIMIT 1');
        mysqli_stmt_bind_param($stmt, 's', $event);
        mysqli_stmt_execute($stmt);
        $found = mysqli_fetch_row(mysqli_stmt_get_result($stmt)) !== null;
        mysqli_stmt_close($stmt);

        return $found;
    }

    /** @return list<array<string,mixed>> */
    public function matching(string $event, array $context): array
    {
        $stmt = mysqli_prepare($this->mysqli, 'SELECT * FROM automation_rules WHERE trigger_event = ? AND is_enabled = 1');
        mysqli_stmt_bind_param($stmt, 's', $event);
        mysqli_stmt_execute($stmt);
        $rules = mysqli_fetch_all(mysqli_stmt_get_result($stmt), MYSQLI_ASSOC);
        mysqli_stmt_close($stmt);
        usort($rules, static fn ($a, $b) => [(int) ($a['priority'] ?? 100), (int) $a['rule_id']] <=> [(int) ($b['priority'] ?? 100), (int) $b['rule_id']]);
        $out = [];
        foreach ($rules as $r) {
            if (!ConditionEvaluator::matches($r['condition_json'], $context)) {
                continue;
            }
            $out[] = $r;
            if (!empty($r['stop_on_match'])) {
                break;
            }
        }

        return $out;
    }

    // ---------------------------------------------------------------- running

    /**
     * @param int $attempt which try of the job queue this is (1 = first); $source 'event' (the bus), 'retry' (the queue) or 'manual' (an administrator re-ran it);
     *                     $retryOf the failed run a manual re-run repeats. A manual re-run is not rate limited (a person asked for it) but keeps the loop guard.
     * @return array{rule_id:int, ok:bool, status:string, message:string, run_id:int}
     */
    public function run(int $ruleId, string $event, array $context, int $attempt = 1, string $source = 'event', ?int $retryOf = null): array
    {
        $rule = $this->find($ruleId);
        if ($rule === null || (int) $rule['is_enabled'] !== 1) {
            return ['rule_id' => $ruleId, 'ok' => true, 'status' => 'skipped', 'message' => 'rule is gone or disabled; skipped', 'run_id' => 0];
        }
        $meta = $this->runMeta = ['attempt' => max(1, min(127, $attempt)), 'source' => $attempt > 1 && $source === 'event' ? 'retry' : $source, 'retry_of' => $retryOf, 'context' => $context];
        $chain = self::chainOf($context);
        if (in_array($ruleId, $chain['rules'], true)) {
            return $this->finish($rule, $event, $chain, 'loop_blocked', 'blocked: this rule already ran earlier in the same chain of events (it would trigger itself)', 0);
        }
        if ($chain['depth'] >= self::MAX_DEPTH) {
            return $this->finish($rule, $event, $chain, 'loop_blocked', 'blocked: ' . self::MAX_DEPTH . ' rules already ran in this chain of events', 0);
        }
        $limit = max(1, (int) ($rule['rate_limit_per_min'] ?? self::DEFAULT_RATE));
        if ($source !== 'manual' && $this->recentRuns($ruleId) >= $limit) {
            return $this->finish($rule, $event, $chain, 'throttled', "throttled: more than $limit runs in the last minute", 0);
        }
        $action = ActionRegistry::get((string) $rule['action_type']);
        if ($action === null) {
            return $this->finish($rule, $event, $chain, 'failed', "no handler for action '" . $rule['action_type'] . "'", 0);
        }
        $config = json_decode((string) ($rule['action_config_json'] ?? ''), true);
        $config = is_array($config) ? $config : [];

        $next = ['id' => $chain['id'], 'depth' => $chain['depth'] + 1, 'rules' => array_merge($chain['rules'], [$ruleId])];
        $previous = self::$active;
        self::$active = $next;
        $t0 = microtime(true);
        try {
            $message = $action->execute($this->mysqli, $this->gateway, $config, $context, $rule, false);
            $status = 'ok';
        } catch (\Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 500);
            $status = 'failed';
        } finally {
            self::$active = $previous;
        }
        $this->runMeta = $meta; // an action may have run other rules in this same object (no job queue): the log row is THIS run's

        return $this->finish($rule, $event, $chain, $status, $message, (int) round((microtime(true) - $t0) * 1000));
    }

    /** One line of plain text: control characters and the Unicode line/paragraph separators become spaces. */
    public static function oneLine(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace('/[\x00-\x1f\x7f]/', ' ', $text) ?? $text;

        return preg_replace('/[\x{2028}\x{2029}\x{0085}]/u', ' ', $text) ?? $text;
    }

    /** Writes the run log, and the audit trail row the older "Recent activity" list reads. @return array{rule_id:int, ok:bool, status:string, message:string, run_id:int} */
    private function finish(array $rule, string $event, array $chain, string $status, string $message, int $ms): array
    {
        $ruleId = (int) $rule['rule_id'];
        $message = mb_substr($message, 0, 500);
        if ($status === 'throttled' && $this->recentThrottleLogged($ruleId)) {
            // one "throttled" row per minute is enough; a flood must not fill the log
            return ['rule_id' => $ruleId, 'ok' => true, 'status' => $status, 'message' => $message, 'run_id' => 0];
        }
        $runId = 0;
        try {
            if (rivetTableExistsSafe($this->mysqli, 'automation_rule_runs')) {
                $actions = json_encode([['action' => $rule['action_type'], 'ok' => $status === 'ok', 'message' => $message]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $matched = 1;
                $depth = $chain['depth'];
                $cid = $chain['id'];
                if ($this->hasRetryColumns()) {
                    // a failed run keeps the event it ran with (without the causal chain) so it can be re-run by hand
                    $ctxJson = null;
                    if ($status === 'failed') {
                        $keep = array_filter((array) ($this->runMeta['context'] ?? []), static fn ($k): bool => !str_starts_with((string) $k, '_chain.'), ARRAY_FILTER_USE_KEY);
                        $enc = json_encode($keep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                        $ctxJson = is_string($enc) && strlen($enc) <= self::MAX_STORED_CONTEXT ? $enc : null;
                    }
                    $attempt = (int) ($this->runMeta['attempt'] ?? 1);
                    $source = (string) ($this->runMeta['source'] ?? 'event');
                    $retryOf = $this->runMeta['retry_of'] ?? null;
                    $stmt = mysqli_prepare($this->mysqli, 'INSERT INTO automation_rule_runs (rule_id, event_type, matched, status, actions_json, message, duration_ms, chain_id, chain_depth, context_json, attempt, trigger_source, retry_of_run_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    mysqli_stmt_bind_param($stmt, 'isisssisisisi', $ruleId, $event, $matched, $status, $actions, $message, $ms, $cid, $depth, $ctxJson, $attempt, $source, $retryOf);
                } else {
                    $stmt = mysqli_prepare($this->mysqli, 'INSERT INTO automation_rule_runs (rule_id, event_type, matched, status, actions_json, message, duration_ms, chain_id, chain_depth) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
                    mysqli_stmt_bind_param($stmt, 'isisssisi', $ruleId, $event, $matched, $status, $actions, $message, $ms, $cid, $depth);
                }
                mysqli_stmt_execute($stmt);
                $runId = (int) mysqli_insert_id($this->mysqli);
                mysqli_stmt_close($stmt);
            }
            // Written straight to the audit table (not through the after-log hook) so a rule's own record can never trigger rules again.
            $stmt = mysqli_prepare($this->mysqli, "INSERT INTO audit_events (event_type, entity_type, entity_id, action, summary, metadata_json) VALUES ('automation.rule_fired', 'automation_rule', ?, ?, ?, ?)");
            $id = (string) $ruleId;
            $action = $status === 'ok' ? 'ok' : ($status === 'failed' ? 'failed' : $status);
            // IT-RT15: the message can carry an e-mailed ticket subject: no line break of any kind (C0, DEL, U+2028/2029, U+0085) may reach the exported/tailed audit trail
            $summary = mb_substr(self::oneLine("Rule '" . $rule['name'] . "' on $event: $message"), 0, 500);
            $meta = json_encode(['event' => $event, 'rule_id' => $ruleId, 'status' => $status], JSON_UNESCAPED_SLASHES);
            mysqli_stmt_bind_param($stmt, 'ssss', $id, $action, $summary, $meta);
            mysqli_stmt_execute($stmt);
            mysqli_stmt_close($stmt);
        } catch (\Throwable $e) {
            // the record is best effort
        }

        // throttled / loop_blocked are decisions, not failures: they must not be retried by the job queue
        return ['rule_id' => $ruleId, 'ok' => $status !== 'failed', 'status' => $status, 'message' => $message, 'run_id' => $runId];
    }

    /** @var array<string,mixed> attempt / source / retry_of / context of the run in progress (for the run log row) */
    private array $runMeta = [];
    private ?bool $retryColumns = null;

    /** Whether automation_rule_runs has the 2.6.220 columns (so code deployed before the update still logs runs). */
    private function hasRetryColumns(): bool
    {
        if ($this->retryColumns === null) {
            $res = @mysqli_query($this->mysqli, "SHOW COLUMNS FROM automation_rule_runs LIKE 'context_json'");
            $this->retryColumns = (bool) ($res && mysqli_num_rows($res) > 0);
        }

        return $this->retryColumns;
    }

    /**
     * Runs a FAILED run again by hand (Event rules > History > Run again, or POST /api/v1/automation_rules/runs/{id}/retry). Uses the event the run was
     * made with, as a new run (source 'manual', retry_of = the failed run). Refused when the run did not fail, kept no event (it was too big, or predates
     * the update), the rule is gone or off, or a later retry of it already succeeded (so a double click cannot repeat a ticket or an email).
     * @return array{rule_id:int, ok:bool, status:string, message:string, run_id:int} @throws \InvalidArgumentException with a message safe to show an administrator
     */
    public function rerun(int $runId, ?int $byUserId = null): array
    {
        if (!$this->hasRetryColumns()) {
            throw new \InvalidArgumentException('Run the database update first.');
        }
        $stmt = mysqli_prepare($this->mysqli, 'SELECT * FROM automation_rule_runs WHERE run_id = ?');
        mysqli_stmt_bind_param($stmt, 'i', $runId);
        mysqli_stmt_execute($stmt);
        $run = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);
        if (!$run) {
            throw new \InvalidArgumentException('That run no longer exists.');
        }
        if ($run['status'] !== 'failed') {
            throw new \InvalidArgumentException('Only a failed run can be run again.');
        }
        $ctx = json_decode((string) ($run['context_json'] ?? ''), true);
        if (!is_array($ctx)) {
            throw new \InvalidArgumentException('This run did not keep its event (it is older than the update, or the event was too large), so it cannot be run again. Trigger the event again instead.');
        }
        $rule = $this->find((int) $run['rule_id']);
        if ($rule === null || (int) $rule['is_enabled'] !== 1) {
            throw new \InvalidArgumentException('The rule is deleted or switched off. Switch it on first.');
        }
        $done = mysqli_fetch_row(mysqli_query($this->mysqli, 'SELECT run_id FROM automation_rule_runs WHERE retry_of_run_id = ' . $runId . " AND status = 'ok' LIMIT 1"));
        if ($done) {
            throw new \InvalidArgumentException('This run was already repeated successfully (run #' . (int) $done[0] . ').');
        }
        $ctx = array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $ctx);
        $result = $this->run((int) $run['rule_id'], (string) $run['event_type'], $ctx, 1, 'manual', $runId);
        try {
            $this->gateway->audit('automation.rule_rerun', $byUserId, 'automation_rule', (int) $run['rule_id'], 'rerun', mb_substr("Run #$runId of rule '" . $rule['name'] . "' repeated by hand: " . $result['status'], 0, 480), ['rule_id' => (int) $run['rule_id'], 'run_id' => $runId, 'new_run_id' => $result['run_id']]);
        } catch (\RivetCore\Database\TransactionLostException $lost) { throw $lost; } catch (\Throwable $e) {
            // the audit row is best effort
        }

        return $result;
    }

    private function recentRuns(int $ruleId): int
    {
        if (!rivetTableExistsSafe($this->mysqli, 'automation_rule_runs')) {
            return 0;
        }
        $row = mysqli_fetch_row(mysqli_query($this->mysqli, "SELECT COUNT(*) FROM automation_rule_runs WHERE rule_id = $ruleId AND status IN ('ok','failed') AND created_at >= NOW() - INTERVAL 60 SECOND"));

        return (int) ($row[0] ?? 0);
    }

    private function recentThrottleLogged(int $ruleId): bool
    {
        if (!rivetTableExistsSafe($this->mysqli, 'automation_rule_runs')) {
            return false;
        }

        return (bool) mysqli_fetch_row(mysqli_query($this->mysqli, "SELECT 1 FROM automation_rule_runs WHERE rule_id = $ruleId AND status = 'throttled' AND created_at >= NOW() - INTERVAL 60 SECOND LIMIT 1"));
    }

    // ---------------------------------------------------------------- test (dry run)

    /**
     * What the rule would do for this event, changing nothing. Works on a saved rule (by id) or an unsaved form (a rule-shaped array).
     * @param array<string,mixed> $rule rule row (rule_id may be 0)
     * @return array{matched:bool, valid:bool, conditions:list<array{text:string,ok:bool}>, guard:string|null, action:array{ok:bool, message:string}|null}
     */
    public function test(array $rule, string $event, array $context): array
    {
        $explain = ConditionEvaluator::explain($rule['condition_json'] ?? null, $context);
        $out = ['matched' => $explain['matched'], 'valid' => $explain['valid'], 'conditions' => $explain['details'], 'guard' => null, 'action' => null];
        if (($rule['trigger_event'] ?? $event) !== $event) {
            $out['guard'] = 'This rule listens for ' . $rule['trigger_event'] . ', not ' . $event . ', so it would not run.';
            $out['matched'] = false;
        }
        if (!$out['matched']) {
            return $out;
        }
        $chain = self::chainOf($context);
        $ruleId = (int) ($rule['rule_id'] ?? 0);
        if ($ruleId > 0 && in_array($ruleId, $chain['rules'], true)) {
            $out['guard'] = 'Loop guard: this rule already ran earlier in the same chain of events.';

            return $out;
        }
        if ($ruleId > 0 && $this->recentRuns($ruleId) >= max(1, (int) ($rule['rate_limit_per_min'] ?? self::DEFAULT_RATE))) {
            $out['guard'] = 'Rate limit: the rule is throttled right now (too many runs in the last minute).';

            return $out;
        }
        $action = ActionRegistry::get((string) ($rule['action_type'] ?? ''));
        if ($action === null) {
            $out['action'] = ['ok' => false, 'message' => 'Unknown action.'];

            return $out;
        }
        $config = $rule['action_config'] ?? json_decode((string) ($rule['action_config_json'] ?? ''), true);
        try {
            $out['action'] = ['ok' => true, 'message' => $action->execute($this->mysqli, $this->gateway, is_array($config) ? $config : [], $context, $rule, true)];
        } catch (\Throwable $e) {
            $out['action'] = ['ok' => false, 'message' => 'Would fail: ' . mb_substr($e->getMessage(), 0, 300)];
        }

        return $out;
    }

    // ---------------------------------------------------------------- save

    /** The administrator saving a rule: the web session, else the mobile API token's user; 0 when neither (CLI/tests). */
    public static function currentAuthorId(): int
    {
        $id = (int) ($_SESSION['user_id'] ?? 0);
        if ($id <= 0 && isset($GLOBALS['api_user_id'])) {
            $id = (int) $GLOBALS['api_user_id'];
        }

        return max(0, $id);
    }

    /**
     * Creates or updates a rule from validated input. @param array<string,mixed> $input the action's raw form values
     * @return int rule id @throws \InvalidArgumentException with a message safe to show an administrator
     */
    public function save(?int $id, string $name, string $trigger, array $conditionModel, string $actionKey, array $input, bool $enabled, int $priority = 100, bool $stopOnMatch = false, int $rate = self::DEFAULT_RATE): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 200) {
            throw new \InvalidArgumentException('Give the rule a name (up to 200 characters).');
        }
        $trigger = trim($trigger);
        if (!preg_match('/^[a-z0-9_.]{1,150}$/', $trigger)) {
            throw new \InvalidArgumentException('Choose the event that triggers the rule.');
        }
        $action = ActionRegistry::get($actionKey);
        if ($action === null) {
            throw new \InvalidArgumentException('Choose what the rule does.');
        }
        if (in_array($actionKey, ActionRegistry::TICKET_ACTIONS, true) && !self::eventHasTicket($trigger)) {
            throw new \InvalidArgumentException('"' . $action->label() . '" needs an event that is about a ticket (for example ticket.created); ' . $trigger . ' is not.');
        }
        if ($priority < 1 || $priority > 9999 || $rate < 1 || $rate > 1000) {
            throw new \InvalidArgumentException('Priority must be 1-9999 and the rate limit 1-1000 runs per minute.');
        }
        $validated = $action->validate($this->mysqli, $input, $trigger);
        // IT-DS-156: remember who saved the rule. At run time an action that acts for a technician is the INTERSECTION of that technician and this
        // author (see AbstractAction::authorMayWorkClient). No column is needed: it rides in the action config.
        $validated['_author_user_id'] = self::currentAuthorId();
        $cfg = json_encode($validated, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $cond = ConditionEvaluator::serialize($conditionModel);
        $on = $enabled ? 1 : 0;
        $stop = $stopOnMatch ? 1 : 0;
        if ($id === null) {
            $stmt = mysqli_prepare($this->mysqli, 'INSERT INTO automation_rules (name, trigger_event, condition_json, action_type, action_config_json, is_enabled, priority, stop_on_match, rate_limit_per_min) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
            mysqli_stmt_bind_param($stmt, 'sssssiiii', $name, $trigger, $cond, $actionKey, $cfg, $on, $priority, $stop, $rate);
            mysqli_stmt_execute($stmt);
            $id = (int) mysqli_insert_id($this->mysqli);
            mysqli_stmt_close($stmt);

            return $id;
        }
        if ($this->find($id) === null) {
            throw new \InvalidArgumentException('That rule no longer exists.');
        }
        $stmt = mysqli_prepare($this->mysqli, 'UPDATE automation_rules SET name = ?, trigger_event = ?, condition_json = ?, action_type = ?, action_config_json = ?, is_enabled = ?, priority = ?, stop_on_match = ?, rate_limit_per_min = ? WHERE rule_id = ?');
        mysqli_stmt_bind_param($stmt, 'sssssiiiii', $name, $trigger, $cond, $actionKey, $cfg, $on, $priority, $stop, $rate, $id);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);

        return $id;
    }

    /** Whether events of this type carry a ticket (ticket.* and catalog.request_*). */
    public static function eventHasTicket(string $event): bool
    {
        return str_starts_with($event, 'ticket.') || str_starts_with($event, 'catalog.request_');
    }

    /** @return array<string,mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = mysqli_prepare($this->mysqli, 'SELECT * FROM automation_rules WHERE rule_id = ?');
        mysqli_stmt_bind_param($stmt, 'i', $id);
        mysqli_stmt_execute($stmt);
        $row = mysqli_fetch_assoc(mysqli_stmt_get_result($stmt));
        mysqli_stmt_close($stmt);

        return $row ?: null;
    }
}

/** Table check without the event bus helper (this class must work in tests that do not load includes/event_bus.php). */
function rivetTableExistsSafe(\mysqli $mysqli, string $table): bool
{
    static $cache = [];
    $key = spl_object_id($mysqli) . ':' . $table;
    if (!array_key_exists($key, $cache)) {
        $res = @mysqli_query($mysqli, "SHOW TABLES LIKE '" . mysqli_real_escape_string($mysqli, $table) . "'");
        $cache[$key] = (bool) ($res && mysqli_num_rows($res) > 0);
    }

    return $cache[$key];
}

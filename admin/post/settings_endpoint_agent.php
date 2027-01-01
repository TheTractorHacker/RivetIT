<?php

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

/*
 * Administration > Endpoint agent: form handlers. CSRF, the Referer-based dispatch of admin/post.php, $_POST extraction and flash messages are
 * RivetIT's; every validation, authorization decision, database write and audit entry is RivetCore\Rmm (rivet/rivet-core): RmmAdmin for the
 * settings, binaries, releases, installers and signing key, TechnicianActions for devices and enrollment tokens.
 */

require_once dirname(__DIR__, 2) . '/includes/rmm_device_actions.php';   // rc.60: rivetRmmManagedExternallyPosted()
require_once dirname(__DIR__, 2) . '/includes/rmm_bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/rmm_check_schedule.php';
require_once dirname(__DIR__, 2) . '/includes/rmm_mesh_cards.php';   // RIVET_RMM_MESH_PLATFORMS (26.10.53)
require_once dirname(__DIR__, 2) . '/includes/rmm_data_store_cli.php';   // RivetCore 1.0.0-rc.41 (issue #89 phase 4): the migration/verify CLI launcher

use RivetCore\Rmm\Technician\ActionResult;

mysqli_report(MYSQLI_REPORT_OFF);

// 26.10.56: the page is tabs. A form posts the tab it sits in (ea_tab); a plain redirect() goes back to that tab (the hash is not sent in a Referer).
if (isset($_POST['ea_tab']) && is_string($_POST['ea_tab']) && preg_match('/^(overview|updates|checks|remote|inventory|patching|software|security)$/', $_POST['ea_tab'])) {
    $_SERVER['HTTP_REFERER'] = 'settings_endpoint_agent.php#tab-' . $_POST['ea_tab'];
}

/** Whole-number field clamped to a range. */
function ea_post_int(string $k, int $min, int $max, int $default): int
{
    $v = $_POST[$k] ?? null;
    return is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
}

/** Flash the outcome of an action and return to the page. */
function ea_flash_result(ActionResult $r, ?string $okText = null): void
{
    flash_alert(nullable_htmlentities($r->ok ? ($okText ?? $r->message) : $r->message), $r->ok ? 'success' : 'error');
    redirect();
}

$rmm = rivetRmmModule();
$ea_admin = $rmm->admin();
$ea_tech = $rmm->technician();
$ea_who = rivetRmmPrincipal((int) $session_user_id, (string) $session_name);

/*
 * Agent updates (RivetIT 26.10.52): the GitHub release feed card. `agent_feed` names the action: check (read the release list), save_repo, plan / step (JSON, one file at a time so the page can show
 * progress), publish (the no-JavaScript path: every file in one request). All of them are administrator only (admin/post.php runs this file only for an administrator, and RmmAdmin checks
 * rmm.binary.publish again for what it stores), CSRF-checked, and audited. The rules (what may be contacted, checksums before storing) are in includes/rmm_agent_feed.php.
 */
if (isset($_POST['agent_feed'])) {
    require_once dirname(__DIR__, 2) . '/includes/rmm_agent_feed.php';
    require_once dirname(__DIR__, 2) . '/includes/rmm_agent_feed_ui.php';
    require_once dirname(__DIR__, 2) . '/includes/rmm_build_host_ui.php';   // 26.10.57: Build on my build host (bh_* actions)
    require_once dirname(__DIR__, 2) . '/includes/rmm_agent_build.php';   // 26.10.55: Build a new version (token, dispatch, progress, publish when built)
    $af_action = (string) $_POST['agent_feed'];
    $af_json = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    $af_reply = static function (bool $ok, string $message, array $extra = [], int $http = 200) use ($af_json): void {
        if ($af_json) {
            http_response_code($http);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            echo json_encode(['success' => $ok, 'message' => $message] + $extra);
            exit;
        }
        flash_alert(nullable_htmlentities($message), $ok ? 'success' : 'error');
        redirect('settings_endpoint_agent.php#agent-updates');
        exit;
    };
    $af_tok = $_POST['csrf_token'] ?? null;
    if (!is_string($af_tok) || $af_tok === '' || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $af_tok)) {
        $af_reply(false, 'Invalid CSRF token. Reload the page and try again.', [], 403);
    }
    $af_opt = rivetAgentFeedOptions(['ring' => $_POST['ring'] ?? 'stable', 'rollout_pct' => $_POST['rollout_pct'] ?? 100, 'activate' => isset($_POST['activate']), 'offer' => isset($_POST['offer'])]);
    $af_tag = is_string($_POST['tag'] ?? null) ? trim($_POST['tag']) : '';
    $af_card = static fn (?array $reveal = null): string => rivetAgentFeedCard($mysqli, $rmm, ['csrf' => (string) $_SESSION['csrf_token'], 'module_on' => $rmm->enabled(), 'service_ok' => $rmm->readModel()->settingsSummary()['service_base'] !== null, 'bh_reveal' => $reveal]);
    switch ($af_action) {
        case 'check':
            $af = rivetAgentFeedRefresh($mysqli, true);
            logAction('Endpoint Agent', 'Agent Feed Checked', "$session_name pressed Check for updates (" . ($af['ok'] ? 'ok' : 'failed') . '): ' . $af['message']);
            $af_reply($af['ok'], $af['message'], $af_json ? ['html' => $af_card()] : []);
            // no break: af_reply exits

        case 'save_repo':
            $repo = is_string($_POST['repo'] ?? null) ? trim($_POST['repo']) : '';
            if ($repo !== RIVET_AGENT_FEED_DEFAULT_REPO && empty($_POST['confirm_repo'])) {
                $af_reply(false, 'Tick "I trust this repository" to use a repository other than ' . RIVET_AGENT_FEED_DEFAULT_REPO . '. Nothing was saved.', [], 422);
            }
            $old = rivetAgentFeedRepo($mysqli);
            $err = rivetAgentFeedSetRepo($mysqli, $repo);
            if ($err !== null) {
                $af_reply(false, $err, [], 422);
            }
            logAction('Endpoint Agent', 'Agent Feed Repository Changed', "$session_name changed the agent release repository from $old to $repo");
            $af_dropped = $old !== $repo && rivetAgentBuildHasToken($mysqli);
            if ($af_dropped) {   // the GitHub token was made for the old repository
                rivetAgentBuildClearToken($mysqli);
                logAction('Endpoint Agent', 'Agent Build Token Removed', "$session_name's GitHub token was removed because the release repository changed");
            }
            $af_reply(true, 'Saved. Press "Check for updates" to read the releases of ' . $repo . '.' . ($af_dropped ? ' The saved GitHub token was removed (it belonged to the old repository).' : ''), $af_json ? ['html' => $af_card()] : []);

        case 'build_save_token':
            $err = rivetAgentBuildSaveToken($mysqli, is_string($_POST['gh_token'] ?? null) ? $_POST['gh_token'] : '', (int) $session_user_id);
            if ($err !== null) {
                $af_reply(false, $err, [], 422);
            }
            logAction('Endpoint Agent', 'Agent Build Token Saved', "$session_name saved the GitHub token for agent builds (stored encrypted)");
            $af_reply(true, 'The token is saved (encrypted). Press "Test token" to check it.', $af_json ? ['html' => $af_card()] : []);

        case 'build_clear_token':
            rivetAgentBuildClearToken($mysqli);
            logAction('Endpoint Agent', 'Agent Build Token Removed', "$session_name removed the GitHub token for agent builds");
            $af_reply(true, 'The token was removed from this server.', $af_json ? ['html' => $af_card()] : []);

        case 'build_test_token':
            $bt = rivetAgentBuildTestToken($mysqli);
            logAction('Endpoint Agent', 'Agent Build Token Tested', "$session_name tested the GitHub token (" . ($bt['ok'] ? 'ok' : 'failed') . ')');
            $af_reply($bt['ok'], $bt['message'], $af_json ? ['html' => $af_card()] : []);

        case 'build_start':
            $bv = is_string($_POST['version'] ?? null) ? trim($_POST['version']) : '';
            $bs = rivetAgentBuildStart($mysqli, $bv, !empty($_POST['build_auto']) ? $af_opt : null, (int) $session_user_id);
            logAction('Endpoint Agent', $bs['ok'] ? 'Agent Build Started' : 'Agent Build Refused', "$session_name asked for agent version " . substr(preg_replace('/[^0-9A-Za-z.-]/', '?', $bv), 0, 40) . ($bs['ok'] ? (!empty($_POST['build_auto']) ? ' (publish when built)' : '') : ': ' . substr($bs['message'], 0, 200)));
            $af_reply($bs['ok'], $bs['message'], $af_json ? ['html' => $af_card()] : [], $bs['ok'] ? 200 : 422);

        case 'build_status':   // the card asks every few seconds while a build runs (or a finished one waits to be published)
            $bt = rivetAgentBuildTick($mysqli, $rmm, false);
            $br = rivetAgentBuildRow($mysqli);
            $af_reply(true, $bt['message'] !== '' ? $bt['message'] : (string) $br['run_note'], ['state' => (string) $br['run_state'], 'changed' => $bt['changed'], 'active' => rivetAgentBuildIsActive($br) || rivetAgentBuildAutoPending($br),
                'url' => rivetAgentBuildRunUrl($br), 'html' => $bt['changed'] ? $af_card() : '']);

        // ---- Build on my build host (26.10.57). Administrators only (this file), CSRF checked above; ids are validated as whole numbers and looked up, never trusted.
        case 'bh_add':
        case 'bh_rotate':
            $bh_name = '';
            $bh_token = null;
            if ($af_action === 'bh_add') {
                $r = rivetBuildHostCreate($mysqli, is_string($_POST['name'] ?? null) ? $_POST['name'] : '', (int) $session_user_id);
                if (!$r['ok']) {
                    $af_reply(false, $r['message'], [], 422);
                }
                $bh_name = trim((string) $_POST['name']);
                $bh_token = $r['token'];
                logAction('Endpoint Agent', 'Agent Build Host Added', "$session_name added the build host \"" . rivetBuildHostClean($bh_name, 80) . '" (host #' . (int) $r['host_id'] . ')');
            } else {
                $bh_row = rivetBuildHostGet($mysqli, (int) ($_POST['host_id'] ?? 0));
                $bh_token = $bh_row ? rivetBuildHostRotate($mysqli, (int) $bh_row['host_id']) : null;
                if ($bh_token === null) {
                    $af_reply(false, 'That build host does not exist.', [], 404);
                }
                $bh_name = (string) $bh_row['name'];
                logAction('Endpoint Agent', 'Agent Build Host Token Replaced', "$session_name made a new token for the build host \"" . rivetBuildHostClean($bh_name, 80) . '" (host #' . (int) $bh_row['host_id'] . '); the old token stopped working');
            }
            $bh_reveal = ['name' => $bh_name, 'token' => $bh_token];
            if ($af_json) {   // the token goes to this one answer only
                $af_reply(true, 'Copy the token now: it is shown only once.', ['html' => $af_card($bh_reveal), 'reveal' => true]);
            }
            $_SESSION['bh_reveal_once'] = $bh_reveal;   // no JavaScript: the next page shows it once
            $af_reply(true, 'Copy the token shown in the Build a new version box now: it is shown only once.');

        case 'bh_enable':
        case 'bh_disable':
        case 'bh_delete':
            $bh_row = rivetBuildHostGet($mysqli, (int) ($_POST['host_id'] ?? 0));
            if (!$bh_row) {
                $af_reply(false, 'That build host does not exist.', [], 404);
            }
            if ($af_action === 'bh_delete') {
                rivetBuildHostDelete($mysqli, (int) $bh_row['host_id']);
            } else {
                rivetBuildHostSetEnabled($mysqli, (int) $bh_row['host_id'], $af_action === 'bh_enable');
            }
            logAction('Endpoint Agent', ['bh_enable' => 'Agent Build Host Enabled', 'bh_disable' => 'Agent Build Host Disabled', 'bh_delete' => 'Agent Build Host Deleted'][$af_action], "$session_name changed the build host \"" . rivetBuildHostClean((string) $bh_row['name'], 80) . '" (host #' . (int) $bh_row['host_id'] . ')');
            $af_reply(true, ['bh_enable' => 'The build host is enabled.', 'bh_disable' => 'The build host is disabled and its token no longer works.', 'bh_delete' => 'The build host was deleted.'][$af_action], $af_json ? ['html' => $af_card()] : []);

        case 'bh_request':
            $bs = rivetBuildHostRequest($mysqli, (int) ($_POST['host_id'] ?? 0), is_string($_POST['version'] ?? null) ? trim($_POST['version']) : '', is_string($_POST['source_ref'] ?? null) ? trim($_POST['source_ref']) : 'main',
                !empty($_POST['build_auto']) ? $af_opt : null, (int) $session_user_id, $af_opt);
            logAction('Endpoint Agent', $bs['ok'] ? 'Agent Build Host Job Requested' : 'Agent Build Host Job Refused', "$session_name asked for agent version " . substr(preg_replace('/[^0-9A-Za-z.-]/', '?', (string) ($_POST['version'] ?? '')), 0, 40)
                . ' on a build host' . ($bs['ok'] ? (!empty($_POST['build_auto']) ? ' (publish when built)' : '') : ': ' . substr($bs['message'], 0, 200)));
            $af_reply($bs['ok'], $bs['message'], $af_json ? ['html' => $af_card()] : [], $bs['ok'] ? 200 : 422);

        case 'bh_cancel':
            $bh_ok = rivetBuildHostCancel($mysqli, (int) ($_POST['job_id'] ?? 0), 'Cancelled by ' . rivetBuildHostClean((string) $session_name, 60) . '.');
            logAction('Endpoint Agent', 'Agent Build Host Job Cancelled', "$session_name cancelled build job #" . (int) ($_POST['job_id'] ?? 0) . ($bh_ok ? '' : ' (nothing to cancel)'));
            $af_reply($bh_ok, $bh_ok ? 'The build was cancelled.' : 'That build is not running any more.', $af_json ? ['html' => $af_card()] : [], $bh_ok ? 200 : 422);

        case 'bh_publish':
            $bp = rivetBuildHostPublish($mysqli, $rmm, (int) ($_POST['job_id'] ?? 0), ['id' => (int) $session_user_id, 'name' => (string) $session_name]);
            $af_reply($bp['ok'], $bp['message'], $af_json ? ['html' => $af_card()] : [], $bp['ok'] ? 200 : 422);

        case 'bh_status':   // the card asks every few seconds while a build runs on a build host; it gets the hosts and jobs only
            rivetBuildHostSweep($mysqli);
            $bh_open = rivetBuildHostJobs($mysqli, ['open' => true, 'limit' => 1]) !== [];
            $af_reply(true, '', ['active' => $bh_open, 'html' => rivetBuildHostLive($mysqli, ['csrf' => (string) $_SESSION['csrf_token']])]);

        case 'plan':
            $rel = rivetAgentFeedFindRelease($mysqli, $af_tag);
            if ($rel === null) {
                $af_reply(false, 'That release is not in the list. Press "Check for updates" first.', [], 404);
            }
            $af_reply(true, 'Plan for ' . $af_tag, ['tag' => $af_tag, 'steps' => array_map(static fn (array $p): array => ['asset' => $p['asset'], 'kind' => $p['kind'], 'arch' => $p['arch'], 'store' => $p['store'], 'size' => $p['size'], 'label' => rivetAgentFeedKindLabel($p['kind'], $p['arch'])], rivetAgentFeedPlan($rel))]);

        case 'step':
            $asset = is_string($_POST['asset'] ?? null) ? trim($_POST['asset']) : '';
            $lk = mysqli_query($mysqli, "SELECT GET_LOCK(" . RIVET_AGENT_FEED_LOCK_SQL . ", 0)");
            if (!$lk || (int) mysqli_fetch_row($lk)[0] !== 1) {
                $af_reply(false, 'Another publish is running. Wait for it to finish.', ['status' => 'refused', 'asset' => $asset], 409);
            }
            try {
                $sr = rivetAgentFeedStep($mysqli, $rmm, $ea_who, $af_tag, $asset, $af_opt);
            } finally {
                mysqli_query($mysqli, "SELECT RELEASE_LOCK(" . RIVET_AGENT_FEED_LOCK_SQL . ")");
            }
            $af_reply($sr['ok'], $sr['message'], ['status' => $sr['status'], 'asset' => $sr['asset']], $sr['ok'] ? 200 : ($sr['status'] === 'failed' ? 502 : 422));

        case 'finish':   // the page's script says every step ran: one audit line for the whole publish and the refreshed card
            logAction('Endpoint Agent', 'Agent Feed Publish', "$session_name published $af_tag from the Agent updates card (" . substr(preg_replace('/[^\x20-\x7e]/', '?', (string) ($_POST['summary'] ?? '')), 0, 300) . ')');
            $af_reply(true, 'Done.', ['html' => $af_card()]);

        case 'publish':
            $pr = rivetAgentFeedPublishAll($mysqli, $rmm, $ea_who, $af_tag, $af_opt);
            $lines = array_map(static fn (array $s): string => ($s['ok'] ? 'OK: ' : 'NOT DONE: ') . $s['message'], $pr['steps']);
            $af_reply($pr['ok'], $pr['message'] . ($lines ? ' ' . implode(' ', $lines) : ''), $af_json ? ['steps' => $pr['steps'], 'html' => $af_card()] : []);

        default:
            $af_reply(false, 'Unknown action.', [], 422);
    }
}

// The module switch (Administration > Endpoint agent > RMM module). Works while the module is off: turning it on is one of its operations.
if (isset($_POST['rmm_module_switch'])) {
    validateCSRFToken($_POST['csrf_token']);
    $r = ($_POST['rmm_module_switch'] ?? '') === 'on' ? $ea_admin->enable($ea_who) : $ea_admin->disable($ea_who);
    if ($r->ok && ($_POST['rmm_module_switch'] ?? '') === 'on' && !empty($_POST['feature_preset'])) {
        $p = $ea_admin->applyFeaturePreset($ea_who, (string) $_POST['feature_preset']);
        if (!$p->ok) {
            ea_flash_result($p);
        }
    }
    rivetRmmInstantSync($rmm, $mysqli);   // switched off, or a preset without it: end the held connections
    if (!$rmm->syncState() && rivetRmmStateDir() !== null) {
        flash_alert('The module state file could not be written (' . nullable_htmlentities((string) rivetRmmStateDir()) . '). Make that directory writable by the web server user, then save the switch again.', 'warning');
    }
    ea_flash_result($r, ($_POST['rmm_module_switch'] ?? '') === 'on' ? 'RMM module switched on.' : 'RMM module switched off. Nothing was deleted; enrolled agents back off and come back by themselves when it is switched on again.');
}

if (isset($_POST['save_feature_preset'])) {
    validateCSRFToken($_POST['csrf_token']);
    $r = $ea_admin->applyFeaturePreset($ea_who, (string) ($_POST['feature_preset'] ?? ''));
    rivetRmmInstantSync($rmm, $mysqli);
    ea_flash_result($r);
}

// Instant "Run now" (docs/INSTANT_RUN.md): the `instant_jobs` switch, off by default. Administrator only (admin/post.php), CSRF-checked, saved and audited by RivetCore.
// The switch starts nothing on the server: the service and the web route are set up there, as root.
if (isset($_POST['save_instant_delivery'])) {
    validateCSRFToken($_POST['csrf_token']);
    $cur = $rmm->readModel()->settingsSummary();
    $want = !empty($_POST['feature_instant_jobs']);
    if ($want === !empty($cur['features']['instant_jobs'])) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    if ($want && empty($cur['features']['jobs'])) {
        flash_alert('Jobs are switched off, so there is nothing to deliver. Nothing was saved.', 'error');
        redirect();
    }
    $features = $cur['features'];
    $features['instant_jobs'] = $want;
    $r = $ea_admin->saveSettings($ea_who, ['features_json' => $features]);
    if ($r->ok) {
        rivetRmmInstantSync($rmm, $mysqli);
        $rmm->syncState();
        logAction('Endpoint Agent', 'Instant Run Now ' . ($want ? 'Enabled' : 'Disabled'), "$session_name switched instant Run now " . ($want ? 'on' : 'off'));
    }
    ea_flash_result($r, 'Instant Run now is ' . ($want ? 'on. Agents connect after their next check-in.' : 'off.'));
}

// Live preview of the check options (RivetIT 26.10.53): builds and validates the list exactly as Save does, answers JSON, saves nothing. Administrator only (admin/post.php), CSRF-checked.
if (isset($_POST['cs_preview'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $cs_tok = $_POST['csrf_token'] ?? null;
    if (!is_string($cs_tok) || $cs_tok === '' || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $cs_tok)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'errors' => ['Invalid CSRF token. Reload the page and try again.']]);
        exit;
    }
    if (($_POST['cs_defaults'] ?? '') === '1') {
        $cs = ['list' => \RivetCore\Rmm\Settings\RmmSettings::defaultChecks(), 'errors' => [], 'warnings' => []];
    } else {
        $cs = rivetCsBuild($_POST['cs'] ?? null, $rmm->readModel()->settingsSummary()['checks']);
    }
    $csList = $cs['list'];
    echo json_encode(['success' => $csList !== null, 'errors' => $cs['errors'], 'warnings' => $cs['warnings'],
        'summary' => $csList === null ? '' : rivetCsSummary($csList), 'lines' => $csList === null ? [] : array_map('rivetCsDescribe', $csList),
        'json' => $csList === null ? '' : json_encode(\RivetCore\Rmm\Settings\ChecksValidator::toWire($csList), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);
    exit;
}

if (isset($_POST['save_agent_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $in = ['enabled' => isset($_POST['enabled']) ? 1 : 0];
    foreach (['service_url', 'check_in_interval_s', 'collect_interval_s', 'offline_after_s', 'stale_after_s', 'failure_debounce', 'recovery_debounce', 'retention_days',
        'job_retention_days', 'job_output_max_bytes', 'job_default_timeout_s', 'job_max_timeout_s', 'job_expiry_s', 'job_ack_timeout_s', 'job_max_attempts',
        'enroll_max_ttl_h', 'unmatched_policy', 'coexistence_policy', 'ca_pem'] as $k) {
        if (isset($_POST[$k])) {
            $in[$k] = is_string($_POST[$k]) ? $_POST[$k] : '';
        }
    }
    // RivetIT 26.10.53: the check schedule is built HERE from the plain-language options (includes/rmm_check_schedule.php). A raw `checks_json` field is not read any more:
    // nothing the browser sends is a check definition. "Restore defaults" clears the stored list (the built-in one applies); otherwise the list is rebuilt from the options
    // and the stored list, validated by RivetCore, and a refusal saves nothing at all.
    if (($_POST['cs_defaults'] ?? '') === '1') {
        $in['checks_json'] = '';
    } elseif (array_key_exists('cs', $_POST)) {
        $cs = rivetCsBuild($_POST['cs'], $rmm->readModel()->settingsSummary()['checks']);
        if ($cs['list'] === null) {
            flash_alert(nullable_htmlentities('The check options were not saved: ' . implode(' ', $cs['errors'])), 'error');
            redirect();
        }
        $in['checks_json'] = json_encode($cs['list']);
    }
    ea_flash_result($ea_admin->saveSettings($ea_who, $in));
}

// RivetCore 1.0.0-rc.24: "Clean up checks that no longer apply". Administrator only (admin/post.php), CSRF-checked, idempotent, audited. First the stored schedule gets its per-OS
// targeting (services from the Windows/Linux table), then Core removes every check row a device is no longer given and resolves its open alert as `not_applicable` (system, no ticket).
if (isset($_POST['cleanup_stale_checks'])) {
    validateCSRFToken($_POST['csrf_token']);
    require_once dirname(__DIR__, 2) . '/includes/rmm_check_cleanup.php';
    $up = rivetRmmUpgradeScheduleOs($mysqli);
    $res = rivetRmmCleanupChecks($mysqli);
    logAction('Endpoint Agent', 'Stale Checks Cleaned Up', "$session_name cleaned up checks that no longer apply: {$res['removed']} check(s) removed on {$res['devices']} device(s)" . ($up > 0 ? ", $up scheduled service check(s) given an OS" : ''));
    flash_alert($res['removed'] > 0
        ? 'Cleaned up ' . (int) $res['removed'] . ' check' . ($res['removed'] === 1 ? '' : 's') . ' that no longer apply (' . (int) $res['devices'] . ' devices looked at). Their open alerts were closed.'
        : 'Nothing to clean up: no device holds a check it is no longer given (' . (int) $res['devices'] . ' devices looked at).', 'success');
    redirect();
}

// "Allow Linux devices to enroll": Core's DeviceValidator only admits os=linux when the edition passes allow_linux (includes/rmm_bootstrap.php reads this switch). Administrator only, audited.
if (isset($_POST['save_platforms'])) {
    validateCSRFToken($_POST['csrf_token']);
    $pl_want = !empty($_POST['allow_linux']) ? '1' : '0';
    $pl_cur = \ITFlow\Platform\PlatformSettings::get($mysqli, 'rmm_allow_linux');
    if ($pl_want === $pl_cur) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    \ITFlow\Platform\PlatformSettings::set($mysqli, 'rmm_allow_linux', $pl_want);
    logAction('Endpoint Agent', 'Linux Enrollment ' . ($pl_want === '1' ? 'Allowed' : 'Blocked'), "$session_name " . ($pl_want === '1' ? 'allowed' : 'blocked') . ' Linux devices to enroll');
    flash_alert($pl_want === '1' ? 'Linux devices may enroll.' : 'Linux devices can no longer enroll (already enrolled ones keep working).', 'success');
    redirect();
}

// RivetCore 1.0.0-rc.22: the change_monitor switch (off by default). Core requires the storage acknowledgement to turn it on, needs rmm.admin, and audits.
if (isset($_POST['save_change_monitor'])) {
    validateCSRFToken($_POST['csrf_token']);
    $chg_want = !empty($_POST['change_monitor']);
    $chg_cur = (bool) ($rmm->changeActions()->settingsRead($ea_who)->data['enabled'] ?? false);
    if ($chg_want === $chg_cur) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    $chg_r = $rmm->changeActions()->updateSettings($ea_who, ['features' => ['change_monitor' => $chg_want], 'accept_change_storage' => !empty($_POST['accept_change_storage'])]);
    if ($chg_r->ok) {
        $rmm->syncState();
        logAction('Endpoint Agent', 'Change Monitoring ' . ($chg_want ? 'Enabled' : 'Disabled'), "$session_name turned change monitoring " . ($chg_want ? 'on' : 'off'));
    }
    ea_flash_result($chg_r, $chg_want ? 'Change monitoring is on.' : 'Change monitoring is off.');
}

// Software inventory switch and the two history limits (RivetCore 1.0.0-rc.9). RmmAdmin validates and audits; only values that changed are written, so an install on
// the legacy feature defaults (features_json NULL) or the default limits stays that way until an administrator actually changes something here.
if (isset($_POST['save_rmm_part'])) {
    validateCSRFToken($_POST['csrf_token']);
    require_once dirname(__DIR__, 2) . '/includes/rmm_parts_admin.php';
    $part = is_string($_POST['rmm_part'] ?? null) ? $_POST['rmm_part'] : '';
    if (!isset(RIVET_RMM_PARTS[$part])) {
        flash_alert('Unknown part. Nothing was saved.', 'error');
        redirect();
    }
    $want = ($_POST['part_on'] ?? '') === '1';
    if ($want && in_array($part, RIVET_RMM_PARTS_CONFIRM, true) && empty($_POST['confirm_on'])) {
        flash_alert('Tick the confirmation to switch this on. Nothing was saved.', 'error');
        redirect();
    }
    $cur = $rmm->readModel()->settingsSummary();
    $features = $cur['features'];
    if ($want === !empty($features[$part])) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    $features[$part] = $want;
    $r = $ea_admin->saveSettings($ea_who, ['features_json' => $features]);
    if ($r->ok) {
        $rmm->syncState();
        logAction('RMM', 'Settings Changed', "$session_name switched " . RIVET_RMM_PARTS[$part][0] . ($want ? ' ON' : ' off'));
    }
    ea_flash_result($r, RIVET_RMM_PARTS[$part][0] . ' is now ' . ($want ? 'on.' : 'off.'));
}

if (isset($_POST['save_vulnerability_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $cur = $rmm->readModel()->settingsSummary();
    $want = !empty($_POST['feature_vulnerability_scan']);
    if ($want === !empty($cur['features']['vulnerability_scan'])) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    if ($want && empty($cur['features']['inventory_software'])) {
        flash_alert('Switch on "Collect installed software" first. Nothing was saved.', 'error');
        redirect();
    }
    $features = $cur['features'];
    $features['vulnerability_scan'] = $want;
    $r = $ea_admin->saveSettings($ea_who, ['features_json' => $features]);
    if ($r->ok) {
        $rmm->syncState();
        logAction('RMM', 'Settings Changed', "$session_name switched vulnerability scanning " . ($want ? 'ON' : 'off'));
    }
    ea_flash_result($r, 'Vulnerability scanning is now ' . ($want ? 'on. The first lists load with the next scheduled run.' : 'off.'));
}

if (isset($_POST['save_inventory_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $cur = $rmm->readModel()->settingsSummary();
    $in = [];
    $want = !empty($_POST['inventory_software']);
    if ($want !== !empty($cur['features']['inventory_software'])) {
        $features = $cur['features'];
        $features['inventory_software'] = $want;
        $in['features_json'] = $features;
    }
    $stored = is_string($cur['limits_json'] ?? null) && $cur['limits_json'] !== '' ? json_decode($cur['limits_json'], true) : [];
    $stored = is_array($stored) ? $stored : [];
    $changed = false;
    foreach (['check_history_days' => [0, 365], 'software_history_days' => [1, 3650]] as $k => [$lo, $hi]) {
        if (!isset($_POST[$k]) || !is_numeric($_POST[$k])) {
            continue;
        }
        $v = max($lo, min($hi, (int) $_POST[$k]));
        if ($v !== (int) ($cur['limits'][$k] ?? -1)) {
            $stored[$k] = $v;
            $changed = true;
        }
    }
    if ($changed) {
        $in['limits_json'] = $stored;
    }
    if ($in === []) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    ea_flash_result($ea_admin->saveSettings($ea_who, $in), 'Software inventory settings saved.');
}

// RMM Phase 2 and 3 (RivetCore 1.0.0-rc.10): the three sub-switches (policies, scripts, alerting), the approval and alerting settings, the escalation contact and
// the script/approval limits. RmmAdmin validates and audits the switches and limits; only values that changed are written, so an install on the legacy feature
// defaults (features_json NULL) stays that way until an administrator actually changes something here.
if (isset($_POST['save_automation_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $cur = $rmm->readModel()->settingsSummary();
    $in = [];
    $features = $cur['features'];
    $changedFeature = false;
    foreach (['policies', 'scripts', 'alerting'] as $f) {
        $want = !empty($_POST['feature_' . $f]);
        if ($want !== !empty($features[$f])) {
            $features[$f] = $want;
            $changedFeature = true;
        }
    }
    if ($changedFeature) {
        $in['features_json'] = $features;
    }
    $stored = is_string($cur['limits_json'] ?? null) && $cur['limits_json'] !== '' ? json_decode($cur['limits_json'], true) : [];
    $stored = is_array($stored) ? $stored : [];
    $changedLimit = false;
    foreach (['approval_bulk_threshold' => [0, 100000], 'approval_expiry_h' => [1, 720], 'schedule_batch' => [10, 5000], 'bulk_run_max' => [1, 100000]] as $k => [$lo, $hi]) {
        if (!isset($_POST[$k]) || !is_numeric($_POST[$k])) {
            continue;
        }
        $v = max($lo, min($hi, (int) $_POST[$k]));
        if ($v !== (int) ($cur['limits'][$k] ?? -1)) {
            $stored[$k] = $v;
            $changedLimit = true;
        }
    }
    if ($changedLimit) {
        $in['limits_json'] = $stored;
    }
    $messages = [];
    if ($in !== []) {
        $r = $ea_admin->saveSettings($ea_who, $in);
        if (!$r->ok) {
            ea_flash_result($r);
        }
        $messages[] = 'Switches and limits saved.';
    }
    // The two settings RivetIT keeps itself: who besides an administrator may approve, and who is told when an alert has nobody assigned.
    $lvl3 = !empty($_POST['approve_scripts_lvl3']) ? 1 : 0;
    $contactRaw = trim((string) ($_POST['escalation_contact'] ?? ''));
    $contacts = [];
    foreach (preg_split('/[\s,;]+/', $contactRaw) ?: [] as $c) {
        if ($c === '') {
            continue;
        }
        if (ctype_digit($c)) {
            $u = mysqli_fetch_row(mysqli_query($mysqli, 'SELECT user_id FROM users WHERE user_type = 1 AND user_status = 1 AND user_archived_at IS NULL AND user_id = ' . (int) $c));
            if (!$u) {
                flash_alert('The escalation contact "' . nullable_htmlentities($c) . '" is not an active user id. Use an email address or the id of an active user.', 'error');
                redirect();
            }
        } elseif (!filter_var($c, FILTER_VALIDATE_EMAIL)) {
            flash_alert('The escalation contact "' . nullable_htmlentities($c) . '" is neither an email address nor a user id.', 'error');
            redirect();
        }
        $contacts[$c] = $c;
    }
    if (count($contacts) > 10) {
        flash_alert('At most 10 escalation contacts.', 'error');
        redirect();
    }
    $contactSql = mysqli_real_escape_string($mysqli, implode(', ', $contacts));
    $before = mysqli_fetch_assoc(mysqli_query($mysqli, 'SELECT config_rmm_approve_scripts_lvl3 AS a, config_rmm_escalation_contact AS c FROM settings WHERE company_id = 1')) ?: ['a' => 0, 'c' => ''];
    if ((int) $before['a'] !== $lvl3 || (string) $before['c'] !== implode(', ', $contacts)) {
        mysqli_query($mysqli, "UPDATE settings SET config_rmm_approve_scripts_lvl3 = $lvl3, config_rmm_escalation_contact = " . ($contacts === [] ? 'NULL' : "'$contactSql'") . ' WHERE company_id = 1');
        logAction('RMM', 'Settings Changed', "$session_name changed the RMM approval and escalation settings (level 3 script users may approve: " . ($lvl3 ? 'yes' : 'no') . '; escalation contact: ' . ($contacts === [] ? 'none' : implode(', ', $contacts)) . ')');
        $messages[] = 'Approval and escalation settings saved.';
    }
    // Storm control (rmm.admin; Core validates and audits).
    $storm = [];
    foreach (['storm_global_max', 'storm_global_window_s', 'storm_client_max', 'storm_client_window_s'] as $k) {
        if (isset($_POST[$k]) && is_numeric($_POST[$k])) {
            $storm[$k] = (int) $_POST[$k];
        }
    }
    if ($storm !== []) {
        $now = $rmm->alertingActions()->settings($ea_who);
        $curStorm = (array) ($now->data['storm'] ?? []);
        $diff = array_filter($storm, static fn ($v, $k) => ($curStorm[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
        if ($diff !== []) {
            $r = $rmm->alertingActions()->updateSettings($ea_who, $diff);
            if (!$r->ok) {
                ea_flash_result($r);
            }
            $messages[] = 'Storm control saved.';
        }
    }
    if ($messages === []) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    ea_flash_result(ActionResult::ok('Saved.'), implode(' ', $messages));
}

// RMM Phase 4 (RivetCore 1.0.0-rc.20, patch management): the `patching` sub-switch and its seven limits. RmmAdmin::saveSettings() (rmm.admin) validates the ranges and audits; this
// only reads the form. Switching LIVE installs on needs an explicit acknowledgement (the scheduler would otherwise only queue dry runs); only values that changed are written.
if (isset($_POST['save_patch_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $cur = $rmm->readModel()->settingsSummary();
    $in = [];
    $features = $cur['features'];
    $wantOn = !empty($_POST['feature_patching']);
    if ($wantOn !== !empty($features['patching'])) {
        $features['patching'] = $wantOn;
        $in['features_json'] = $features;
    }
    $stored = is_string($cur['limits_json'] ?? null) && $cur['limits_json'] !== '' ? json_decode($cur['limits_json'], true) : [];
    $stored = is_array($stored) ? $stored : [];
    $changedLimit = false;
    foreach (['patch_scan_interval_s', 'patch_overdue_days', 'patch_max_installs', 'patch_max_installs_per_client', 'patch_history_days', 'patch_batch'] as $k) {
        if (!isset($_POST[$k]) || !is_string($_POST[$k]) || preg_match('/^\d{1,9}$/', trim($_POST[$k])) !== 1) {
            continue;
        }
        $v = (int) trim($_POST[$k]);
        if ($v !== (int) ($cur['limits'][$k] ?? -1)) {
            $stored[$k] = $v;   // out of range is refused by Core with its own message
            $changedLimit = true;
        }
    }
    $wantLive = !empty($_POST['patch_live_install']) ? 1 : 0;
    $liveChanged = $wantLive !== (int) ($cur['limits']['patch_live_install'] ?? 0);
    if ($liveChanged) {
        if ($wantLive === 1 && empty($_POST['accept_patch_live'])) {
            flash_alert('Tick the acknowledgement to switch live installs on. Nothing was saved.', 'error');
            redirect();
        }
        $stored['patch_live_install'] = $wantLive;
        $changedLimit = true;
    }
    if ($changedLimit) {
        $in['limits_json'] = $stored;
    }
    if ($in === []) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    $r = $ea_admin->saveSettings($ea_who, $in);
    if ($r->ok) {
        $rmm->syncState();
        if ($liveChanged) {
            logAction('RMM', 'Settings Changed', "$session_name switched patch management live installs " . ($wantLive === 1 ? 'ON' : 'off'));
        }
    }
    ea_flash_result($r, 'Patch management settings saved.' . (isset($in['features_json']) ? ' Patch management is now ' . ($wantOn ? 'on' : 'off') . '.' : ''));
}

// RMM Phase 5 (RivetCore 1.0.0-rc.21, software deployment): the `software_deploy` sub-switch and its five limits. RmmAdmin::saveSettings() (rmm.admin) validates the ranges and audits; this
// only reads the form. Switching LIVE installs on needs an explicit acknowledgement (the scheduler would otherwise only queue dry runs) and is audited by name; only values that changed are written.
if (isset($_POST['save_software_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $cur = $rmm->readModel()->settingsSummary();
    $in = [];
    $features = $cur['features'];
    $wantOn = !empty($_POST['feature_software_deploy']);
    if ($wantOn !== !empty($features['software_deploy'])) {
        $features['software_deploy'] = $wantOn;
        $in['features_json'] = $features;
    }
    $stored = is_string($cur['limits_json'] ?? null) && $cur['limits_json'] !== '' ? json_decode($cur['limits_json'], true) : [];
    $stored = is_array($stored) ? $stored : [];
    $changedLimit = false;
    foreach (['software_detect_interval_s', 'software_max_installs', 'software_max_installs_per_client', 'software_deploy_history_days', 'software_batch'] as $k) {
        if (!isset($_POST[$k]) || !is_string($_POST[$k]) || preg_match('/^\d{1,9}$/', trim($_POST[$k])) !== 1) {
            continue;
        }
        $v = (int) trim($_POST[$k]);
        if ($v !== (int) ($cur['limits'][$k] ?? -1)) {
            $stored[$k] = $v;   // out of range is refused by Core with its own message
            $changedLimit = true;
        }
    }
    $wantLive = !empty($_POST['software_live_install']) ? 1 : 0;
    $liveChanged = $wantLive !== (int) ($cur['limits']['software_live_install'] ?? 0);
    if ($liveChanged) {
        if ($wantLive === 1 && empty($_POST['accept_software_live'])) {
            flash_alert('Tick the acknowledgement to switch live software installs on. Nothing was saved.', 'error');
            redirect();
        }
        if ($wantLive === 1 && !$wantOn) {
            flash_alert('Switch software deployment on first. Nothing was saved.', 'error');
            redirect();
        }
        $stored['software_live_install'] = $wantLive;
        $changedLimit = true;
    }
    if ($changedLimit) {
        $in['limits_json'] = $stored;
    }
    if ($in === []) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    $r = $ea_admin->saveSettings($ea_who, $in);
    if ($r->ok) {
        $rmm->syncState();
        if ($liveChanged) {
            logAction('RMM', 'Settings Changed', "$session_name switched software deployment live installs " . ($wantLive === 1 ? 'ON (acknowledged)' : 'off'));
        }
        if (isset($in['features_json'])) {
            logAction('RMM', 'Settings Changed', "$session_name switched software deployment " . ($wantOn ? 'ON' : 'off'));
        }
    }
    ea_flash_result($r, 'Software deployment settings saved.' . (isset($in['features_json']) ? ' Software deployment is now ' . ($wantOn ? 'on' : 'off') . '.' : ''));
}

// RivetCore 1.0.0-rc.29 (hypervisor visibility): the `hypervisor` sub-switch, its thresholds and the six per-class alert flags. RmmAdmin::saveSettings() (rmm.admin)
// validates ranges and audits; this only reads the form. No "live installs" concept here (the feature only reads), so nothing needs an acknowledgement.
if (isset($_POST['save_hypervisor_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    $cur = $rmm->readModel()->settingsSummary();
    $in = [];
    $features = $cur['features'];
    $wantOn = !empty($_POST['feature_hypervisor']);
    if ($wantOn !== !empty($features['hypervisor'])) {
        $features['hypervisor'] = $wantOn;
        $in['features_json'] = $features;
    }
    $stored = is_string($cur['limits_json'] ?? null) && $cur['limits_json'] !== '' ? json_decode($cur['limits_json'], true) : [];
    $stored = is_array($stored) ? $stored : [];
    $changedLimit = false;
    foreach (['hypervisor_storage_warn_pct', 'hypervisor_storage_crit_pct', 'hypervisor_snapshot_days', 'hypervisor_backup_days', 'hypervisor_vm_down_resolve_h', 'hypervisor_max_vms', 'hypervisor_retention_days'] as $k) {
        if (!isset($_POST[$k]) || !is_string($_POST[$k]) || preg_match('/^\d{1,9}$/', trim($_POST[$k])) !== 1) {
            continue;
        }
        $v = (int) trim($_POST[$k]);
        if ($v !== (int) ($cur['limits'][$k] ?? -1)) {
            $stored[$k] = $v;   // out of range is refused by Core with its own message
            $changedLimit = true;
        }
    }
    foreach (['hypervisor_alert_vm_down', 'hypervisor_alert_backup', 'hypervisor_alert_snapshot', 'hypervisor_alert_storage', 'hypervisor_alert_pool', 'hypervisor_alert_quorum'] as $k) {
        $want = !empty($_POST[$k]) ? 1 : 0;
        if ($want !== (int) ($cur['limits'][$k] ?? 1)) {
            $stored[$k] = $want;
            $changedLimit = true;
        }
    }
    if ($changedLimit) {
        $in['limits_json'] = $stored;
    }
    if ($in === []) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    $r = $ea_admin->saveSettings($ea_who, $in);
    if ($r->ok) {
        $rmm->syncState();
        if (isset($in['features_json'])) {
            logAction('RMM', 'Settings Changed', "$session_name switched hypervisor visibility " . ($wantOn ? 'ON' : 'off'));
        }
    }
    ea_flash_result($r, 'Hypervisor settings saved.' . (isset($in['features_json']) ? ' Hypervisor visibility is now ' . ($wantOn ? 'on' : 'off') . '.' : ''));
}

// Security module (RivetCore 1.0.0-rc.86, migrations 0066-0072): the five switches, all off by default. `security_config` is the parent; the others need it (and Wazuh and
// ClamAV also need `security_providers`), which RmmSettings::validateFeatures enforces again. Turning a parent off turns its children off in the same save, so the stored
// value never says "on" under an "off" parent. Only a changed value is written; RmmAdmin validates and audits.
if (isset($_POST['save_security_module'])) {
    validateCSRFToken($_POST['csrf_token']);
    $cur = $rmm->readModel()->settingsSummary();
    $features = $cur['features'];
    $secKeys = ['security_config', 'security_providers', 'config_management', 'wazuh', 'clamav'];
    $want = [];
    foreach ($secKeys as $f) {
        $want[$f] = !empty($_POST['feature_' . $f]);
    }
    if (!$want['security_config']) {
        $want = array_fill_keys($secKeys, false);
    } elseif (!$want['security_providers']) {
        $want['wazuh'] = false;
        $want['clamav'] = false;
    }
    $changed = false;
    foreach ($want as $f => $v) {
        if ($v !== !empty($features[$f])) {
            $features[$f] = $v;
            $changed = true;
        }
    }
    if (!$changed) {
        flash_alert('No change to save.', 'info');
        redirect();
    }
    $r = $ea_admin->saveSettings($ea_who, ['features_json' => $features]);
    if ($r->ok) {
        logAction('RMM', 'Settings Changed', "$session_name changed the Security module switches (" . implode(', ', array_keys(array_filter($want))) . ')');
    }
    ea_flash_result($r, 'Security module settings saved.');
}

// ---------------------------------------------------------------- agent binaries and per-department installers

if (isset($_POST['upload_agent_binary'])) {
    validateCSRFToken($_POST['csrf_token']);
    $f = $_FILES['agent_binary'] ?? null;
    $limit = $rmm->binaryStore()->effectiveUploadLimit();
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($f['tmp_name'] ?? ''))) {
        $code = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        $why = in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'The file is larger than the limit of ' . \RivetCore\Rmm\Binaries\BinaryStore::human($limit) . ' (PHP upload_max_filesize ' . ini_get('upload_max_filesize') . ', post_max_size ' . ini_get('post_max_size') . '). Raise them in php.ini or upload with scripts/endpoint_agent_publish.php.'
            : ($code === UPLOAD_ERR_NO_FILE ? 'Choose the agent .exe to upload.' : 'The upload failed (PHP error ' . $code . ').');
        flash_alert(nullable_htmlentities($why), 'error');
        redirect();
    }
    $ring = (string) ($_POST['release_ring'] ?? '');
    ea_flash_result($ea_admin->uploadBinary($ea_who, (string) $f['tmp_name'], trim((string) ($_POST['version'] ?? '')), (string) ($_POST['arch'] ?? ''), [
        'activate' => isset($_POST['activate']),
        'release_ring' => in_array($ring, ['pilot', 'stable'], true) ? $ring : null,
        'rollout_pct' => ea_post_int('rollout_pct', 0, 100, 10),
    ]));
}

/**
 * "Publish agent" (drag and drop): one or two agent executables at once. The architecture is read from each file's own headers (never trusted from
 * the browser or the file name), the version comes from the form or, when left blank, from the file name (rivetit-agent-1.4.0-windows-arm64.exe).
 * Every file goes through the same RmmAdmin::uploadBinary() as the single-file form: header checks, size cap, SHA-256, audit entry.
 */
if (isset($_POST['upload_agent_binaries'])) {
    validateCSRFToken($_POST['csrf_token']);
    $files = [];
    $up = $_FILES['agent_binaries'] ?? null;
    if ($up && is_array($up['name'] ?? null)) {
        foreach (array_keys($up['name']) as $i) {
            $files[] = ['name' => (string) $up['name'][$i], 'tmp' => (string) $up['tmp_name'][$i], 'error' => (int) $up['error'][$i]];
        }
    }
    $files = array_slice(array_values(array_filter($files, static fn (array $f): bool => $f['error'] !== UPLOAD_ERR_NO_FILE)), 0, 4);
    if ($files === []) {
        flash_alert('Choose or drop the agent .exe file(s) to publish.', 'error');
        redirect();
    }
    $limit = $rmm->binaryStore()->effectiveUploadLimit();
    $ring = (string) ($_POST['release_ring'] ?? '');
    $versionIn = trim((string) ($_POST['version'] ?? ''));
    $done = [];
    $failed = [];
    $seen = [];
    foreach ($files as $f) {
        $label = basename($f['name']);
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp'])) {
            $failed[] = $label . ': ' . (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'larger than the limit of ' . \RivetCore\Rmm\Binaries\BinaryStore::human($limit) . ' (PHP upload_max_filesize ' . ini_get('upload_max_filesize') . ', post_max_size ' . ini_get('post_max_size') . ')'
                : 'the upload failed (PHP error ' . $f['error'] . ')');
            continue;
        }
        $det = $rmm->binaryStore()->detect($f['tmp']);
        if (is_string($det) || $det['arch'] === null) {
            $failed[] = $label . ': ' . (is_string($det) ? $det : 'this is not an x64 or ARM64 agent executable');
            continue;
        }
        if (isset($seen[$det['arch']])) {
            $failed[] = $label . ': a second ' . $det['arch'] . ' file in the same upload (publish one file per architecture)';
            continue;
        }
        $seen[$det['arch']] = true;
        $version = $versionIn !== '' ? $versionIn : (preg_match('/(\d{1,5}\.\d{1,5}\.\d{1,5}(?:-(?:rc|alpha|beta|pre|dev)[0-9A-Za-z.]{0,16})?)/i', $label, $m) === 1 ? $m[1] : '');
        if ($version === '') {
            $failed[] = $label . ': the version is not in the file name. Type it in the Version box (for example 1.2.0).';
            continue;
        }
        $r = $ea_admin->uploadBinary($ea_who, $f['tmp'], $version, (string) $det['arch'], [
            'activate' => isset($_POST['activate']),
            'release_ring' => in_array($ring, ['pilot', 'stable'], true) ? $ring : null,
            'rollout_pct' => ea_post_int('rollout_pct', 0, 100, 10),
        ]);
        $r->ok ? $done[] = $label . ' as ' . $version . ' (' . ($det['arch'] === 'arm64' ? 'ARM64' : 'x64') . ')' : $failed[] = $label . ': ' . $r->message;
    }
    $msg = ($done ? 'Published ' . implode(' and ', $done) . (isset($_POST['activate']) ? ', now used for new installers.' : '.') : '') . ($failed ? ($done ? ' ' : '') . 'Not published: ' . implode('; ', $failed) : '');
    flash_alert(nullable_htmlentities($msg), $failed ? ($done ? 'warning' : 'error') : 'success');
    redirect();
}

/*
 * Whole-version action (Agent binaries table, one row per version): the same binaryAction() as the per-build buttons, once per build of that version.
 * Nothing new is trusted: the builds are read from the database by exact version string (never taken from the form), and Core still checks the ability,
 * the fleet-wide gate and the publish/offer validation for every single build. Ring and percentage are set once for all of them.
 */
if (isset($_POST['version_action'])) {
    validateCSRFToken($_POST['csrf_token']);
    $va = (string) $_POST['version_action'];
    $vv = (string) ($_POST['version'] ?? '');
    $ring = (string) ($_POST['release_ring'] ?? 'pilot');
    $pct = ea_post_int('rollout_pct', 0, 100, 10);
    $want = $va === 'activate' ? false : true;   // activate acts on inactive builds, everything else on active ones
    $ids = [];
    foreach ($rmm->readModel()->binaries(200) as $b) {
        if ($b['version'] === $vv && (bool) $b['active'] === $want) {
            $ids[] = (int) $b['binary_id'];
        }
    }
    if (!in_array($va, ['make_current', 'offer_update', 'deactivate', 'activate'], true) || $vv === '' || !$ids) {
        flash_alert('Nothing changed: no build of that version can take this action.', 'error');
        redirect();
    }
    $ok = 0;
    $fail = [];
    foreach ($ids as $bid) {
        $r = $ea_admin->binaryAction($ea_who, $bid, $va, $ring, $pct);
        $r->ok ? $ok++ : $fail[] = $r->message;
    }
    $label = ['make_current' => 'made current', 'offer_update' => 'offered as an update (' . $ring . ', ' . $pct . '%)', 'deactivate' => 'deactivated', 'activate' => 'reactivated'][$va];
    flash_alert(nullable_htmlentities(($ok ? $ok . ' build' . ($ok === 1 ? '' : 's') . ' of ' . $vv . ' ' . $label . '.' : '') . ($fail ? ($ok ? ' ' : '') . 'Not changed: ' . implode('; ', array_unique($fail)) : '')), $fail ? ($ok ? 'warning' : 'error') : 'success');
    redirect();
}

if (isset($_POST['binary_action'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_flash_result($ea_admin->binaryAction($ea_who, intval($_POST['binary_id'] ?? 0), (string) $_POST['binary_action'], (string) ($_POST['release_ring'] ?? 'pilot'), ea_post_int('rollout_pct', 0, 100, 10)));
}

/**
 * MSI template (RivetCore 1.0.0-rc.16): upload one Windows Installer package as the template MSI installers are stamped from (RmmAdmin::uploadMsiTemplate: OLE compound
 * file check, size window, not already stamped, platform from the package, audit entry) and activate / deactivate it (RmmAdmin::msiTemplateAction).
 */
if (isset($_POST['upload_msi_template'])) {
    validateCSRFToken($_POST['csrf_token']);
    $f = $_FILES['msi_template'] ?? null;
    $limit = min($rmm->binaryStore()->effectiveUploadLimit(), $rmm->binaryStore()->maxBytes());
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($f['tmp_name'] ?? ''))) {
        $code = (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE);
        $why = in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'The file is larger than the limit of ' . \RivetCore\Rmm\Binaries\BinaryStore::human($limit) . ' (PHP upload_max_filesize ' . ini_get('upload_max_filesize') . ', post_max_size ' . ini_get('post_max_size') . '). Raise them in php.ini or upload with scripts/endpoint_agent_publish.php --msi.'
            : ($code === UPLOAD_ERR_NO_FILE ? 'Choose the MSI template (.msi) to upload.' : 'The upload failed (PHP error ' . $code . ').');
        flash_alert(nullable_htmlentities($why), 'error');
        redirect();
    }
    $arch = (string) ($_POST['arch'] ?? 'amd64');
    ea_flash_result($ea_admin->uploadMsiTemplate($ea_who, (string) $f['tmp_name'], trim((string) ($_POST['version'] ?? '')), in_array($arch, ['amd64', 'arm64'], true) ? $arch : 'amd64', [
        'activate' => isset($_POST['activate']),
    ]));
}

/**
 * Hosted Linux files (RivetIT 26.10.64): upload install-linux.sh / the Linux agent / the tarballs by hand, make one current, delete one that is not current.
 * Same ability as publishing a Windows binary (rmm.binary.publish); everything is validated by rivetLxStore() and audited.
 */
if (isset($_POST['upload_linux_files']) || isset($_POST['linux_file_action'])) {
    validateCSRFToken($_POST['csrf_token']);
    require_once dirname(__DIR__, 2) . '/includes/rmm_linux_store.php';
    if (!$rmm->authorizer()->allowed($ea_who->userId, \RivetCore\Rmm\Authz\RmmAbility::BINARY_PUBLISH, 0)) {
        flash_alert('Administrator access is required.', 'error');
        redirect();
    }
    if (isset($_POST['linux_file_action'])) {
        $lx_id = intval($_POST['file_id'] ?? 0);
        $lx_q = mysqli_query($mysqli, 'SELECT name, version FROM endpoint_agent_linux_files WHERE file_id = ' . $lx_id);
        $lx_r = $lx_q ? mysqli_fetch_assoc($lx_q) : null;
        $lx_act = (string) $_POST['linux_file_action'];
        if (!$lx_r || !in_array($lx_act, ['make_current', 'delete'], true)) {
            flash_alert('That file is not stored.', 'error');
            redirect();
        }
        if ($lx_act === 'make_current') {
            $lx_ok = rivetLxSetCurrent($mysqli, $lx_id);
            if ($lx_ok) {
                logAction('Endpoint Agent', 'Linux File Made Current', "{$ea_who->userName} made {$lx_r['name']} {$lx_r['version']} the current hosted Linux file");
            }
            flash_alert($lx_ok ? nullable_htmlentities($lx_r['name'] . ' ' . $lx_r['version'] . ' is now the current one.') : 'That file cannot be made current.', $lx_ok ? 'success' : 'error');
        } else {
            $lx_err = rivetLxDelete($mysqli, $lx_id);
            if ($lx_err === null) {
                logAction('Endpoint Agent', 'Linux File Deleted', "{$ea_who->userName} deleted hosted {$lx_r['name']} {$lx_r['version']}");
            }
            flash_alert($lx_err === null ? 'The file was deleted.' : nullable_htmlentities($lx_err), $lx_err === null ? 'success' : 'error');
        }
        redirect();
    }
    $lx_up = $_FILES['linux_files'] ?? null;
    $lx_files = [];
    if ($lx_up && is_array($lx_up['name'] ?? null)) {
        foreach (array_keys($lx_up['name']) as $i) {
            $lx_files[] = ['name' => basename((string) $lx_up['name'][$i]), 'tmp' => (string) $lx_up['tmp_name'][$i], 'error' => (int) $lx_up['error'][$i]];
        }
    }
    $lx_files = array_slice(array_values(array_filter($lx_files, static fn (array $f): bool => $f['error'] !== UPLOAD_ERR_NO_FILE)), 0, 5);
    $lx_version = trim((string) ($_POST['version'] ?? ''));
    $lx_ring = (string) ($_POST['release_ring'] ?? '');
    if ($lx_files === [] || preg_match(RIVET_LX_VERSION_RE, $lx_version) !== 1) {
        flash_alert($lx_files === [] ? 'Choose the Linux file(s) to upload.' : 'Type the version, for example 1.2.0.', 'error');
        redirect();
    }
    $lx_done = [];
    $lx_failed = [];
    foreach ($lx_files as $f) {
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp'])) {
            $lx_failed[] = $f['name'] . ': the upload failed or is larger than the PHP limit (upload_max_filesize ' . ini_get('upload_max_filesize') . ', post_max_size ' . ini_get('post_max_size') . ')';
            continue;
        }
        $lr = rivetLxStore($mysqli, $f['tmp'], $f['name'], $lx_version, (int) $session_user_id, ['activate' => isset($_POST['activate']), 'ring' => in_array($lx_ring, ['pilot', 'stable'], true) ? $lx_ring : null,
            'pct' => ea_post_int('rollout_pct', 0, 100, 100), 'source' => 'upload', 'notes' => 'Uploaded by ' . $ea_who->userName]);
        if ($lr['ok']) {
            $lx_done[] = $f['name'];
            logAction('Endpoint Agent', 'Linux File Uploaded', "{$ea_who->userName} uploaded {$f['name']} $lx_version (sha256 {$lr['sha256']}, {$lr['size']} bytes)" . ($lr['current'] ? ', now current' : ''));
        } else {
            $lx_failed[] = (string) $lr['error'];
        }
    }
    if ($lx_done !== []) {
        flash_alert(nullable_htmlentities('Hosted on this server: ' . implode(', ', $lx_done) . '.'), 'success');
    }
    if ($lx_failed !== []) {
        flash_alert(nullable_htmlentities('Not stored: ' . implode(' | ', $lx_failed)), 'error');
    }
    redirect();
}

if (isset($_POST['msi_template_action'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_flash_result($ea_admin->msiTemplateAction($ea_who, intval($_POST['template_id'] ?? 0), (string) $_POST['msi_template_action']));
}

if (isset($_POST['download_installer']) || isset($_POST['show_deploy_commands'])) {
    validateCSRFToken($_POST['csrf_token']);
    $arch = (string) ($_POST['arch'] ?? 'amd64');
    $format = (string) ($_POST['format'] ?? 'exe');   // RivetCore 1.0.0-rc.16: exe (the default) or msi; anything else is refused before a token exists
    if ($format === '') {
        $format = 'exe';
    }
    if (!in_array($format, ['exe', 'msi'], true)) {
        ea_flash_result(ActionResult::fail(422, 'invalid', 'Choose the installer format: exe or msi.'));
    }
    $args = [intval($_POST['client_id'] ?? 0), intval($_POST['location_id'] ?? 0), (string) ($_POST['ring'] ?? 'stable'), ea_post_int('ttl_hours', 1, 720, 72),
        ea_post_int('max_uses', 1, 5000, 25), trim((string) ($_POST['label'] ?? '')), $arch, ($_POST['install_mesh_agent'] ?? '') === '1', $format,   // also install the MeshCentral agent (rc.12), the installer format (rc.16)
        [], 'auto', rivetRmmManagedExternallyPosted($_POST)];   // no catalog apps, automatic device type; last: "managed by another RMM" (rc.59, off unless ticked)
    if (isset($_POST['show_deploy_commands'])) {
        $r = $ea_admin->deploymentCommands($ea_who, ...$args);
        if (!$r->ok) {
            ea_flash_result($r);
        }
        // 26.10.64: the Linux snippet downloads install-linux.sh and the agent from this server when they are hosted (otherwise Core's text stays: unpack the tarball first)
        $ea_cmds = $r->data['commands'];
        if (isset($ea_cmds['linux'])) {
            require_once dirname(__DIR__, 2) . '/includes/rmm_linux_store.php';
            $ea_lx = rivetLxCommand($mysqli, (string) $ea_cmds['linux'], $arch);
            if ($ea_lx !== null) {
                $ea_cmds['linux'] = $ea_lx['command'];
            }
        }
        // Shown once, on the next page load, like a plain enrollment token.
        $_SESSION['ea_new_token'] = ['token' => $r->data['token_plain'], 'id' => (int) $r->data['token']['token_id'], 'deploy' => ['arch' => $arch, 'department' => $r->data['department'],
            'expires_at' => $r->data['token']['expires_at'], 'max_uses' => (int) $r->data['token']['max_uses'], 'commands' => $ea_cmds,
            'mesh' => $args[7], 'format' => $format]];
        flash_alert('Enrollment token created. Copy the commands now: the token is shown only once.');
        redirect();
    }
    $r = $ea_admin->downloadInstaller($ea_who, ...$args);
    if (!$r->ok) {
        ea_flash_result($r);
    }
    (new \RivetCore\Rmm\Http\SapiEmitter())->emit($r->data['download']);   // streamed with exact length after the size and SHA-256 check
    exit;
}

if (isset($_POST['rotate_signing_key'])) {
    validateCSRFToken($_POST['csrf_token']);
    $r = $ea_admin->rotateSigningKey($ea_who);
    flash_alert(nullable_htmlentities($r->message), $r->ok ? 'warning' : 'error');
    redirect();
}

if (isset($_POST['create_enroll_token'])) {
    validateCSRFToken($_POST['csrf_token']);
    $r = $ea_tech->createToken($ea_who, intval($_POST['client_id'] ?? 0), intval($_POST['location_id'] ?? 0), (string) ($_POST['ring'] ?? 'stable'),
        ea_post_int('ttl_hours', 1, 720, 24), ea_post_int('max_uses', 1, 5000, 1), trim((string) ($_POST['label'] ?? '')), rivetRmmManagedExternallyPosted($_POST));
    if ($r->ok) {
        $_SESSION['ea_new_token'] = ['token' => $r->data['token'], 'id' => $r->data['token_id']];   // shown once, on the next page load
    }
    ea_flash_result($r);
}

if (isset($_POST['revoke_enroll_token'])) {
    validateCSRFToken($_POST['csrf_token']);
    $r = $ea_tech->revokeToken($ea_who, intval($_POST['token_id'] ?? 0));
    if ($r->ok) {
        flash_alert('Enrollment token revoked.');
    }
    redirect();
}

if (isset($_POST['device_action'])) {
    validateCSRFToken($_POST['csrf_token']);
    $id = intval($_POST['device_id'] ?? 0);
    $r = null;
    switch ((string) $_POST['device_action']) {
        case 'approve_link':
            $r = $ea_tech->resolvePending($ea_who, $id, 'link', intval($_POST['asset_id'] ?? 0)); break;
        case 'approve_create':
            $r = $ea_tech->resolvePending($ea_who, $id, 'create_asset'); break;
        case 'reject':
            $r = $ea_tech->resolvePending($ea_who, $id, 'reject'); break;
        case 'revoke':
            $r = $ea_tech->revoke($ea_who, $id, 'revoked by ' . $session_name); break;
        case 'rotate':
            $r = $ea_tech->rotateCredential($ea_who, $id); break;
        case 'retire':
            $r = $ea_tech->retire($ea_who, $id); break;
        case 'allow_reenroll':
            $r = $ea_tech->allowReenroll($ea_who, $id); break;
        case 'set_ring':
            $r = $ea_tech->setRing($ea_who, $id, (string) ($_POST['ring'] ?? ''));
            if ($r->ok) {
                logAction('Endpoint Agent', 'Update Ring Changed', sanitizeInput("$session_name put device $id in the " . (string) $_POST['ring'] . ' update ring'));
            }
            break;
        case 'clear_update_failures':
            $r = $ea_tech->clearUpdateFailures($ea_who, $id); break;
        case 'set_automation_disabled':
            $r = $ea_tech->setAutomationDisabled($ea_who, $id, !empty($_POST['automation_disabled'])); break;
        case 'transfer':
            $r = $ea_tech->transfer($ea_who, $id, intval($_POST['client_id'] ?? 0), 0); break;
    }
    if ($r === null) {
        flash_alert('Nothing changed.', 'error');
        redirect();
    }
    ea_flash_result($r);
}

if (isset($_POST['add_agent_release'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_flash_result($ea_admin->addExternalRelease($ea_who, trim((string) ($_POST['version'] ?? '')), trim((string) ($_POST['url'] ?? '')), trim((string) ($_POST['sha256'] ?? '')),
        trim((string) ($_POST['min_version'] ?? '0.0.0')) ?: '0.0.0', (string) ($_POST['ring'] ?? 'stable'), ea_post_int('rollout_pct', 0, 100, 0), trim((string) ($_POST['notes'] ?? ''))));
}

if (isset($_POST['save_agent_releases'])) {
    validateCSRFToken($_POST['csrf_token']);
    require_once dirname(__DIR__, 2) . '/includes/rmm_release_rows.php';
    ['changes' => $changes, 'stale' => $stale] = rivetReleaseChanges($rmm->readModel()->releases(200), is_array($_POST['rel'] ?? null) ? $_POST['rel'] : []);
    $ok = 0;
    $fail = [];
    foreach ($changes as $id => $c) {
        $r = $ea_admin->updateRelease($ea_who, $id, $c['pct'], $c['active']);
        $r->ok ? $ok++ : $fail[] = $r->message;
    }
    $said = [];
    if ($ok > 0) {
        $said[] = $ok . ' release' . ($ok === 1 ? '' : 's') . ' saved.';
    }
    if ($fail) {
        $said[] = 'Not saved: ' . implode('; ', array_unique($fail)) . '.';
    }
    if ($stale) {
        $said[] = 'Not saved, changed by someone else since you loaded the page: ' . implode(', ', array_unique($stale)) . '. Check it and save again.';
    }
    flash_alert(nullable_htmlentities($said === [] ? 'Nothing was changed.' : implode(' ', $said)), $fail || $stale ? ($ok ? 'warning' : 'error') : 'success');
    redirect();
}

if (isset($_POST['update_agent_release'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_flash_result($ea_admin->updateRelease($ea_who, intval($_POST['release_id'] ?? 0), ea_post_int('rollout_pct', 0, 100, 0), isset($_POST['active'])));
}

if (isset($_POST['save_mesh_settings']) || isset($_POST['test_mesh']) || isset($_POST['probe_mesh_pin'])) {
    validateCSRFToken($_POST['csrf_token']);
    $in = [];
    foreach (['mesh_url', 'mesh_domain', 'mesh_account_template', 'mesh_policy', 'mesh_token_ttl_s', 'mesh_login_key'] as $k) {
        if (isset($_POST[$k])) {
            $in[$k] = is_string($_POST[$k]) ? $_POST[$k] : '';
        }
    }
    $in['mesh_enabled'] = isset($_POST['mesh_enabled']) ? 1 : 0;
    // RivetCore rc.12: the install settings travel with the form (present only when the card printed them, i.e. the database is updated). Core validates all of them first and
    // writes nothing when any is invalid; what was typed is kept for the next page load. "Read it from the server" saves the rest of the card but NEVER the pin field, and the
    // proposal it gets back is only shown (it is saved when the administrator uses it and presses Save).
    $probing = isset($_POST['probe_mesh_pin']);
    $keep = [];
    // rc.17: the hide values travel only when the card printed them (migration 0026 applied). They are passed on exactly as typed; Core refuses anything but a whole number 0 to 255
    // (the second one may be empty = same as the desktop) and then writes nothing at all.
    if (isset($_POST['mesh_hide_present'])) {
        $in['mesh_hide'] = is_string($_POST['mesh_hide'] ?? null) ? trim($_POST['mesh_hide']) : '';
        $in['mesh_hide_tools'] = is_string($_POST['mesh_hide_tools'] ?? null) ? trim($_POST['mesh_hide_tools']) : '';
        $keep['mesh_hide'] = $in['mesh_hide'];
        $keep['mesh_hide_tools'] = $in['mesh_hide_tools'];
    }
    if (isset($_POST['mesh_install_present'])) {
        // rc.15: the device group id is sent to Core exactly as typed or pasted (only surrounding whitespace is trimmed): the bare 64-character meshid, the whole MeshCentral
        // download address, mesh//... or hex. Core parses all of them, refuses the rest with one message and warns about a pasted address for another host. No hex check here.
        $in['mesh_group_id'] = is_string($_POST['mesh_group_id'] ?? null) ? trim($_POST['mesh_group_id']) : '';
        $keep['mesh_group_id'] = $in['mesh_group_id'];
        $keep['mesh_server_cert_pin'] = is_string($_POST['mesh_server_cert_pin'] ?? null) ? trim($_POST['mesh_server_cert_pin']) : '';
        if (!$probing) {
            $in['mesh_server_cert_pin'] = $keep['mesh_server_cert_pin'];
        }
        $in['mesh_auto_map_overwrite'] = isset($_POST['mesh_auto_map_overwrite']);
        // 26.10.53: the agent id and install argument corrections are plain fields (no JSON). The closed set of platforms comes from rmm_mesh_cards.php; Core validates the result again.
        $ids = [];
        $args = [];
        $bad = null;
        $aidIn = $_POST['mesh_aid'] ?? [];
        $argIn = $_POST['mesh_args'] ?? [];
        if (!is_array($aidIn) || !is_array($argIn)) {
            $bad = 'The agent id and install argument boxes were not sent correctly.';
        }
        $keep['mesh_aid'] = [];
        $keep['mesh_args'] = [];
        foreach (RIVET_RMM_MESH_PLATFORMS as $plat) {
            $fk = str_replace('/', '_', $plat);
            $raw = is_string($aidIn[$fk] ?? null) ? trim($aidIn[$fk]) : '';
            $keep['mesh_aid'][$fk] = $raw;
            if ($raw === '') {
                continue;
            }
            if (preg_match('/^\d{1,3}$/', $raw) !== 1 || (int) $raw < 1 || (int) $raw > 255) {
                $bad ??= "Agent id for $plat: type a whole number from 1 to 255, or leave it empty for the built-in id.";
                continue;
            }
            $ids[$plat] = (int) $raw;
        }
        foreach (['windows', 'linux'] as $os) {
            $raw = is_string($argIn[$os] ?? null) ? trim($argIn[$os]) : '';
            $keep['mesh_args'][$os] = $raw;
            if ($raw === '') {
                continue;
            }
            $parts = preg_split('/\s+/', $raw) ?: [];
            if (count($parts) > 8 || array_filter($parts, static fn (string $a): bool => preg_match('/^-{0,2}[A-Za-z0-9][A-Za-z0-9=_.\/:@-]{0,99}\z/', $a) !== 1) !== []) {
                $bad ??= "Install arguments for $os: use at most 8 simple arguments separated by spaces (letters, digits and = _ . : / @ - only).";
                continue;
            }
            $args[$os] = $parts;
        }
        if ($bad !== null) {
            $_SESSION['ea_mesh_keep'] = $keep;
            flash_alert(nullable_htmlentities($bad . ' Nothing was saved.'), 'error');
            ea_scale_back('mesh');
        }
        $in['mesh_agent_ids'] = $ids;
        $in['mesh_install_args'] = $args;
    }
    if ($probing) {
        $in['mesh_probe_pin'] = true;
    }
    // IT-DS-35: a stored MeshCentral login key was entered for the old address; it is never sent to a new one (also by "Test"). Type it again.
    require_once __DIR__ . '/../../includes/integration_retarget.php';
    $ea_mesh_cur = $rmm->readModel()->settingsSummary();
    if (isset($in['mesh_url']) && trim((string) ($in['mesh_login_key'] ?? '')) === '' && !empty($ea_mesh_cur['mesh_login_key_set'])
        && integrationRetargeted((string) ($ea_mesh_cur['mesh_url'] ?? ''), (string) $in['mesh_url'])) {
        $_SESSION['ea_mesh_keep'] = $keep + ['mesh_url' => $in['mesh_url']];
        flash_alert('The MeshCentral address changed, so the stored login key cannot be reused: enter the login key again. Nothing was saved.', 'warning');
        ea_scale_back('mesh');
    }
    $r = $ea_admin->saveMesh($ea_who, $in, isset($_POST['test_mesh']));
    $rmm->syncState();   // the remote sub-switch follows mesh_enabled
    if (!$r->ok && $keep !== []) {
        $_SESSION['ea_mesh_keep'] = $keep;
    }
    // rc.15: Core's `warnings` (a pasted address for another host than the saved MeshCentral address) are shown with the result; the save itself succeeded.
    $meshWarn = is_array($r->data['warnings'] ?? null) ? array_values(array_filter($r->data['warnings'], 'is_string')) : [];
    $meshWarnText = $meshWarn === [] ? '' : ' Warning: ' . implode(' ', $meshWarn);
    if ($probing) {
        $_SESSION['ea_mesh_pin_probe'] = is_array($r->data['pin_probe'] ?? null) ? $r->data['pin_probe'] : null;
        if ($r->ok) {
            $pp = $_SESSION['ea_mesh_pin_probe'];
            if (is_array($pp) && !empty($pp['ok'])) {
                $msg = !empty($pp['publicly_trusted'])
                    ? 'Read the certificate from the Mesh server. It is publicly trusted, so no pin is needed: leave the pin empty.'
                    : 'Read the certificate from the Mesh server. The proposed pin is shown under the pin field: compare it with the hash MeshCentral shows, then use it and press Save.';
            } else {
                $msg = 'The settings were saved, but the certificate could not be read: ' . (is_array($pp) ? (string) ($pp['error'] ?? 'unknown error') : 'unknown error');
            }
            flash_alert(nullable_htmlentities($msg . $meshWarnText), $meshWarn !== [] || !is_array($pp) || empty($pp['ok']) ? 'warning' : 'success');
            ea_scale_back('mesh');
        }
    }
    flash_alert(nullable_htmlentities($r->message . $meshWarnText), !$r->ok ? 'error' : ($meshWarn !== [] ? 'warning' : 'success'));
    redirect();
}

// ================================================================================================================================================================
// RivetCore 1.0.0-rc.11: remote tools, file transfer, log collection, scale settings, partitioning and the external metric store. Core validates, authorizes and
// audits (RemoteActions::updateSettings, RmmSettings::update through RmmAdmin::saveSettings); this file only reads the form, shows Core's refusal text in the card
// it belongs to (an aria-live region, kept after the redirect) and keeps what the person typed when something was refused. Only values that changed are written.
// ================================================================================================================================================================

require_once dirname(__DIR__, 2) . '/includes/rmm_scale_admin.php';

use RivetCore\Rmm\Authz\RmmAbility;

/** Go back to a card on the settings page. */
function ea_scale_back(string $anchor): void
{
    redirect('settings_endpoint_agent.php#' . $anchor);
}

/** Lines of a textarea: trimmed, empty ones dropped. @return list<string> */
function ea_scale_lines($v): array
{
    $out = [];
    foreach (preg_split('/\R/', is_string($v) ? $v : '') ?: [] as $l) {
        $l = trim($l);
        if ($l !== '') {
            $out[] = $l;
        }
    }

    return $out;
}

/** A whole number from the form, or null (and an error in $errors) when it is not one. Nothing is clamped: Core's range message is what the person should see. */
function ea_scale_whole(string $key, string $label, array &$errors, ?int $default = null): ?int
{
    $v = $_POST[$key] ?? null;
    if ($v === null || (is_string($v) && trim($v) === '')) {
        return $default;
    }
    if (is_string($v) && preg_match('/^\s*-?\d{1,12}\s*$/', $v) === 1) {
        return (int) trim($v);
    }
    $errors[] = $label . ' must be a whole number.';

    return null;
}

/** A number-plus-unit field (name and name_unit) as a whole number of base units, or null with an error. @param array<string,int> $units */
function ea_scale_unit_whole(string $key, string $label, array $units, array &$errors): ?int
{
    $v = $_POST[$key] ?? null;
    if (!is_string($v) || trim($v) === '') {
        return null;
    }
    $unit = (string) ($_POST[$key . '_unit'] ?? '');
    if (!isset($units[$unit]) || preg_match('/^\s*\d{1,9}(\.\d{1,3})?\s*$/', $v) !== 1) {
        $errors[] = $label . ' must be a number (for example 50) with a unit.';

        return null;
    }

    return (int) round((float) trim($v) * $units[$unit]);
}

/** The administrator check every write below makes on the server (Core repeats it for its own operations). */
function ea_scale_require_admin($rmm, int $userId, string $anchor): void
{
    $denied = $rmm->authorizer()->check($userId, RmmAbility::ADMIN, 0, false);
    if ($denied !== null) {
        rivetRmmScaleMsg($anchor, 'error', $denied);
        ea_scale_back($anchor);
    }
}

/** The limits an administrator stored (without the defaults), as the array RmmSettings::update() takes back. @return array<string,int> */
function ea_scale_stored_limits($rmm): array
{
    $raw = $rmm->settings()->get(true)['limits_json'] ?? null;
    $d = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];

    return is_array($d) ? $d : [];
}

// ---------------------------------------------------------------- Remote tools

if (isset($_POST['save_remote_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'remote-tools');
    $rmm->settings()->refresh();
    $msgs = [];
    $want = !empty($_POST['feature_remote_tools']);
    if ($want !== $rmm->settings()->features()['remote_tools']) {
        $r = $rmm->remoteActions()->updateSettings($ea_who, ['features' => ['remote_tools' => $want]]);
        if (!$r->ok) {
            rivetRmmScaleMsg('remote-tools', 'error', $r->message);
            ea_scale_back('remote-tools');
        }
        $msgs[] = 'Remote tools switched ' . ($want ? 'on.' : 'off.');
    }
    $lvl3 = !empty($_POST['remote_manage_lvl3']) ? 1 : 0;
    $beforeRow = mysqli_fetch_assoc(mysqli_query($mysqli, 'SELECT config_rmm_remote_manage_lvl3 AS v FROM settings WHERE company_id = 1')) ?: ['v' => 0];
    if ((int) $beforeRow['v'] !== $lvl3) {
        mysqli_query($mysqli, "UPDATE settings SET config_rmm_remote_manage_lvl3 = $lvl3 WHERE company_id = 1");
        rivetRmmForgetAccess();
        logAction('RMM', 'Settings Changed', "$session_name changed the remote tools setting (level 3 script users with remote access may use them: " . ($lvl3 ? 'yes' : 'no') . ')');
        $msgs[] = 'Level 3 setting saved.';
    }
    $rmm->syncState();
    rivetRmmScaleMsg('remote-tools', $msgs === [] ? 'info' : 'success', $msgs === [] ? 'No change to save.' : implode(' ', $msgs));
    ea_scale_back('remote-tools');
}

// ---------------------------------------------------------------- Rivet Console (optional, off by default)

if (isset($_POST['save_console_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'rivet-console');
    require_once dirname(__DIR__, 2) . '/includes/console_connect.php';
    $rmm->settings()->refresh();
    $rmm->consoleSettings()->refresh();
    $old = ['console_public_url' => (string) ($_POST['console_public_url'] ?? ''), 'console_download_url' => (string) ($_POST['console_download_url'] ?? ''), 'feature_remote_console' => !empty($_POST['feature_remote_console']) ? 1 : 0];
    $msgs = [];
    // The download link is this edition's own setting: validate it before anything is written, so a refused form changes nothing.
    [$dlNew, $dlErr] = rivetConsoleValidateDownloadUrl($old['console_download_url']);
    if ($dlErr !== null) {
        rivetRmmScaleMsg('rivet-console', 'error', $dlErr, $old);
        ea_scale_back('rivet-console');
    }
    // The switch and the public address go through RemoteActions::updateSettings(): Core checks the administrator, validates the address (and returns its error text, shown
    // verbatim) and writes the audit row. Only values that changed are sent.
    $in = [];
    $want = !empty($_POST['feature_remote_console']);
    if ($want !== !empty($rmm->settings()->features()['remote_console'])) {
        $in['features'] = ['remote_console' => $want];
    }
    $pub = trim((string) ($_POST['console_public_url'] ?? ''));
    if ($pub !== $rmm->consoleSettings()->get()['public_url']) {
        $in['console_public_url'] = $pub;
    }
    if ($in !== []) {
        $r = $rmm->remoteActions()->updateSettings($ea_who, $in);
        $rmm->syncState();
        if (!$r->ok) {
            rivetRmmScaleMsg('rivet-console', 'error', $r->message, $old);
            ea_scale_back('rivet-console');
        }
        if (isset($in['features'])) {
            $msgs[] = 'Rivet Console switched ' . ($want ? 'on.' : 'off.');
        }
        if (isset($in['console_public_url'])) {
            $msgs[] = 'Public address saved.';
        }
    }
    if ($dlNew !== \ITFlow\Platform\PlatformSettings::get($mysqli, RIVET_CONSOLE_DOWNLOAD_KEY, '')) {
        $e = rivetConsoleSaveDownloadUrl($mysqli, (string) $dlNew);
        if ($e !== null) {
            rivetRmmScaleMsg('rivet-console', 'error', $e, $old);
            ea_scale_back('rivet-console');
        }
        $msgs[] = 'Download link saved.';
    }
    rivetRmmScaleMsg('rivet-console', $msgs === [] ? 'info' : 'success', $msgs === [] ? 'No change to save.' : implode(' ', $msgs));
    ea_scale_back('rivet-console');
}

// ---------------------------------------------------------------- File transfer

if (isset($_POST['save_filetransfer_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'file-transfer');
    $rmm->settings()->refresh();
    $rs = $rmm->remoteSettings();
    $rs->refresh();
    $errors = [];
    $in = [];
    $old = ['allow_linux' => (string) ($_POST['allow_linux'] ?? ''), 'allow_windows' => (string) ($_POST['allow_windows'] ?? ''), 'feature_filetransfer' => !empty($_POST['feature_filetransfer']) ? 1 : 0,
        'transfer_max_bytes' => $_POST['transfer_max_bytes'] ?? '', 'transfer_max_bytes_unit' => $_POST['transfer_max_bytes_unit'] ?? '', 'transfer_ttl_s' => $_POST['transfer_ttl_s'] ?? '', 'transfer_ttl_s_unit' => $_POST['transfer_ttl_s_unit'] ?? '',
        'transfer_store_max_bytes' => $_POST['transfer_store_max_bytes'] ?? '', 'transfer_store_max_bytes_unit' => $_POST['transfer_store_max_bytes_unit'] ?? ''];
    $want = !empty($_POST['feature_filetransfer']);
    if ($want !== $rmm->settings()->features()['filetransfer']) {
        $in['features'] = ['filetransfer' => $want];
        if ($want) {
            $in['accept_filetransfer_risk'] = !empty($_POST['accept_filetransfer_risk']);
        }
    }
    $allow = ['linux' => ea_scale_lines($_POST['allow_linux'] ?? ''), 'windows' => ea_scale_lines($_POST['allow_windows'] ?? '')];
    if ($allow !== $rs->allowRoots()) {
        $in['transfer_allow'] = $allow;
    }
    $limits = [];
    $bytes = ['KB' => 1024, 'MB' => 1048576, 'GB' => 1073741824];
    foreach (['transfer_max_bytes' => ['The largest file', $bytes], 'transfer_ttl_s' => ['How long a transfer is kept', ['minutes' => 60, 'hours' => 3600, 'days' => 86400]],
        'transfer_store_max_bytes' => ['The space for stored transfers', $bytes]] as $k => [$label, $units]) {
        $v = ea_scale_unit_whole($k, $label, $units, $errors);
        if ($v !== null && $v !== $rs->limits()[$k]) {
            $limits[$k] = $v;
        }
    }
    if ($limits !== []) {
        $in['limits'] = $limits;
    }
    if ($errors !== []) {
        rivetRmmScaleMsg('file-transfer', 'error', implode(' ', $errors), $old);
        ea_scale_back('file-transfer');
    }
    if ($in === []) {
        rivetRmmScaleMsg('file-transfer', 'info', 'No change to save.');
        ea_scale_back('file-transfer');
    }
    $r = $rmm->remoteActions()->updateSettings($ea_who, $in);
    $rmm->syncState();
    if (!$r->ok) {
        rivetRmmScaleMsg('file-transfer', 'error', $r->message, $old);
    } else {
        $bits = [];
        if (isset($in['features'])) {
            $bits[] = 'File transfer switched ' . ($want ? 'on' : 'off');
        }
        if (isset($in['transfer_allow'])) {
            $bits[] = 'allowed folders saved';
        }
        if (isset($in['limits'])) {
            $bits[] = 'limits saved';
        }
        rivetRmmScaleMsg('file-transfer', 'success', ucfirst(implode(', ', $bits)) . '.');
    }
    ea_scale_back('file-transfer');
}

if (isset($_POST['create_transfer_folder'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'file-transfer');
    $r = rivetRmmTransferDirCreate();
    logAction('RMM', 'Settings Changed', "$session_name asked to create the file transfer folder: " . ($r['ok'] ? ($r['created'] ? 'created' : 'already there') : 'refused'));
    rivetRmmScaleMsg('file-transfer', $r['ok'] ? 'success' : 'error', $r['message']);
    ea_scale_back('file-transfer');
}

// ---------------------------------------------------------------- Log collection

if (isset($_POST['save_logs_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'log-collection');
    $rmm->settings()->refresh();
    $rs = $rmm->remoteSettings();
    $rs->refresh();
    $errors = [];
    $in = [];
    $win = [];
    $lin = [];
    $winRows = [];
    $linRows = [];
    foreach (is_array($_POST['log_win'] ?? null) ? $_POST['log_win'] : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $ch = trim((string) ($row['channel'] ?? ''));
        $levels = array_values(array_filter(array_map('strval', is_array($row['levels'] ?? null) ? $row['levels'] : [])));
        $ids = [];
        foreach (preg_split('/[\s,;]+/', (string) ($row['event_ids'] ?? '')) ?: [] as $t) {
            if ($t !== '') {
                $ids[] = ctype_digit($t) && strlen($t) < 8 ? (int) $t : $t;
            }
        }
        $contains = ea_scale_lines($row['contains'] ?? '');
        $winRows[] = ['channel' => $ch, 'levels' => $levels, 'event_ids' => (string) ($row['event_ids'] ?? ''), 'contains' => (string) ($row['contains'] ?? '')];
        if ($ch === '') {
            continue;
        }
        $win[] = ['kind' => 'eventlog', 'channel' => $ch, 'levels' => $levels === [] ? ['critical', 'error', 'warning'] : $levels, 'event_ids' => $ids, 'contains' => $contains];
    }
    foreach (is_array($_POST['log_lin'] ?? null) ? $_POST['log_lin'] : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $units = preg_split('/[\s,;]+/', trim((string) ($row['units'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $idents = preg_split('/[\s,;]+/', trim((string) ($row['identifiers'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $contains = ea_scale_lines($row['contains'] ?? '');
        $min = (string) ($row['min_level'] ?? 'warning');
        $linRows[] = ['units' => (string) ($row['units'] ?? ''), 'identifiers' => (string) ($row['identifiers'] ?? ''), 'min_level' => $min, 'contains' => (string) ($row['contains'] ?? ''), 'keep' => !empty($row['keep']) ? 1 : 0];
        if ($units === [] && $idents === [] && $contains === [] && empty($row['keep'])) {
            continue;
        }
        $lin[] = ['kind' => 'journal', 'units' => $units, 'identifiers' => $idents, 'min_level' => $min, 'contains' => $contains];
    }
    $old = ['feature_logs' => !empty($_POST['feature_logs']) ? 1 : 0, 'win' => $winRows, 'lin' => $linRows];
    foreach (['logs_retention_days', 'logs_device_max_rows', 'logs_fleet_max_rows', 'logs_rate_per_min', 'logs_interval_s'] as $k) {
        $old[$k] = $_POST[$k] ?? '';
    }
    $want = !empty($_POST['feature_logs']);
    $wasOn = $rmm->settings()->features()['logs'];
    if ($want !== $wasOn) {
        $in['features'] = ['logs' => $want];
        if ($want) {
            $in['accept_logs_storage'] = !empty($_POST['accept_logs_storage']);
        }
    }
    $sources = ['linux' => $lin, 'windows' => $win];
    $curSources = ['linux' => $rs->logSources('linux'), 'windows' => $rs->logSources('windows')];
    if (json_encode($sources) !== json_encode($curSources)) {
        $in['logs_collect'] = $sources;
    }
    // RivetCore 1.0.0-rc.54: the preset checklist. Saved as an explicit choice (an empty list included); the baseline flag goes along only with the first enable.
    $pre = rivetRmmLogPresetInput($rs->summary(), $_POST, $wasOn, $want);
    if ($pre['ticked'] !== null) {
        $old['log_presets_form'] = 1;
        $old['log_presets'] = $pre['ticked'];
    }
    if ($pre['presets'] !== null) {
        $in['logs_collect'] = ($in['logs_collect'] ?? []) + ['presets' => $pre['presets']];
    }
    if ($pre['compliance_baseline_if_unset']) {
        $in['compliance_baseline_if_unset'] = true;
    }
    $limits = [];
    $labels = ['logs_retention_days' => 'Keep entries for (days)', 'logs_device_max_rows' => 'Entries kept per device', 'logs_fleet_max_rows' => 'Entries kept for the whole fleet',
        'logs_rate_per_min' => 'Entries one device may send per minute', 'logs_interval_s' => 'How often a device sends (seconds)'];
    foreach ($labels as $k => $label) {
        $v = ea_scale_whole($k, $label, $errors);
        if ($v !== null && $v !== $rs->limits()[$k]) {
            $limits[$k] = $v;
        }
    }
    if ($limits !== []) {
        $in['limits'] = $limits;
    }
    if ($errors !== []) {
        rivetRmmScaleMsg('log-collection', 'error', implode(' ', $errors), $old);
        ea_scale_back('log-collection');
    }
    if ($in === []) {
        rivetRmmScaleMsg('log-collection', 'info', 'No change to save.');
        ea_scale_back('log-collection');
    }
    $r = $rmm->remoteActions()->updateSettings($ea_who, $in);
    $rmm->syncState();
    if (!$r->ok) {
        rivetRmmScaleMsg('log-collection', 'error', $r->message, $old);
    } else {
        $bits = [];
        if (isset($in['features'])) {
            $bits[] = 'Log collection switched ' . ($want ? 'on' : 'off');
        }
        if (isset($in['logs_collect'])) {
            $bits[] = isset($in['logs_collect']['presets']) && count($in['logs_collect']) === 1 ? 'presets saved' : 'sources saved';
        }
        if (isset($in['limits'])) {
            $bits[] = 'limits saved';
        }
        rivetRmmScaleMsg('log-collection', 'success', ucfirst(implode(', ', $bits)) . '.');
    }
    ea_scale_back('log-collection');
}

// RivetCore 1.0.0-rc.54: "Apply compliance baseline". Administrators only (checked again here); adds the baseline to the presets already chosen, never switches log collection on.
if (isset($_POST['apply_log_preset_baseline'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'log-collection');
    $rmm->settings()->refresh();
    $before = $rmm->remoteSettings()->logPresets();
    $r = $rmm->remoteActions()->applyLogPresetBaseline($ea_who);
    $rmm->syncState();
    if (!$r->ok) {
        rivetRmmScaleMsg('log-collection', 'error', $r->message);
    } else {
        $rmm->remoteSettings()->refresh();
        $added = count(array_diff($rmm->remoteSettings()->logPresets(), $before));
        $logsOn = $rmm->settings()->features()['logs'];
        rivetRmmScaleMsg('log-collection', 'success', ($added > 0 ? "Compliance baseline applied: $added preset" . ($added === 1 ? '' : 's') . ' added.' : 'The compliance baseline was already saved; nothing changed.')
            . ($logsOn ? '' : ' Log collection is still off, so nothing is collected until you switch it on.'));
    }
    ea_scale_back('log-collection');
}

// ---------------------------------------------------------------- Scale settings (cache, ingest, herd control, check touch, partition shape)

if (isset($_POST['save_scale_settings'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'scale');
    $rmm->settings()->refresh();
    $cur = $rmm->settings()->limits();
    $errors = [];
    $want = [];
    $labels = ['cache_fresh_s' => 'Cache fresh time', 'cache_stale_s' => 'Cache extra stale time', 'ingest_max_running' => 'Most ingest jobs running at once', 'ingest_batch' => 'Ingest jobs per worker pass',
        'check_touch_s' => 'Check "last seen" refresh', 'partition_span_days' => 'Days per partition', 'partition_ahead' => 'Partitions created ahead',
        'warm_start_pct' => 'Warm start share', 'warm_quiet_s' => 'Warm start quiet gap', 'warm_start_s' => 'Warm start length', 'client_bucket_burst' => 'Department burst', 'client_bucket_per_min' => 'Department check-ins per minute'];
    $old = [];
    foreach ($labels as $k => $label) {
        $old[$k] = $_POST[$k] ?? '';
        $v = ea_scale_whole($k, $label, $errors);
        if ($v !== null) {
            $want[$k] = $v;
        }
    }
    if (isset($_POST['metrics_form'])) {
        // RivetCore 1.0.0-rc.25 limit metrics_extended (0/1): a plain switch; only written when it changed.
        $old['metrics_extended_on'] = !empty($_POST['metrics_extended_on']) ? 1 : 0;
        $want['metrics_extended'] = $old['metrics_extended_on'];
    }
    $old['warm_on'] = !empty($_POST['warm_on']) ? 1 : 0;
    $old['bucket_on'] = !empty($_POST['bucket_on']) ? 1 : 0;
    if (isset($_POST['warm_on']) || isset($_POST['herd_form'])) {
        if (!$old['warm_on']) {
            $want['warm_start_s'] = 0;
            unset($want['warm_start_pct'], $want['warm_quiet_s']);
        } elseif (($want['warm_start_s'] ?? 0) <= 0) {
            $want['warm_start_s'] = 600;
        }
        if (!$old['bucket_on']) {
            $want['client_bucket_burst'] = 0;
            $want['client_bucket_per_min'] = 0;
        } else {
            $sg = rivetRmmScaleBucketSuggestion($mysqli, (int) ($rmm->settings()->get()['check_in_interval_s'] ?? 300));
            if (($want['client_bucket_per_min'] ?? 0) <= 0) {
                $want['client_bucket_per_min'] = $sg['per_min'];
            }
            if (($want['client_bucket_burst'] ?? 0) <= 0) {
                $want['client_bucket_burst'] = $sg['burst'];
            }
        }
    }
    if ($errors !== []) {
        rivetRmmScaleMsg('scale', 'error', implode(' ', $errors), $old);
        ea_scale_back('scale');
    }
    $changed = array_filter($want, static fn ($v, $k) => ($cur[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
    if ($changed === []) {
        rivetRmmScaleMsg('scale', 'info', 'No change to save.');
        ea_scale_back('scale');
    }
    $r = $ea_admin->saveSettings($ea_who, ['limits_json' => array_merge(ea_scale_stored_limits($rmm), $changed)]);
    if (!$r->ok) {
        rivetRmmScaleMsg('scale', 'error', $r->message, $old);
        ea_scale_back('scale');
    }
    $rmm->syncState();
    logAction('RMM', 'Settings Changed', "$session_name changed the RMM scale settings (" . implode(', ', array_map(static fn ($k, $v) => "$k=$v", array_keys($changed), $changed)) . ')');
    rivetRmmScaleMsg('scale', 'success', 'Scale settings saved (' . count($changed) . ' value' . (count($changed) === 1 ? '' : 's') . ' changed).');
    ea_scale_back('scale');
}

// ---------------------------------------------------------------- Partitioning
// RivetCore 1.0.0-rc.41 (issue #89 phase 4): RmmModule::partitions() is the MariaDB partition tool and always queries the CONTROL database's
// Sql object, regardless of the data store setting (docs/design/rmm-data-store.md section 7/13: "RmmModule::partitions() is MariaDB-only").
// With the data store switched to PostgreSQL, calling it would probe/convert tables that no longer hold the active history (the "left behind"
// MariaDB copy). The card hides these buttons on PostgreSQL already; this guard refuses a crafted POST too.

/** True while the RMM data store is MariaDB (the only store the partition tool below understands). */
function ea_scale_require_mariadb_store($rmm, string $anchor): void
{
    if ($rmm->settings()->dataStore() !== \RivetCore\Rmm\Store\RmmDataStoreKind::MARIADB) {
        rivetRmmScaleMsg($anchor, 'error', 'The RMM data store is PostgreSQL; its partitions are managed automatically and this tool does not apply. Nothing was changed.');
        ea_scale_back($anchor);
    }
}

if (isset($_POST['partition_probe'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'partitioning');
    ea_scale_require_mariadb_store($rmm, 'partitioning');
    $probe = $rmm->partitions()->probe();   // really creates, partitions and drops a one-column scratch table; nothing else is touched
    $w = rivetRmmScaleProbeWords($probe);
    rivetRmmScaleMsg('partitioning', $w['can'] || !empty($w['history']['partitioned']) ? 'success' : 'warning', $w['summary']);
    ea_scale_back('partitioning');
}

if (isset($_POST['partition_enable'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'partitioning');
    ea_scale_require_mariadb_store($rmm, 'partitioning');
    if (empty($_POST['confirm_partition'])) {
        rivetRmmScaleMsg('partitioning', 'error', 'Tick the box to confirm that you understand the table is copied once and writers wait while it is. Nothing was changed.');
        ea_scale_back('partitioning');
    }
    $probe = $rmm->partitions()->probe();   // always asked again: the answer on the screen may be old
    $w = rivetRmmScaleProbeWords($probe);
    if (!empty($w['history']['partitioned'])) {
        rivetRmmScaleMsg('partitioning', 'info', 'The check-history table is already partitioned.');
        ea_scale_back('partitioning');
    }
    if (!$w['can']) {
        rivetRmmScaleMsg('partitioning', 'error', 'Not enabled. ' . $w['summary']);
        ea_scale_back('partitioning');
    }
    @set_time_limit(0);
    ignore_user_abort(true);
    $lim = $rmm->settings()->limits();
    $c = $rmm->partitions()->convert('endpoint_agent_check_history', (int) $lim['partition_span_days'], (int) $lim['partition_ahead']);
    if (!$c['ok']) {
        logAction('RMM', 'Settings Changed', "$session_name tried to enable table partitioning: failed");
        rivetRmmScaleMsg('partitioning', 'error', 'The table could not be converted: ' . $c['message'] . ' Nothing was switched on.');
        ea_scale_back('partitioning');
    }
    $rmm->partitions()->probe();   // so the answer kept for the page says "already done" instead of the one from before the copy
    $r = $ea_admin->saveSettings($ea_who, ['limits_json' => array_merge(ea_scale_stored_limits($rmm), ['partitioning' => 1])]);
    logAction('RMM', 'Settings Changed', "$session_name enabled table partitioning for the endpoint agent check history (" . $c['message'] . ')');
    rivetRmmScaleMsg('partitioning', $r->ok ? 'success' : 'warning', 'Partitioning is on. ' . $c['message'] . ($r->ok ? '' : ' The setting itself was not saved: ' . $r->message));
    ea_scale_back('partitioning');
}

// PostgreSQL store: the same administrator limit ("partitioning", 0 by default) the MariaDB buttons set, as a plain switch. Core's housekeeping job does the
// rest (native mode: creates the next partition_ahead days of partitions and drops the ones past retention; TimescaleDB: compression and chunk drops).
if (isset($_POST['pg_partitioning_set'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'partitioning');
    if ($rmm->settings()->dataStore() === \RivetCore\Rmm\Store\RmmDataStoreKind::MARIADB) {
        rivetRmmScaleMsg('partitioning', 'error', 'The RMM data store is MariaDB; use the probe and Enable partitioning controls on this card. Nothing was changed.');
        ea_scale_back('partitioning');
    }
    $on = !empty($_POST['pg_partitioning']) ? 1 : 0;
    $r = $ea_admin->saveSettings($ea_who, ['limits_json' => array_merge(ea_scale_stored_limits($rmm), ['partitioning' => $on])]);
    logAction('RMM', 'Settings Changed', "$session_name turned " . ($on ? 'on' : 'off') . ' time partitioning of the check history (PostgreSQL)');
    rivetRmmScaleMsg('partitioning', $r->ok ? 'success' : 'error', $r->ok ? ($on ? 'Time partitioning is on. The next housekeeping run creates the partitions and drops expired ones.' : 'Time partitioning is off. Old rows are removed by batched deletes again.') : 'The setting was not saved.');
    ea_scale_back('partitioning');
}

if (isset($_POST['partition_disable'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'partitioning');
    $r = $ea_admin->saveSettings($ea_who, ['limits_json' => array_merge(ea_scale_stored_limits($rmm), ['partitioning' => 0])]);
    logAction('RMM', 'Settings Changed', "$session_name turned off automatic table partitioning");
    rivetRmmScaleMsg('partitioning', $r->ok ? 'success' : 'error', $r->ok ? 'Automatic partitioning is off. Tables that are already partitioned stay partitioned and keep being maintained; see the note below to convert one back.' : $r->message);
    ea_scale_back('partitioning');
}

// ---------------------------------------------------------------- External metric store

if (isset($_POST['save_extstore'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'ext-store');
    $flags = rivetRmmExtStoreFlags($mysqli);
    $enabled = !empty($_POST['extstore_enabled']);
    $new = [];
    $errors = [];
    foreach (['write_url' => ['write', 'write address'], 'read_url' => ['read', 'read address']] as $f => [$flag, $label]) {
        $v = trim((string) ($_POST['extstore_' . $f] ?? ''));
        if (!empty($_POST['extstore_clear_' . $f])) {
            $new[$f] = null;
        } elseif ($v !== '') {
            $why = rivetRmmExtStoreUrlProblem($mysqli, $v);
            if ($why !== null) {
                $errors[] = 'The ' . $label . ' is not accepted: ' . $why;
            } else {
                $new[$f] = $v;
            }
        }
    }
    $tok = (string) ($_POST['extstore_token'] ?? '');
    if (!empty($_POST['extstore_clear_token'])) {
        $new['token'] = null;
    } elseif ($tok !== '') {
        if (strlen($tok) > 500 || preg_match('/[\x00-\x1f\x7f]/', $tok) === 1) {
            $errors[] = 'The token is too long or contains control characters.';
        } else {
            $new['token'] = $tok;
        }
    }
    $hasWrite = array_key_exists('write_url', $new) ? $new['write_url'] !== null : $flags['write'];
    if ($enabled && !$hasWrite && $errors === []) {
        $errors[] = 'The external store needs a write address before it can be switched on.';
    }
    if ($errors !== []) {
        rivetRmmScaleMsg('ext-store', 'error', implode(' ', $errors));
        ea_scale_back('ext-store');
    }
    $sets = ['config_rmm_extstore_enabled = ' . ($enabled ? 1 : 0)];
    foreach (['write_url' => 'config_rmm_extstore_write_url', 'read_url' => 'config_rmm_extstore_read_url', 'token' => 'config_rmm_extstore_token'] as $f => $col) {
        if (array_key_exists($f, $new)) {
            $sets[] = "$col = " . ($new[$f] === null ? 'NULL' : "'" . mysqli_real_escape_string($mysqli, encryptSetting($new[$f])) . "'");
        }
    }
    $changed = $enabled !== $flags['enabled'] || count($sets) > 1;
    if (!$changed) {
        rivetRmmScaleMsg('ext-store', 'info', 'No change to save.');
        ea_scale_back('ext-store');
    }
    mysqli_query($mysqli, 'UPDATE settings SET ' . implode(', ', $sets) . ' WHERE company_id = 1');
    $what = [];
    foreach (['write_url' => 'write address', 'read_url' => 'read address', 'token' => 'token'] as $f => $label) {
        if (array_key_exists($f, $new)) {
            $what[] = $label . ($new[$f] === null ? ' removed' : ' replaced');
        }
    }
    logAction('RMM', 'Settings Changed', "$session_name changed the external metric store settings (" . ($enabled ? 'on' : 'off') . ($what ? '; ' . implode(', ', $what) : '') . '; values are not logged)');
    rivetRmmScaleMsg('ext-store', 'success', 'External metric store settings saved (' . ($enabled ? 'switched on' : 'switched off') . '). Run "Test connection" to check them.');
    ea_scale_back('ext-store');
}

if (isset($_POST['test_extstore'])) {
    $json = stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $okToken = is_string($_POST['csrf_token'] ?? null) && hash_equals($_POST['csrf_token'], (string) $_SESSION['csrf_token']);
    $denied = $okToken ? $rmm->authorizer()->check((int) $session_user_id, RmmAbility::ADMIN, 0, false) : 'The page security token is no longer valid. Reload the page and try again.';
    if ($denied !== null) {
        if ($json) {
            http_response_code($okToken ? 403 : 400);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'status' => 'denied', 'message' => $denied]);
            exit;
        }
        $okToken ? ea_scale_require_admin($rmm, (int) $session_user_id, 'ext-store') : validateCSRFToken('');
    }
    // What is typed is tested; what is left empty falls back to the saved value (which is never sent to the browser).
    $saved = rivetRmmExtStoreStored($mysqli);
    $w = trim((string) ($_POST['extstore_write_url'] ?? ''));
    $rd = trim((string) ($_POST['extstore_read_url'] ?? ''));
    $tk = (string) ($_POST['extstore_token'] ?? '');
    $res = rivetRmmExtStoreTest($mysqli, $w !== '' ? $w : $saved['write'], $rd !== '' ? $rd : ($w !== '' ? '' : $saved['read']), $tk !== '' ? $tk : $saved['token']);
    logAction('RMM', 'Settings Changed', "$session_name tested the external metric store connection: " . $res['status']);
    if ($json) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($res);
        exit;
    }
    rivetRmmScaleMsg('ext-store', $res['ok'] ? 'success' : 'error', $res['message']);
    ea_scale_back('ext-store');
}

// ------------------------------------------------------------------------------------------------------------------------------------------------------------
// RivetCore 1.0.0-rc.41 (issue #89 phase 4, BETA ONLY): the "RMM data store" card (connection, test, switch, migrate). Every write goes through
// RivetCore\Rmm\Store\DataStoreSwitch / RmmModule::storeMigrator() (rivet/rivet-core); this file only builds the arguments, authorizes and audits.
// The migration itself never runs inside this request - it is launched detached (includes/rmm_data_store_cli.php) and polled from the card.
// ------------------------------------------------------------------------------------------------------------------------------------------------------------

/** host/port/database/user/sslmode/schema/sslrootcert from $_POST, trimmed; password is '' when the field was left blank (keep the stored one). */
function ea_datastore_conn_from_post(): array
{
    $in = [
        'host' => trim((string) ($_POST['ds_host'] ?? '')),
        'port' => (int) ($_POST['ds_port'] ?? 5432),
        'database' => trim((string) ($_POST['ds_db'] ?? '')),
        'user' => trim((string) ($_POST['ds_user'] ?? '')),
        'password' => (string) ($_POST['ds_pass'] ?? ''),
        'sslmode' => trim((string) ($_POST['ds_sslmode'] ?? 'prefer')),
        'schema' => trim((string) ($_POST['ds_schema'] ?? 'public')),
        'sslrootcert' => trim((string) ($_POST['ds_rootcert'] ?? '')) !== '' ? trim((string) $_POST['ds_rootcert']) : null,
    ];
    // RivetCore 1.0.0-rc.53: a remote host with sslmode disable/allow/prefer is refused unless this is strictly true. It is an explicit admin
    // checkbox (never defaulted, never stored: it has to be ticked again on every save and test); Core audit-logs each acknowledgement.
    if (($_POST['ds_insecure_ack'] ?? '') === '1') {
        $in['allow_insecure_transport'] = true;
    }

    return $in;
}

if (isset($_POST['save_datastore_connection'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    $in = ea_datastore_conn_from_post();
    $errors = $rmm->dataStoreSwitch()->saveConnection($in);
    if ($errors !== []) {
        rivetRmmScaleMsg('datastore', 'error', implode(' ', $errors), $in + ['password' => '']);
    } else {
        logAction('RMM', 'Settings Changed', "$session_name saved the RMM PostgreSQL connection settings (password not logged)." . (isset($in['allow_insecure_transport']) ? ' The administrator accepted an unencrypted connection to a remote host.' : ''));
        rivetRmmScaleMsg('datastore', 'success', 'Connection saved. Run "Test connection" before switching.');
    }
    ea_scale_back('datastore');
}

// Remove the stored password and switch the connection to peer authentication. DataStoreSwitch can never do this on its own: a blank password
// means "keep the stored one" for the same target, and "enter the password again" if the target changed, so a stored password could only
// ever be replaced by another one. The stored value is therefore lifted out of the row for the length of the test, the connection is tested
// and saved with NO password, and the original sealed value is put back byte for byte if anything fails. It is never read into a message,
// log or response.
if (isset($_POST['clear_datastore_password'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    $stored = $rmm->dataStoreSwitch()->connectionSettings();
    if ($stored === null || empty($stored['password_set'])) {
        rivetRmmScaleMsg('datastore', 'error', 'No password is stored; nothing to remove.');
        ea_scale_back('datastore');
    }
    if (empty($_POST['ds_peer_ack'])) {
        rivetRmmScaleMsg('datastore', 'error', 'Tick the box to confirm PostgreSQL is set up for peer authentication first. Nothing was changed.');
        ea_scale_back('datastore');
    }
    $in = ea_datastore_conn_from_post();
    $in['password'] = '';
    if (strpos($in['host'], '/') !== 0) {
        rivetRmmScaleMsg('datastore', 'error', 'Peer authentication only works over a unix socket: set Host to the socket directory (for example /var/run/postgresql). Nothing was changed.', $in);
        ea_scale_back('datastore');
    }
    $restore = static function (?string $sealed) use ($mysqli): void {
        $stmt = mysqli_prepare($mysqli, 'UPDATE rmm_data_store_connection SET password_sealed = ? WHERE id = 1');
        mysqli_stmt_bind_param($stmt, 's', $sealed);
        mysqli_stmt_execute($stmt);
        mysqli_stmt_close($stmt);
    };
    $res = mysqli_query($mysqli, 'SELECT password_sealed FROM rmm_data_store_connection WHERE id = 1');
    $row = $res ? mysqli_fetch_row($res) : null;
    if ($row === null || $row === false) {
        rivetRmmScaleMsg('datastore', 'error', 'The stored connection could not be read. Nothing was changed.');
        ea_scale_back('datastore');
    }
    $original = $row[0] === null ? null : (string) $row[0];
    $restore(null);
    try {
        $test = $rmm->dataStoreSwitch()->testConnection($in);
        $errors = $test['ok'] ? $rmm->dataStoreSwitch()->saveConnection($in) : [];
    } catch (\Throwable $e) {
        $restore($original);
        throw $e;
    }
    if (!$test['ok'] || $errors !== []) {
        $restore($original);
        $failed = $test['ok'] ? implode(' ', $errors) : implode(' ', array_filter(array_map(static fn (array $c) => $c['ok'] ? '' : $c['message'], $test['checks'])));
        rivetRmmScaleMsg('datastore', 'error', 'The password was NOT removed (the stored one is kept): ' . ($failed !== '' ? $failed : 'the passwordless connection test failed.'), $in);
        ea_scale_back('datastore');
    }
    $rmm->dataStoreSwitch()->testConnection();   // saveConnection() cleared the tested mark; put it back
    mysqli_query($mysqli, 'DELETE FROM rivetit_rmm_pg_credential_meta WHERE id = 1');   // nothing left to age
    logAction('RMM', 'Settings Changed', "$session_name removed the stored RMM PostgreSQL password; the connection now uses peer authentication.");
    rivetRmmScaleMsg('datastore', 'success', 'Stored password removed. The connection now uses peer authentication and was verified without a password.');
    ea_scale_back('datastore');
}

if (isset($_POST['change_datastore_password'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    $newPassword = (string) ($_POST['ds_newpass'] ?? '');
    if ($newPassword === '') {
        rivetRmmScaleMsg('datastore', 'error', 'Type the new password. Nothing was changed.');
        ea_scale_back('datastore');
    }
    $stored = $rmm->dataStoreSwitch()->connectionSettings();
    if ($stored === null) {
        rivetRmmScaleMsg('datastore', 'error', 'No connection is saved yet; use "Save connection" first.');
        ea_scale_back('datastore');
    }
    // Same target as already stored (host/port/role/database/schema/sslmode unchanged) - only the password itself changes, and it is
    // TESTED before the sealed value is replaced; a failed test changes nothing (DataStoreSwitch::saveConnection() is not called).
    $candidate = ['host' => $stored['host'], 'port' => $stored['port'], 'database' => $stored['database'], 'user' => $stored['user'],
        'sslmode' => $stored['sslmode'], 'schema' => $stored['schema'], 'password' => $newPassword];
    if ($stored['sslrootcert'] !== null) {
        $candidate['sslrootcert'] = $stored['sslrootcert'];
    }
    $test = $rmm->dataStoreSwitch()->testConnection($candidate);
    if (!$test['ok']) {
        $failed = implode(' ', array_filter(array_map(static fn (array $c) => $c['ok'] ? '' : $c['message'], $test['checks'])));
        rivetRmmScaleMsg('datastore', 'error', 'The new password was NOT saved: the test failed. ' . ($failed !== '' ? $failed : 'Connection test failed.'));
        ea_scale_back('datastore');
    }
    $errors = $rmm->dataStoreSwitch()->saveConnection($candidate);
    if ($errors !== []) {
        rivetRmmScaleMsg('datastore', 'error', 'The test passed but the save failed: ' . implode(' ', $errors));
        ea_scale_back('datastore');
    }
    // saveConnection() clears the stored connection's tested mark (test_ok = 0, tested_at = NULL) whenever it writes, even for a live
    // PostgreSQL store, which would leave the Update page and the card reporting a working store as "never tested". The candidate was
    // just tested, so re-test the now-stored connection to put the mark back (testConnection(null) only ever updates that mark).
    $rmm->dataStoreSwitch()->testConnection();
    // Edition-owned table (rmm_data_store_connection is RivetCore's); never holds the password, only when it last changed.
    $now = gmdate('Y-m-d H:i:s');
    mysqli_query($mysqli, 'INSERT INTO rivetit_rmm_pg_credential_meta (id, changed_at, changed_by) VALUES (1, \'' . mysqli_real_escape_string($mysqli, $now) . '\', ' . (int) $session_user_id . ')
        ON DUPLICATE KEY UPDATE changed_at = VALUES(changed_at), changed_by = VALUES(changed_by)');
    logAction('RMM', 'Settings Changed', "$session_name changed the RMM PostgreSQL password after a successful test (password not logged).");
    rivetRmmScaleMsg('datastore', 'success', 'Password changed and verified.');
    ea_scale_back('datastore');
}

if (isset($_POST['test_datastore'])) {
    $json = stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    $okToken = is_string($_POST['csrf_token'] ?? null) && hash_equals($_POST['csrf_token'], (string) $_SESSION['csrf_token']);
    $denied = $okToken ? $rmm->authorizer()->check((int) $session_user_id, RmmAbility::ADMIN, 0, false) : 'The page security token is no longer valid. Reload the page and try again.';
    if ($denied !== null) {
        if ($json) {
            http_response_code($okToken ? 403 : 400);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'checks' => [], 'message' => $denied]);
            exit;
        }
        $okToken ? ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore') : validateCSRFToken('');
    }
    $in = ea_datastore_conn_from_post();
    // Blank host/db/user means "test the stored connection" (the form was submitted with nothing changed); otherwise test exactly what is typed, unsaved.
    $tryUnsaved = $in['host'] !== '' || $in['database'] !== '' || $in['user'] !== '';
    // The form always posts its filled-in fields, so an unchanged form would be tested as "unsaved" and the result never recorded (the card and the
    // Update page kept saying "never tested"). When nothing differs from the saved connection and no new password was typed, test the saved one:
    // RivetCore records the result only for that.
    $stored = $tryUnsaved && $in['password'] === '' ? $rmm->dataStoreSwitch()->connectionSettings() : null;
    if ($stored !== null
        && $in['host'] === (string) $stored['host'] && (int) $in['port'] === (int) $stored['port']
        && $in['database'] === (string) $stored['database'] && $in['user'] === (string) $stored['user']
        && $in['sslmode'] === (string) $stored['sslmode'] && $in['schema'] === (string) $stored['schema']
        && (string) ($in['sslrootcert'] ?? '') === (string) ($stored['sslrootcert'] ?? '')) {
        $tryUnsaved = false;
    }
    $res = $rmm->dataStoreSwitch()->testConnection($tryUnsaved ? $in : null);
    if ($res['ok']) {
        $message = 'Connected. Server ' . ($res['server_version'] ?? '?') . ', ' . ($res['storage_mode'] ?? 'no schema yet') . '.';
    } else {
        $failed = implode(' ', array_filter(array_map(static fn (array $c) => $c['ok'] ? '' : $c['message'], $res['checks'])));
        $message = $failed !== '' ? $failed : 'The connection test failed.';
    }
    if ($res['warnings'] !== []) {
        $message .= ' ' . implode(' ', $res['warnings']);
    }
    logAction('RMM', 'Settings Changed', "$session_name tested the RMM PostgreSQL connection: " . ($res['ok'] ? 'ok' : 'failed') . (isset($in['allow_insecure_transport']) ? ' (administrator accepted an unencrypted connection to a remote host)' : ''));
    if ($json) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => $res['ok'], 'message' => $message, 'detail' => $res]);
        exit;
    }
    rivetRmmScaleMsg('datastore', $res['ok'] ? 'success' : 'error', $message);
    ea_scale_back('datastore');
}

if (isset($_POST['switch_datastore_postgres'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    if (empty($_POST['ds_ack_no_data_move'])) {
        rivetRmmScaleMsg('datastore', 'error', \RivetCore\Rmm\Store\DataStoreSwitch::NO_DATA_MOVE_NOTICE . ' Confirm the checkbox to switch.');
        ea_scale_back('datastore');
    }
    $res = $rmm->dataStoreSwitch()->switchTo('postgres', ['acknowledge_no_data_move' => true, 'actor' => (string) $session_name]);
    if (!$res['ok']) {
        rivetRmmScaleMsg('datastore', 'error', implode(' ', $res['errors']));
    } else {
        logAction('RMM', 'Settings Changed', "$session_name switched the RMM data store to PostgreSQL.");
        rivetRmmScaleMsg('datastore', 'success', 'Switched to PostgreSQL. ' . ($res['notice'] ?? ''));
    }
    ea_scale_back('datastore');
}

if (isset($_POST['switch_datastore_mariadb'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    $res = $rmm->dataStoreSwitch()->switchTo('mariadb', ['actor' => (string) $session_name]);
    logAction('RMM', 'Settings Changed', "$session_name switched the RMM data store back to MariaDB.");
    rivetRmmScaleMsg('datastore', $res['ok'] ? 'success' : 'error', $res['ok'] ? ($res['notice'] ?? 'Switched back to MariaDB.') : implode(' ', $res['errors']));
    ea_scale_back('datastore');
}

if (isset($_POST['migrate_datastore_dry_run']) || isset($_POST['migrate_datastore_start'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    $from = (string) ($_POST['ds_from'] ?? '');
    $to = (string) ($_POST['ds_to'] ?? '');
    if (!in_array($from, ['mariadb', 'postgres'], true) || !in_array($to, ['mariadb', 'postgres'], true) || $from === $to) {
        rivetRmmScaleMsg('datastore', 'error', 'Choose a valid "from" and "to" data store.');
        ea_scale_back('datastore');
    }
    $args = ['--from=' . $from, '--to=' . $to, '--actor=' . (string) $session_name];
    $dryRun = isset($_POST['migrate_datastore_dry_run']);
    if ($dryRun) {
        $args[] = '--dry-run';
    }
    $launch = rivetRmmDataStoreLaunchMigrate($args);
    if (!$launch['ok']) {
        rivetRmmScaleMsg('datastore', 'error', $launch['error'] ?? 'The migration could not be started.');
    } else {
        rivetRmmDataStoreRememberLog($launch['log']);
        logAction('RMM', 'Settings Changed', "$session_name started" . ($dryRun ? ' a dry run of' : '') . " the RMM data store migration $from -> $to (pid {$launch['pid']}).");
        rivetRmmScaleMsg('datastore', 'success', ($dryRun ? 'Dry run' : 'Migration') . ' started in the background. Refresh the progress box below to follow it.');
    }
    ea_scale_back('datastore');
}

if (isset($_POST['migrate_datastore_resume'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    $run = $rmm->dataStoreSwitch()->status()['migration'] ?? null;
    if ($run === null) {
        rivetRmmScaleMsg('datastore', 'error', 'No migration run to resume.');
        ea_scale_back('datastore');
    }
    $launch = rivetRmmDataStoreLaunchMigrate(['--from=' . $run['from_store'], '--to=' . $run['to_store'], '--resume', '--actor=' . (string) $session_name]);
    if (!$launch['ok']) {
        rivetRmmScaleMsg('datastore', 'error', $launch['error'] ?? 'The migration could not be resumed.');
    } else {
        rivetRmmDataStoreRememberLog($launch['log']);
        logAction('RMM', 'Settings Changed', "$session_name resumed the RMM data store migration run #{$run['run_id']}.");
        rivetRmmScaleMsg('datastore', 'success', 'Resumed in the background. Refresh the progress box below to follow it.');
    }
    ea_scale_back('datastore');
}

if (isset($_POST['migrate_datastore_abort'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    $launch = rivetRmmDataStoreLaunchMigrate(['--abort', '--actor=' . (string) $session_name]);
    logAction('RMM', 'Settings Changed', "$session_name aborted the RMM data store migration.");
    rivetRmmScaleMsg('datastore', $launch['ok'] ? 'success' : 'error', $launch['ok'] ? 'Abort requested.' : ($launch['error'] ?? 'Could not abort.'));
    ea_scale_back('datastore');
}

if (isset($_POST['migrate_datastore_rollback'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    $launch = rivetRmmDataStoreLaunchMigrate(['--rollback', '--actor=' . (string) $session_name]);
    if ($launch['ok']) {
        rivetRmmDataStoreRememberLog($launch['log']);
    }
    logAction('RMM', 'Settings Changed', "$session_name started a rollback of the RMM data store migration.");
    rivetRmmScaleMsg('datastore', $launch['ok'] ? 'success' : 'error', $launch['ok'] ? 'Rollback started in the background.' : ($launch['error'] ?? 'Could not roll back.'));
    ea_scale_back('datastore');
}

if (isset($_POST['migrate_datastore_purge'])) {
    validateCSRFToken($_POST['csrf_token']);
    ea_scale_require_admin($rmm, (int) $session_user_id, 'datastore');
    if ((string) ($_POST['ds_purge_confirm'] ?? '') !== 'PURGE') {
        rivetRmmScaleMsg('datastore', 'error', 'Type PURGE exactly to confirm. Nothing was deleted.');
        ea_scale_back('datastore');
    }
    $run = $rmm->dataStoreSwitch()->status()['migration'] ?? null;
    $inRollbackPeriod = is_array($run) && !empty($run['rollback_until']) && strtotime((string) $run['rollback_until'] . ' UTC') > time();
    $args = ['--purge-old', '--yes', '--actor=' . (string) $session_name];
    if ($inRollbackPeriod) {
        $args[] = '--force';
    }
    $launch = rivetRmmDataStoreLaunchMigrate($args);
    logAction('RMM', 'Settings Changed', "$session_name purged the inactive RMM data store" . ($inRollbackPeriod ? ' (forced, still inside the rollback period)' : '') . '.');
    rivetRmmScaleMsg('datastore', $launch['ok'] ? 'success' : 'error', $launch['ok'] ? 'Purge started in the background.' : ($launch['error'] ?? 'Could not purge.'));
    ea_scale_back('datastore');
}

if (isset($_POST['migrate_datastore_status'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $okToken = is_string($_POST['csrf_token'] ?? null) && hash_equals($_POST['csrf_token'], (string) $_SESSION['csrf_token']);
    $denied = $okToken ? $rmm->authorizer()->check((int) $session_user_id, RmmAbility::ADMIN, 0, false) : 'Not allowed.';
    if ($denied !== null) {
        http_response_code($okToken ? 403 : 400);
        echo json_encode(['ok' => false, 'message' => $denied]);
        exit;
    }
    echo json_encode(['ok' => true, 'status' => $rmm->dataStoreSwitch()->status(), 'log' => rivetRmmDataStoreTailLog(rivetRmmDataStoreCurrentLog())]);
    exit;
}

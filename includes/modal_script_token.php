<?php

declare(strict_types=1);

/**
 * IT-WEB-1: stamps every <script> in a pop-up's JSON {"content": "..."} response with the per-response token
 * (see includes/modal_header.php and js/ajax_modal.js). Any data-modal-script attribute already in the content is removed first,
 * so markup cannot bring its own. Output that is not a modal JSON document is returned untouched.
 *
 * IT-DS-58: the token only proves the response came from a modal endpoint, not that a given <script> came from the template: if a
 * template echoes a stored value raw, an injected <script> would be stamped as well. The real control is that every sink is
 * escaped (tests/modal_raw_echo_ds58.php fails on a regression). As defence in depth the stamper additionally refuses to stamp an
 * inline script whose body contains a network / navigation / code-evaluation primitive (fetch, XMLHttpRequest, $.ajax, sendBeacon,
 * document.cookie, eval, new Function, import(), window.open, location assignment, WebSocket, setTimeout/setInterval with a string),
 * unless the modal is on the short allow-list of templates that legitimately make such calls. An unstamped script is deleted by
 * js/ajax_modal.js and never runs. This is a deny-list heuristic (a determined attacker can avoid the listed names), so it is a
 * second line, not a substitute for escaping.
 */
function rivet_modal_script_markers(): string
{
    return '/\bfetch\s*\(|XMLHttpRequest|\$\s*\.\s*(?:ajax|post|get|getJSON|getScript)\s*\(|\bjQuery\s*\.\s*(?:ajax|post|get|getJSON|getScript)\s*\(|sendBeacon|document\s*\.\s*cookie|\beval\s*\(|new\s+Function\b|(?-i:\bFunction\s*\()|\bimport\s*\(|window\s*\.\s*open\s*\(|\blocation\s*(?:\.\s*(?:href|assign|replace)\s*)?=(?!=)|\blocation\s*\.\s*(?:assign|replace)\s*\(|\bWebSocket\b|\bset(?:Timeout|Interval)\s*\(\s*[\'"`]|\bdocument\s*\.\s*write/i';
}

/** Modal endpoints (script basename) whose own inline scripts legitimately call the network. */
function rivet_modal_script_allowlist(): array
{
    return [
        'asset_details.php',
        'client_add.php',
        'contact_add.php',
        'contact_edit.php',
        'document_template_add.php',
        'domain_add.php',
        'mailbox_check_access.php',
        'outtake_sign.php',
        'portal_user_add.php',
        'portal_user_edit.php',
        'ticket_add_v2.php',
        'ticket_summary.php',
        'ticket_task_approver_add.php',
        'user_add.php',
        'user_edit.php',
    ];
}

function rivet_modal_stamp_scripts(string $out, string $token, string $scriptName = ''): string
{
    $data = json_decode($out, true);
    if (!is_array($data) || !isset($data['content']) || !is_string($data['content'])) {
        return $out;
    }
    if ($scriptName === '') {
        $scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    }
    $allowMarkers = in_array(basename($scriptName), rivet_modal_script_allowlist(), true);
    $markers = rivet_modal_script_markers();

    // Match the opening tag plus the body up to the closing tag (or the end of the content for an unterminated script).
    $data['content'] = preg_replace_callback('/<script\b([^>]*)>(.*?)(?=<\/script\b|\z)/is', static function (array $m) use ($token, $allowMarkers, $markers): string {
        $attrs = preg_replace('/\sdata-modal-script\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]*)/i', '', $m[1]);
        $attrs = $attrs ?? '';
        if (!$allowMarkers && trim($m[2]) !== '' && preg_match($markers, $m[2]) === 1) {
            return '<script' . $attrs . '>' . $m[2];   // left unstamped: the loader removes it
        }
        return '<script data-modal-script="' . $token . '"' . $attrs . '>' . $m[2];
    }, $data['content']) ?? $data['content'];
    $json = json_encode($data);
    return $json === false ? $out : $json;
}

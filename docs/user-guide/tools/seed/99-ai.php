<?php
/*
 * Demo data for the "AI and Remote MCP" guide page: one cached ticket summary, so the Summarize pop-up opens
 * without calling an AI provider. The text is written by hand for the guide ("Example data, not a live
 * connection"); the app shows a cached summary when it is not stale and was made after the latest reply.
 * Depends on 30-service-desk.sql (ticket "Label printer prints blank labels"). Idempotent.
 *
 *   RIVETIT_APP_DIR=/tmp/rivetit-user-guide-demo php docs/user-guide/tools/seed/99-ai.php
 */
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
chdir($app . '/scripts');
require_once $app . '/config.php';
require_once $app . '/functions.php';
mysqli_report(MYSQLI_REPORT_OFF);
function q(string $sql) { global $mysqli; $r = mysqli_query($mysqli, $sql); if ($r === false) { fwrite(STDERR, mysqli_error($mysqli) . "\n"); exit(1); } return $r; }

$row = mysqli_fetch_row(q("SELECT ticket_id FROM tickets WHERE ticket_subject = 'Label printer prints blank labels' LIMIT 1"));
if (!$row) { echo "99-ai: ticket not found, nothing seeded\n"; exit(0); }
$tid = (int) $row[0];
$last = (int) (mysqli_fetch_row(q("SELECT COALESCE(MAX(ticket_reply_id),0) FROM ticket_replies WHERE ticket_reply_ticket_id = $tid AND ticket_reply_archived_at IS NULL"))[0]);
$html = '<p><em>Example summary written for this guide, not produced by an AI model.</em></p>'
    . '<p><strong>Main issue:</strong> The label printer on the Production line prints blank labels.</p>'
    . '<p><strong>Actions taken:</strong> The technician checked the media setting and cleaned the print head.</p>'
    . '<p><strong>Next steps:</strong> Ongoing. Confirm with the line lead that labels print correctly after the next shift.</p>';
$h = mysqli_real_escape_string($mysqli, $html);
q("DELETE FROM ticket_ai_summaries WHERE ticket_id = $tid");
q("INSERT INTO ticket_ai_summaries (ticket_id, summary_html, based_on_reply_id, model_used, tokens, stale) VALUES ($tid, '$h', $last, 'llama3.1:8b-instruct', 412, 0)");
echo "99-ai: summary for ticket #$tid\n";

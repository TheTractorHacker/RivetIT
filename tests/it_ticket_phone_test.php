<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* A ticket on a phone: a quick line with the contact and asset, the composer folded behind one button (opened by a waiting draft), and
 * the draft autosave stops when the reply is sent. No database. */

chdir(dirname(__DIR__));
$src = file_get_contents('agent/ticket.php');
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$check(str_contains($src, 'class="tk-quickline d-md-none') && str_contains($src, 'href="#ticket-side"') && str_contains($src, 'id="ticket-side"') && str_contains($src, 'id="ticket-asset"'), 'the quick line links to what is further down');
$button = strpos($src, 'id="ticketReplyToggle"');
$form = strpos($src, 'id="ticketReplyForm">');
$check($button !== false && $button < $form && str_contains(file_get_contents('css/itflow_ticket.css'), '#ticketReplyForm.tk-collapsed { display: none; }'), 'one button, before the composer, folds it');
$check(str_contains($src, "addEventListener('draft-waiting'") && str_contains(file_get_contents('js/ticket_draft.js'), "new CustomEvent('draft-waiting')"), 'a waiting draft opens the composer');
$draft = file_get_contents('js/ticket_draft.js');
$check(str_contains($draft, 'if (sending || !ed') && preg_match("/if \\(e\\.target !== form\\) \\{[^\n]*\n\\s+save\\(\\);/", $draft) === 1, 'sending stops the autosave; another form saves the reply first');
$check(str_contains($draft, "return type === '1' || type === '2' ? type : '0';"), 'an unknown reply type is Internal');
$check(str_contains(file_get_contents('agent/post/ticket.php'), '$_SESSION[\'ticket_reply_saved\']') && str_contains($src, 'data-saved=') && str_contains($src, 'ticket-reply-unsent-banner'), 'a submitted reply is kept until the server says it was stored');
$check(str_contains($draft, "'ticket_draft_u' + user + '_' + id") && str_contains($src, 'data-user="<?= (int) $session_user_id ?>"'), 'draft keys carry the person');
$check(str_contains($draft, "'ticket_carry_u' + user + '_' + id") && str_contains($draft, "e.target.method === 'post'"), 'the reply is carried across the page\'s own forms, per person');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);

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
$check(str_contains($src, "localStorage.getItem('ticket_draft_<?= \$ticket_id ?>')"), 'a waiting draft opens the composer');
$check(str_contains($src, "if (this.id === 'ticketReplyForm') clearInterval(autosave);"), 'sending the reply stops the autosave');

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);

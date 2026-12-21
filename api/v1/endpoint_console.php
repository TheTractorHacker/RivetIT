<?php
// POST /api/v1/endpoint_console/redeem   {"code":"...","client":{"app","version","platform"}}   -> the MeshCentral login for the Rivet Console
// POST /api/v1/endpoint_console/events   (Authorization: Bearer <report token>)                  -> session start / end reports from the console
// PUBLIC routes of the optional Rivet Console (RivetCore 1.0.0-rc.82): no session, no CSRF token, no CORS, JSON only, POST only, Cache-Control: no-store.
// Dispatched from index.php above the Bearer parsing and above its pre-auth body read: THE REQUEST BODY IS A CREDENTIAL (a login code or a report token), so
// nothing in this stack may read or log it. Handled by RivetCore\Rmm\Http\ConsoleApi; see includes/console_connect.php and docs/CONSOLE_CONNECT.md.
defined('FROM_API') || require __DIR__ . '/includes/direct_call.php';
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/includes/console_connect.php';

rivetConsoleDispatch(array_slice($segments, 1, 1));

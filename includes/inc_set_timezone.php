<?php

$result = mysqli_query($mysqli, "SELECT config_timezone FROM settings WHERE company_id = 1");
$row = mysqli_fetch_assoc($result);
$session_timezone = (string) ($row['config_timezone'] ?? '');

// IT-DS-36: a stored value that is not a real identifier (typed into the database, restored from a bad backup, an older install) must never
// crash every page, login and cron job: fall back to UTC and say so in the log.
try {
    $session_datetime = new DateTime('now', new DateTimeZone($session_timezone));
} catch (Throwable $e) {
    error_log('RivetIT: settings.config_timezone ' . json_encode($session_timezone) . ' is not a valid time zone; using UTC. Fix it in Admin > Settings > Localization.');
    $session_timezone = 'UTC';
    $session_datetime = new DateTime('now', new DateTimeZone('UTC'));
}
$_SESSION['session_timezone'] = $session_timezone;
date_default_timezone_set($session_timezone);

// UTC offset, stored in the session
$_SESSION['session_utc_offset'] = $session_datetime->format('P');


// Set MySQL session time zone
mysqli_query($mysqli, "SET time_zone = '{$_SESSION['session_utc_offset']}'");

require_once __DIR__ . "/rivet_time.php";   // rivetFormatTime(): stored timestamps in the company zone

<?php
/* Moved to Administration (admin/config_drift.php); the old address stays as a redirect. */
$q = (string) ($_SERVER['QUERY_STRING'] ?? '');
header('Location: /admin/config_drift.php' . ($q !== '' ? '?' . $q : ''), true, 301);
exit;

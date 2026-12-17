<?php
/* Moved to Administration (admin/config_deployments.php); the old address stays as a redirect. */
$q = (string) ($_SERVER['QUERY_STRING'] ?? '');
header('Location: /admin/config_deployments.php' . ($q !== '' ? '?' . $q : ''), true, 301);
exit;

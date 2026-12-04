<?php
defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

$name = sanitizeInput($_POST['name']);
$primary_interface = sanitizeInput($_POST['primary_interface'] ?? 0);
$description = sanitizeInput($_POST['description']);
$type = sanitizeInput($_POST['type']);
$mac = sanitizeInput($_POST['mac']);
$ip = sanitizeInput($_POST['ip']);
if (($_POST['dhcp'] ?? 0) == 1){
    $ip = 'DHCP';
}
$nat_ip = sanitizeInput($_POST['nat_ip']);
$ipv6 = sanitizeInput($_POST['ipv6']);
$subnet = sanitizeInput($_POST['subnet'] ?? '');
$gateway = sanitizeInput($_POST['gateway'] ?? '');
$dns = sanitizeInput($_POST['dns'] ?? '');
if ($l3_err = validateAssetInterfaceL3($subnet, $gateway, $dns)) {
    flash_alert($l3_err, 'error');
    redirect();
}
// "interface_subnet = '...', ..." for the INSERT/UPDATE, empty until the DB has the columns
$l3_sql = assetInterfaceHasL3Columns() ? "interface_subnet = '$subnet', interface_gateway = '$gateway', interface_dns = '$dns'," : '';
$network = intval($_POST['network']);
$notes = sanitizeInput($_POST['notes']);
$connected_to = intval($_POST['connected_to']);

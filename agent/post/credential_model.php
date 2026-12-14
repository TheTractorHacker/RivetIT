<?php
// Model of reusable variables for client credentials - not to be confused with the RivetIT login process
defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

// IT-DS-9: a locked vault cannot encrypt (it used to fall back to an all-zero key) and an edit would blank the stored username/OTP.
vaultRequireUnlockedOrRefuse();

$type = in_array($_POST['type'] ?? '', ['Login', 'API Key'], true) ? $_POST['type'] : 'Login';
$name = sanitizeInput($_POST['name']);
$description = sanitizeInput($_POST['description']);
$uri = sanitizeInput($_POST['uri']);
$uri_2 = sanitizeInput($_POST['uri_2']);
$username = encryptCredentialEntry(trim($_POST['username']));
$password = encryptCredentialEntry(trim($_POST['password']));
$otp_secret_raw = trim($_POST['otp_secret'] ?? '');
$otp_secret = !empty($otp_secret_raw) ? encryptOtpSecret($otp_secret_raw) : '';
$note = sanitizeInput($_POST['note']);
$favorite = intval($_POST['favorite'] ?? 0);
$contact_id = intval($_POST['contact'] ?? 0);
$asset_id = intval($_POST['asset'] ?? 0);
$rotation_due_at = sanitizeInput($_POST['rotation_due_at'] ?? '');
if (empty($rotation_due_at)) {
    $rotation_due_at = "NULL";
} else {
    $rotation_due_at = "'" . $rotation_due_at . "'";
}

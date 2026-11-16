<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-94: contract document extension is derived from the detected type. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/upload_extension.php';
dsF_ok(contractDocumentExtension('text/plain') === 'txt' && contractDocumentExtension('application/pdf') === 'pdf' && contractDocumentExtension('image/jpeg') === 'jpg', 'allowed types map to fixed extensions');
dsF_ok(contractDocumentExtension('text/html') === null && contractDocumentExtension('application/x-httpd-php') === null && contractDocumentExtension('') === null, 'other types refused');
$c = (string) file_get_contents($root . '/agent/post/contract.php');
dsF_ok(!str_contains($c, "pathinfo(\$file['name'], PATHINFO_EXTENSION)") && str_contains($c, '. \'.\' . $ext;'), 'the client-supplied extension is no longer used (a .php/.phtml name with text/plain content is stored as .txt)');
dsF_done();

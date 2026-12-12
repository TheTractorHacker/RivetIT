<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-53: generated "readable" passwords use a CSPRNG and carry real entropy. No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$src = dsF_function_source($root . '/functions.php', 'generateReadablePassword');
dsF_ok(!preg_match('/\b(array_rand|shuffle|rand|mt_rand)\s*\(/', $src), 'no Mersenne-Twister helpers inside generateReadablePassword');
eval($src);
$seen = []; $short = 0;
for ($i = 0; $i < 20000; $i++) { $p = generateReadablePassword(1); $seen[$p] = true; if (strlen($p) < 24) { $short++; } }
dsF_ok(count($seen) === 20000, '20000 samples, all distinct (the old space was ~2e8: birthday collisions expected at this size only with the old tail-less form)');
dsF_ok($short === 0, 'every password is at least 24 characters');
$p = generateReadablePassword(3);
dsF_ok(preg_match('/^[A-Za-z@3!0$+8]+\d{3}[a-zA-Z2-9]{8}$/', $p) === 1, 'shape: words, security-level digits, 8 random characters');
dsF_ok(generateReadablePassword(99) !== '' && generateReadablePassword(0) !== '', 'out-of-range security levels still work');
dsF_done();

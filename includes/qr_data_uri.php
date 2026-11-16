<?php

declare(strict_types=1);

/*
 * IT-DS-103: the MFA enrolment QR code used to be an <img src="plugins/barcode/barcode.php?...&d=otpauth://...secret=SEED">, so the TOTP
 * seed travelled in a GET query string and landed in the web-server access log. qrPngDataUri() renders the QR code in-process and
 * returns a data: URI, so the seed never appears in a URL.
 */

function qrPngDataUri(string $data): string
{
    if (!function_exists('imagepng')) {
        return '';
    }
    require_once __DIR__ . '/../plugins/barcode/barcode.php';
    $generator = new barcode_generator();
    $image = $generator->render_image('qr', $data, []);
    ob_start();
    imagepng($image);
    $png = (string) ob_get_clean();
    imagedestroy($image);

    return 'data:image/png;base64,' . base64_encode($png);
}

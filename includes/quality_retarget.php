<?php

declare(strict_types=1);

use ITFlow\Quality\QmsUrl;

/*
 * IT-DS-35: a stored write-only secret must not follow a changed address. True when the QMS address or the token address now points
 * somewhere other than where the stored secret was entered for (a different origin, or an address that was empty before).
 */
if (!function_exists('qualityConnectionRetargeted')) {
    function qualityConnectionRetargeted(string $oldUrl, string $oldTokenUrl, string $newUrl, string $newTokenUrl): bool
    {
        $moved = static function (string $old, string $new): bool {
            if ($new === '' || $new === $old) {
                return false;   // unchanged, or cleared (nothing can be sent anywhere)
            }
            return $old === '' || !QmsUrl::sameOrigin($old, $new);
        };
        // The token address is already required to be same-origin with the QMS address (admin/post/quality.php), so the QMS address
        // is what decides; a token address on another origin is still caught here in case that check is ever relaxed.
        $tokenOffOrigin = $newTokenUrl !== '' && $newUrl !== '' && !QmsUrl::sameOrigin($newUrl, $newTokenUrl);
        return $moved($oldUrl, $newUrl) || $tokenOffOrigin;
    }
}

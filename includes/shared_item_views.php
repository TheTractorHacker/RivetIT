<?php

declare(strict_types=1);

/*
 * IT-DS-134: guest/guest_view_item.php read item_views, compared it to item_view_limit and later wrote back item_views + 1 computed in PHP,
 * so parallel requests all passed the check and a "view once" link could be opened many times (lost updates hid it from the counter).
 * sharedItemClaimView() takes one view atomically (the same statement guest_download_file.php uses) BEFORE anything is rendered.
 */

/** True when this request got a view (limit 0 = unlimited); false when the item is inactive, expired or at its limit. */
function sharedItemClaimView(mysqli $mysqli, int $itemId): bool
{
    mysqli_query(
        $mysqli,
        "UPDATE shared_items SET item_views = item_views + 1
         WHERE item_id = $itemId AND item_active = 1 AND (item_expire_at IS NULL OR item_expire_at > NOW())
           AND (item_view_limit = 0 OR item_views < item_view_limit)"
    );
    return mysqli_affected_rows($mysqli) === 1;
}

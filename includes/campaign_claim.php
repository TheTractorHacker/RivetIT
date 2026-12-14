<?php
declare(strict_types=1);

/* IT-DS-91: send_campaign read the status, queued mail, and only then wrote 'sent'; two concurrent sends both passed the check. */

if (!function_exists('campaignClaimForSending')) {
    /** Atomically move a campaign to 'sending'. True for exactly one caller; false when it is already sending or sent. */
    function campaignClaimForSending(\mysqli $mysqli, int $campaignId): bool
    {
        $stmt = mysqli_prepare($mysqli, "UPDATE crm_campaigns SET campaign_status = 'sending' WHERE campaign_id = ? AND (campaign_status IS NULL OR campaign_status NOT IN ('sending', 'sent'))");
        mysqli_stmt_bind_param($stmt, 'i', $campaignId);
        mysqli_stmt_execute($stmt);
        $claimed = mysqli_stmt_affected_rows($stmt) === 1;
        mysqli_stmt_close($stmt);

        return $claimed;
    }
}

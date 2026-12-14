<?php
declare(strict_types=1);

/**
 * True when a Redis ticket event may be shown to a portal customer.
 *
 * IT-DS-127 / review IR34: this is an ALLOWLIST. The portal ticket view shows only 'Public' and 'Client' replies, so a
 * 'reply' event is forwarded only for those reply types (plus the API's 'reply' alias for a public agent reply). Labor,
 * System, Internal, Private, Note, an empty or unknown reply type and any unknown event type are all dropped. 'status'
 * and 'chat' events are visible to the customer on the portal and are forwarded.
 */
function portalSseEventIsVisible(string $payload): bool
{
    $event = json_decode($payload, true);
    if (!is_array($event)) {
        return false;
    }

    $type = strtolower((string) ($event['type'] ?? ''));

    if ($type === 'status' || $type === 'chat') {
        return true;
    }

    if ($type === 'reply') {
        return in_array(strtolower((string) ($event['reply_type'] ?? '')), ['public', 'client', 'reply'], true);
    }

    return false;
}

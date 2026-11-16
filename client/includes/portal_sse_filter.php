<?php
declare(strict_types=1);

/** True when a Redis ticket event is safe to show a portal customer: readable, and not about an internal note. */
function portalSseEventIsVisible(string $payload): bool
{
    $event = json_decode($payload, true);
    if (!is_array($event)) {
        return false;
    }

    return !in_array(strtolower((string) ($event['reply_type'] ?? '')), ['internal', 'private', 'note'], true);
}

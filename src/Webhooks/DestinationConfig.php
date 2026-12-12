<?php

namespace ITFlow\Webhooks;

use RivetCore\Webhooks\Authentication;
use RivetCore\Webhooks\Destination;
use RivetCore\Webhooks\Destinations;
use RivetCore\Webhooks\EventCatalog;
use RivetCore\Webhooks\PayloadTemplate;
use RivetCore\Webhooks\WebhookSubscription;

/**
 * Everything the edition adds on top of RivetCore's webhook destination presets (Destinations): turning a `webhooks` row
 * into the delivery options Core's dispatcher understands, matching stored event patterns, and validating the add/edit form.
 *
 * Pure of HTTP and sessions. Encryption goes through encryptSetting()/decryptSetting() (functions.php), exactly like the
 * webhook URL and secret before it. A row whose webhook_destination is '' is a legacy row: it gets no options at all, so the
 * dispatcher keeps its original plain signed JSON envelope (and Slack/Teams rows keep using ChatDelivery).
 */
final class DestinationConfig
{
    /** Presets whose URL is not a secret (shown and editable); every other preset's URL is stored encrypted and never echoed. */
    public const PLAIN_URL = ['generic-json', 'generic-form', 'custom-template'];

    public const MAX_EVENTS_LENGTH = 4000;

    public static function destination(array $row): ?Destination
    {
        $id = (string) ($row['webhook_destination'] ?? '');

        return $id === '' ? null : Destinations::get($id);
    }

    /** The preset a row is shown as: its own, or the one a legacy row is equivalent to. */
    public static function effectiveDestinationId(array $row): string
    {
        $id = (string) ($row['webhook_destination'] ?? '');
        if ($id !== '' && Destinations::has($id)) {
            return $id;
        }

        return match (ChatFormatter::normalizeType($row['webhook_type'] ?? '')) {
            ChatFormatter::TYPE_SLACK => 'slack',
            ChatFormatter::TYPE_TEAMS => 'teams',
            default => 'generic-json',
        };
    }

    public static function urlIsSecret(string $destinationId): bool
    {
        return !in_array($destinationId, self::PLAIN_URL, true);
    }

    /** Methods an admin may choose for a preset: a PUT-only preset is PUT, the custom template may be either, the rest POST. */
    public static function allowedMethods(Destination $d): array
    {
        if ($d->method === 'PUT') {
            return ['PUT'];
        }

        return $d->id === 'custom-template' ? ['POST', 'PUT'] : ['POST'];
    }

    // ----- events ----------------------------------------------------------------------------------------------

    /** Does a stored comma list (ids and/or patterns such as "ticket.*" or "*") include this event? */
    public static function eventMatches(string $stored, string $event): bool
    {
        foreach (explode(',', $stored) as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            if ($p === $event) {
                return true;
            }
            if (str_contains($p, '*') && preg_match('/^[a-z0-9_.*-]{1,150}$/', $p) === 1) {
                if (in_array($event, EventCatalog::matchPattern($p), true)) {
                    return true;
                }
                // Same rule as EventCatalog::matchPattern, applied to events the catalog does not list (other audit events).
                if (preg_match('/^' . str_replace('\*', '.*', preg_quote($p, '/')) . '$/', $event) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    // ----- stored configuration --------------------------------------------------------------------------------

    /** @return array<string,mixed> decrypted {mode, token, username, password, header_name, header_value} */
    public static function authConfig(array $row): array
    {
        $cfg = [];
        $enc = (string) ($row['webhook_auth_enc'] ?? '');
        if ($enc !== '') {
            $dec = json_decode(decryptSetting($enc), true);
            $cfg = is_array($dec) ? $dec : [];
        }
        $cfg['mode'] = (string) ($row['webhook_auth_mode'] ?? 'none') ?: 'none';

        return $cfg;
    }

    /** @return array<string,mixed> */
    public static function extra(array $row): array
    {
        $x = json_decode((string) ($row['webhook_extra'] ?? ''), true);

        return is_array($x) ? $x : [];
    }

    /**
     * Delivery options for RivetCore\Webhooks\WebhookDispatcher (format, method, extraHeaders, format_options, template...).
     * Empty for a legacy row. $event/$data (when known) add the "open this ticket" link.
     *
     * @return array<string,mixed>
     */
    public static function options(array $row, ?string $event = null, array $data = [], bool $test = false): array
    {
        $d = self::destination($row);
        // RivetCore 1.0.0-rc.53 (requireHttps): the destination's own, explicit opt-in to be reached over plain http://. Only ever read from this row's stored
        // extra, so a per-job option cannot set it. It does not count as a format option for a legacy row.
        $allowHttp = (self::extra($row)['allow_http'] ?? false) === true;
        if ($d === null) {
            return $allowHttp ? ['allow_http' => true] : [];
        }
        $format = (string) ($row['webhook_format'] ?? '') ?: $d->format;
        $method = strtoupper((string) ($row['webhook_method'] ?? '')) ?: $d->method;
        $extra = self::extra($row);

        $headers = $d->headers;
        try {
            $headers = array_merge($headers, Authentication::headers(self::authConfig($row)));
        } catch (\Throwable) {
            // Validated on save; if it is somehow broken now the dispatcher refuses this header and the attempt fails visibly.
            $headers['Invalid Header'] = "bad\r\nauth";
        }

        $fo = $d->formatOptions;
        foreach ($d->extraFields as $f) {
            if ($f->target === 'option' && $f->option !== '' && isset($extra[$f->name]) && $extra[$f->name] !== '') {
                $fo[$f->option] = $extra[$f->name];
            }
        }
        $fo['app_name'] = defined('APP_NAME') ? (string) APP_NAME : 'RivetIT';
        if ($data !== []) {
            $link = ChatDelivery::formatterOptions($data)['ticket_url'] ?? null;
            if ($link !== null) {
                $fo['link_url'] = $link;
            }
        }
        if ($test) {
            $fo['test'] = true;
        }

        $opts = ['format' => $format, 'method' => $method, 'extraHeaders' => $headers, 'format_options' => $fo];
        if ($allowHttp) {
            $opts['allow_http'] = true;
        }
        if ($format === 'template') {
            $opts['template'] = (string) ($row['webhook_template'] ?? '') !== '' ? (string) $row['webhook_template'] : (string) ($d->formatOptions['template'] ?? '');
            $opts['template_encoding'] = (string) ($extra['template_encoding'] ?? ($d->formatOptions['template_encoding'] ?? 'json'));
        }

        return $opts;
    }

    /** The subscription Core delivers to for this row (secret and URL decrypted). */
    public static function subscription(array $row): WebhookSubscription
    {
        return new WebhookSubscription((int) ($row['webhook_id'] ?? 0), decryptSetting((string) ($row['webhook_url'] ?? '')), decryptSetting((string) ($row['webhook_secret'] ?? '')), self::options($row));
    }

    // ----- URL helpers (shared by the save and the live URL check) --------------------------------------------------

    /** The URL a form describes: an empty URL with url-target fields becomes the preset's own address, and {name} parts are filled from those fields. */
    public static function resolveUrl(Destination $d, string $url, array $urlValues): string
    {
        if ($url === '' && $urlValues && $d->urlHint !== '') {
            $url = $d->urlHint;
        }
        foreach ($d->extraFields as $f) {
            if ($f->target === 'url' && isset($urlValues[$f->name])) {
                $url = str_replace('{' . $f->name . '}', str_replace('%3A', ':', rawurlencode($urlValues[$f->name])), $url);
            }
        }

        return $url;
    }

    private static function urlMaxLength(Destination $d): int
    {
        $type = $d->id === 'slack' ? ChatFormatter::TYPE_SLACK : ($d->id === 'teams' ? ChatFormatter::TYPE_TEAMS : ChatFormatter::TYPE_GENERIC);

        return (ChatFormatter::isChatType($type) || self::urlIsSecret($d->id)) ? ChatDelivery::MAX_URL_LENGTH : 2048;
    }

    /**
     * Why a resolved URL cannot be saved for this preset, or null when it can. The one rule set behind both Save and the live check.
     *
     * @param callable(string):bool $urlSafe the shared URL policy
     */
    public static function urlProblem(Destination $d, string $url, bool $legacyPost, callable $urlSafe): ?string
    {
        $isChat = $d->id === 'slack' || $d->id === 'teams';
        if ($url === '') {
            return 'The endpoint URL is required.';
        }
        if (preg_match('/\{([a-z_]+)\}/', str_replace('{txn}', '', $url), $m)) {
            $label = $m[1];
            foreach ($d->extraFields as $f) {
                if ($f->name === $m[1]) {
                    $label = $f->label;
                }
            }

            return 'Fill in "' . $label . '": the URL still contains {' . $m[1] . '}.';
        }
        if (strlen($url) > self::urlMaxLength($d)) {
            return 'The URL is too long (' . self::urlMaxLength($d) . ' characters at most).';
        }
        if (!$legacyPost && !$d->urlMatches($url)) {
            return 'That URL does not look like a valid ' . $d->name . ' URL. Expected something like ' . $d->urlHint . '.';
        }
        if ($isChat) {
            $vet = ChatDelivery::vetUrl($url);

            return $vet['ok'] ? null : $d->name . ' URL rejected: ' . $vet['error'];
        }
        if (!$urlSafe(str_replace('{txn}', 'x', $url))) {
            return 'Endpoint URL rejected (' . (function_exists('rivetWebhookRuleText') ? rivetWebhookRuleText() : 'public addresses only') . '). Loopback, link-local and cloud-metadata addresses are never allowed.';
        }

        return null;
    }

    /**
     * The live URL check behind the Add / Edit page: runs the same rules as Save (urlProblem) and names the reason in plain words.
     * Makes no request to the address (it only looks the host name up, exactly like Save).
     *
     * @param array<string,mixed> $post the form fields (webhook_destination, webhook_url, extra[...])
     * @param callable(string):bool $urlSafe
     * @return array{state:string,ok:bool,message:string,host:string,ips:list<string>}
     *         state: empty | keep | incomplete | pattern | invalid | private | blocked | ok
     */
    public static function checkUrl(array $post, ?array $existing, callable $urlSafe): array
    {
        $res = static fn (string $state, string $msg, string $host = '', array $ips = []): array => ['state' => $state, 'ok' => in_array($state, ['ok', 'keep'], true), 'message' => $msg, 'host' => $host, 'ips' => $ips];
        $d = Destinations::get(is_scalar($post['webhook_destination'] ?? null) ? trim((string) $post['webhook_destination']) : '');
        if ($d === null) {
            return $res('invalid', 'Choose a platform first.');
        }
        $url = filter_var(is_scalar($post['webhook_url'] ?? null) ? trim((string) $post['webhook_url']) : '', FILTER_SANITIZE_URL);
        $url = is_string($url) ? $url : '';
        $extraIn = is_array($post['extra'] ?? null) ? $post['extra'] : [];
        $urlValues = [];
        foreach ($d->extraFields as $f) {
            $v = is_scalar($extraIn[$f->name] ?? null) ? trim((string) $extraIn[$f->name]) : '';
            if ($f->target === 'url' && $v !== '' && strlen($v) <= 200 && !preg_match('/[\x00-\x1F\x7F]/', $v)) {
                $urlValues[$f->name] = $v;
            }
        }
        $same = $existing !== null && self::effectiveDestinationId($existing) === $d->id;
        if ($url === '' && !$urlValues) {
            return $same && (string) ($existing['webhook_url'] ?? '') !== ''
                ? $res('keep', 'The saved address stays as it is. Type a new one only to replace it.')
                : $res('empty', 'Paste the ' . $d->name . ' address here.');
        }
        $url = self::resolveUrl($d, $url, $urlValues);
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');
        $problem = self::urlProblem($d, $url, false, $urlSafe);
        if ($problem === null) {
            return $res('ok', 'Looks good' . ($host !== '' ? ': ' . $host : '') . '.', $host);
        }
        if (str_starts_with($problem, 'Fill in') || str_starts_with($problem, 'The URL is too long')) {
            return $res(str_starts_with($problem, 'Fill in') ? 'incomplete' : 'invalid', $problem, $host);
        }
        if (str_starts_with($problem, 'That URL does not look like')) {
            return $res('pattern', 'Expected ' . $d->urlHint, $host);
        }
        if (preg_match('#^https?://#i', $url) !== 1 || $host === '') {
            return $res('invalid', 'Enter the full address, starting with ' . ($d->id === 'slack' || $d->id === 'teams' ? 'https://' : 'http:// or https://') . '.', $host);
        }
        // Rejected on its address: tell a private LAN address (fixable under Internal network access) from one that can never be allowed.
        $loose = (new \RivetCore\Webhooks\UrlPolicy(true))->vet(str_replace('{txn}', 'x', $url));
        if ($loose === null) {
            return $res('invalid', ($d->id === 'slack' || $d->id === 'teams') && str_contains($problem, 'https') ? 'This address must start with https://.' : 'We could not look that address up. Check the spelling of the host name.', $host);
        }
        $ips = $loose['ips'];
        foreach ($ips as $ip) {
            $bin = @inet_pton($ip);
            if ($bin === false) {
                continue;
            }
            if (strlen($bin) === 4 ? (ord($bin[0]) === 127 || ord($bin[0]) === 0 || ord($bin[0]) >= 224 || ($bin[0] === "\xA9" && $bin[1] === "\xFE")) : ($ip === '::1' || $ip === '::' || stripos($ip, 'fe8') === 0 || stripos($ip, 'fe9') === 0 || stripos($ip, 'fea') === 0 || stripos($ip, 'feb') === 0)) {
                return $res('blocked', 'Loopback, link-local and cloud-metadata addresses can never be used for a webhook (' . $ip . ').', $host, $ips);
            }
        }
        if (!\RivetCore\Webhooks\UrlPolicy::isPublicIp($ips[0])) {
            return $res('private', 'This is a private address (' . implode(', ', array_slice($ips, 0, 2)) . '). Add its network under Internal network access to allow it.', $host, $ips);
        }

        return $res('invalid', $problem, $host, $ips);
    }

    // ----- event presets (quick chips on the Events step) -----------------------------------------------------------

    /**
     * Quick selections for the Events step. Values are stored exactly as listed (ids and "family.*" patterns); each one passes the same
     * validation as a hand-picked event. "recommended" is the one-click suggestion for the chosen platform (null when there is none).
     *
     * @param callable(string):bool $knownEvent whether an id is an event this install knows
     * @param list<string> $criticalIds ids of the catalog's critical events
     * @return list<array{key:string,label:string,values:list<string>,hint:string,recommended:bool}>
     */
    public static function eventPresets(?Destination $d, array $criticalIds = []): array
    {
        $list = [
            ['key' => 'all', 'label' => 'All events', 'values' => ['*'], 'hint' => 'Everything, including events added later'],
            ['key' => 'tickets', 'label' => 'Tickets', 'values' => ['ticket.*'], 'hint' => 'Created, replied, assigned, status changes, resolved, escalated'],
            ['key' => 'critical', 'label' => 'Critical only', 'values' => $criticalIds ?: ['ticket.sla_breached', 'backup.failed'], 'hint' => 'Only events marked critical, such as an SLA breach or a failed backup'],
            ['key' => 'sla', 'label' => 'SLA problems', 'values' => ['sla.*', 'ticket.sla_warning', 'ticket.sla_breached'], 'hint' => 'SLA warnings and breaches'],
            ['key' => 'security', 'label' => 'Security & sign-in', 'values' => ['auth.*', 'vault.*'], 'hint' => 'Logins, failed sign-ins, MFA failures, vault reveals'],
            ['key' => 'approvals', 'label' => 'Approvals', 'values' => ['approval.*', 'catalog.request_approved', 'catalog.request_rejected'], 'hint' => 'Approval requests and decisions, service catalog requests'],
            ['key' => 'workflows', 'label' => 'Workflows & lifecycle', 'values' => ['workflow.*', 'employee.*', 'contact.hire_date_set', 'people.import_approved'], 'hint' => 'Onboarding, offboarding and workflow runs'],
            ['key' => 'system', 'label' => 'Backups & system', 'values' => ['backup.*', 'redis.*', 'job.*', 'cron.job_refused'], 'hint' => 'Backups, Redis, the job queue and scheduler problems'],
        ];
        $rec = match ($d?->category) {
            'chat' => ['values' => ['ticket.created', 'ticket.escalated', 'ticket.sla_warning', 'ticket.sla_breached'], 'hint' => 'New and escalated tickets plus SLA warnings: what a team channel usually wants'],
            'notify' => ['values' => ['ticket.created', 'ticket.escalated', 'ticket.sla_breached'], 'hint' => 'A short list that is worth a push notification'],
            'automation' => ['values' => ['ticket.*'], 'hint' => 'Every ticket event: a good start for a workflow'],
            'home' => ['values' => ['ticket.created', 'ticket.sla_breached'], 'hint' => 'New tickets and SLA breaches'],
            default => null,
        };
        if ($rec !== null) {
            array_unshift($list, ['key' => 'recommended', 'label' => 'Recommended for ' . $d->name, 'values' => $rec['values'], 'hint' => $rec['hint'], 'recommended' => true]);
        }

        return array_map(static fn (array $p): array => $p + ['recommended' => false], $list);
    }

    // ----- form validation -------------------------------------------------------------------------------------

    /**
     * Validate the add/edit form against the chosen preset. Never trusts the browser: every rule below is enforced here.
     *
     * @param array<string,mixed> $post      $_POST
     * @param array<string,mixed>|null $existing the saved row when editing (blank secrets then mean "keep")
     * @param callable(string):bool $knownEvent whether an id is an event this install knows
     * @param callable(string):bool $urlSafe   the shared URL policy (rivetWebhookUrlPolicy)
     * @return array{errors:list<string>,row:array<string,mixed>,keep_url:bool,destination:?Destination}
     *         row = columns ready for the database (secrets already encrypted)
     */
    public static function validateForm(array $post, ?array $existing, callable $knownEvent, callable $urlSafe): array
    {
        try {
            return self::doValidate($post, $existing, $knownEvent, $urlSafe);
        } catch (\RuntimeException $e) {
            // encryptSetting() refuses to store a secret without $config_settings_enc_key.
            return ['errors' => [$e->getMessage()], 'row' => [], 'keep_url' => false, 'destination' => null];
        }
    }

    /** @return array{errors:list<string>,row:array<string,mixed>,keep_url:bool,destination:?Destination} */
    private static function doValidate(array $post, ?array $existing, callable $knownEvent, callable $urlSafe): array
    {
        $errors = [];
        $str = static fn (string $k): string => is_scalar($post[$k] ?? null) ? trim((string) $post[$k]) : '';

        // No destination posted = an older form or script: map the legacy type onto its equivalent preset.
        $destId = $str('webhook_destination');
        $legacyPost = $destId === '';
        if ($destId === '') {
            $destId = match (ChatFormatter::normalizeType($str('webhook_type'))) {
                ChatFormatter::TYPE_SLACK => 'slack',
                ChatFormatter::TYPE_TEAMS => 'teams',
                default => 'generic-json',
            };
        }
        $d = Destinations::get($destId);
        if ($d === null) {
            return ['errors' => ['Choose a platform from the list.'], 'row' => [], 'keep_url' => false, 'destination' => null];
        }
        $type = match ($d->id) {
            'slack' => ChatFormatter::TYPE_SLACK,
            'teams' => ChatFormatter::TYPE_TEAMS,
            default => ChatFormatter::TYPE_GENERIC,
        };
        $isChat = ChatFormatter::isChatType($type);
        $existing ??= [];
        $editing = $existing !== [];
        $sameDestination = $editing && self::effectiveDestinationId($existing) === $d->id;

        // ---- name
        $name = (string) (function_exists('cleanInput') ? cleanInput($str('webhook_name')) : $str('webhook_name'));
        if ($name === '') {
            $errors[] = 'A name is required.';
        } elseif (mb_strlen($name) > 200) {
            $errors[] = 'The name is too long (200 characters at most).';
        }

        // ---- events
        $events = [];
        $rawEvents = $post['webhook_events'] ?? [];
        foreach (is_array($rawEvents) ? $rawEvents : [] as $ev) {
            $ev = is_scalar($ev) ? trim((string) $ev) : '';
            if ($ev === '') {
                continue;
            }
            if (!preg_match('/^[a-z0-9_.*-]{1,150}$/', $ev)) {
                $errors[] = 'The event "' . self::clip($ev) . '" is not valid.';
                continue;
            }
            if ($ev === '*' || str_contains($ev, '*')) {
                $known = $ev === '*' || EventCatalog::matchPattern($ev) !== [];
                if (!$known) {
                    $errors[] = 'The event pattern "' . $ev . '" matches no known event.';
                    continue;
                }
            } elseif (!$knownEvent($ev)) {
                $errors[] = 'The event "' . $ev . '" is not a known event.';
                continue;
            }
            $events[$ev] = $ev;
        }
        if (!$events) {
            $errors[] = 'Choose at least one event.';
        }
        $eventsCsv = implode(',', $events);
        if (strlen($eventsCsv) > self::MAX_EVENTS_LENGTH) {
            $errors[] = 'Too many events are selected to store; choose whole groups (such as ticket.*) instead of each event.';
        }

        // ---- extra fields (the preset's own inputs: topic, chat id, room ...). url-target ones fill {placeholders} in the URL.
        $extraIn = is_array($post['extra'] ?? null) ? $post['extra'] : [];
        $extraStored = $sameDestination ? self::extra($existing) : [];
        $extra = [];
        $urlValues = [];
        foreach ($d->extraFields as $f) {
            $v = is_scalar($extraIn[$f->name] ?? null) ? trim((string) $extraIn[$f->name]) : '';
            if ($v !== '' && (strlen($v) > 200 || preg_match('/[\x00-\x1F\x7F]/', $v))) {
                $errors[] = $f->label . ' is not valid (200 characters, no line breaks).';
                continue;
            }
            if ($v !== '' && $f->type === 'number' && !preg_match('/^\d{1,6}$/', $v)) {
                $errors[] = $f->label . ' must be a number.';
                continue;
            }
            if ($f->target === 'url') {
                if ($v !== '') {
                    $urlValues[$f->name] = $v;
                }
                continue;
            }
            if ($v === '' && $f->type === 'secret') {
                $v = (string) ($extraStored[$f->name] ?? '');
            }
            if ($v === '' && $f->required) {
                $errors[] = $f->label . ' is required.';
            }
            if ($v !== '') {
                $extra[$f->name] = $v;
            }
        }

        // ---- URL
        $url = filter_var($str('webhook_url'), FILTER_SANITIZE_URL);
        $url = is_string($url) ? $url : '';
        $keepUrl = false;
        if ($url === '' && $sameDestination && (string) ($existing['webhook_url'] ?? '') !== '' && !$urlValues) {
            // A secret URL is never shown, so blank on edit = keep what is saved.
            $keepUrl = true;
        }
        $urlStored = '';
        if (!$keepUrl) {
            $url = self::resolveUrl($d, $url, $urlValues);
            $problem = self::urlProblem($d, $url, $legacyPost, $urlSafe);
            if ($problem !== null) {
                $errors[] = $problem;
            }
            $urlStored = $url;
        }

        // ---- plain http opt-in (RivetCore 1.0.0-rc.53). Delivery refuses http:// unless this destination carries allow_http. The box only counts
        // while the address really is http://; an https:// address never keeps the flag.
        $effectiveUrl = $urlStored;
        if ($keepUrl && $existing !== null) {
            try {
                $effectiveUrl = decryptSetting((string) ($existing['webhook_url'] ?? ''));
            } catch (\Throwable) {
                $effectiveUrl = '';
            }
        }
        if (isset($post['webhook_allow_http']) && $effectiveUrl !== '' && \RivetCore\Webhooks\UrlPolicy::isPlainHttp($effectiveUrl)) {
            $extra['allow_http'] = true;
        }

        // ---- method
        $allowedMethods = self::allowedMethods($d);
        $method = strtoupper($str('webhook_method')) ?: $allowedMethods[0];
        if (!in_array($method, $allowedMethods, true)) {
            $errors[] = $d->name . ' accepts ' . implode(' or ', $allowedMethods) . ' only, not ' . self::clip($method, 10) . '.';
            $method = $allowedMethods[0];
        }

        // ---- outgoing authentication (what the receiver expects from us)
        $mode = strtolower($str('webhook_auth_mode')) ?: ($sameDestination ? (string) ($existing['webhook_auth_mode'] ?? '') : '');
        $mode = $mode !== '' ? $mode : $d->defaultAuth;
        $authStored = $sameDestination ? self::authConfig($existing) : [];
        $authEnc = '';
        if (!in_array($mode, $d->authModes, true)) {
            $errors[] = 'Authentication "' . self::clip($mode, 20) . '" is not available for ' . $d->name . ' (choose ' . implode(', ', $d->authModes) . ').';
        } else {
            $cfg = ['mode' => $mode];
            $map = ['token' => 'auth_token', 'username' => 'auth_username', 'password' => 'auth_password', 'header_name' => 'auth_header_name', 'header_value' => 'auth_header_value'];
            $secretKeys = ['token', 'password', 'header_value'];
            $keep = $mode === ($authStored['mode'] ?? '');
            // IT-DS-35: stored credentials (bearer token, basic password, header value) were entered for the old address; they are never sent to a
            // different host. When the URL moves to another destination they must be typed again.
            if ($keep && $editing && !$keepUrl && (string) ($existing['webhook_url'] ?? '') !== '') {
                require_once dirname(__DIR__, 2) . '/includes/integration_retarget.php';
                try {
                    $oldUrl = decryptSetting((string) $existing['webhook_url']);
                } catch (\Throwable) {
                    $oldUrl = '';
                }
                if ($oldUrl === '' || \integrationRetargeted($oldUrl, $urlStored)) {
                    $keep = false;
                }
            }
            foreach ($map as $key => $field) {
                $v = isset($post[$field]) && is_scalar($post[$field]) ? (string) $post[$field] : '';
                $v = in_array($key, ['username', 'header_name'], true) ? trim($v) : $v;
                if ($v === '' && $keep) {
                    $v = (string) ($authStored[$key] ?? '');
                }
                $cfg[$key] = $v;
            }
            if ($mode === 'header' && $cfg['header_name'] === '' && $d->defaultAuthHeader) {
                $cfg['header_name'] = $d->defaultAuthHeader;
            }
            $problems = Authentication::validate($cfg);
            foreach ($problems as $p) {
                $errors[] = $p;
            }
            if (!$problems) {
                $keepKeys = match ($mode) {
                    'bearer' => ['token'],
                    'basic' => ['username', 'password'],
                    'header' => ['header_name', 'header_value'],
                    default => [],
                };
                $blob = array_intersect_key($cfg, array_flip($keepKeys));
                if ($blob && $keep && $blob == array_intersect_key($authStored, array_flip($keepKeys))) {
                    $authEnc = null;   // unchanged: leave the saved ciphertext alone
                } else {
                    $authEnc = $blob ? self::encrypt((string) json_encode($blob)) : '';
                }
            }
            unset($secretKeys);
        }

        // ---- body template (custom template only)
        $template = '';
        $format = $d->format;
        if ($format === 'template' && $d->id === 'custom-template') {
            $template = (string) ($post['webhook_template'] ?? '');
            $template = str_replace("\r\n", "\n", $template);
            $enc = $str('webhook_template_encoding') ?: 'json';
            if (!in_array($enc, PayloadTemplate::ENCODINGS, true)) {
                $errors[] = 'The template encoding must be one of: ' . implode(', ', PayloadTemplate::ENCODINGS) . '.';
                $enc = 'json';
            }
            foreach (PayloadTemplate::validate($template, $enc) as $e) {
                $errors[] = 'Template: ' . $e;
            }
            $extra['template_encoding'] = $enc;
        }

        // ---- signing secret (HMAC key; for Slack, the app's Signing Secret; for Teams, the shared token that authenticates the interactive-action relay)
        $rawSecret = isset($post['webhook_secret']) && is_scalar($post['webhook_secret']) ? trim((string) $post['webhook_secret']) : '';
        $secretEnc = null;   // null = leave the column alone
        $keepKind = $editing && ChatFormatter::normalizeType($existing['webhook_type'] ?? '') === $type;
        if ($type === ChatFormatter::TYPE_TEAMS && $rawSecret !== '' && strlen($rawSecret) < 20) {
            $errors[] = 'The interactive-action token must be at least 20 characters (use Generate).';
        } elseif ($rawSecret !== '') {
            if (strlen($rawSecret) > 200 || preg_match('/[\x00-\x1F\x7F]/', $rawSecret)) {
                $errors[] = 'The signing secret is not valid (200 characters, no line breaks).';
            } else {
                $secretEnc = self::encrypt((function_exists('cleanInput') ? (string) cleanInput($rawSecret) : $rawSecret));
            }
        } elseif ($editing && (!$keepKind || (ChatFormatter::isChatType($type) && isset($post['webhook_secret_clear'])))) {
            $secretEnc = '';
        } elseif (!$editing) {
            $secretEnc = '';
        }

        // ---- routing filters (chat and notification destinations)
        $min = '';
        $clients = '';
        if (in_array($d->category, ['chat', 'notify'], true)) {
            $m = $str('webhook_min_priority');
            $min = isset(ChatFormatter::PRIORITIES[$m]) ? $m : '';
            $ids = [];
            foreach (is_array($post['webhook_client_ids'] ?? null) ? $post['webhook_client_ids'] : [] as $cid) {
                if (is_scalar($cid) && ctype_digit((string) $cid) && (int) $cid > 0) {
                    $ids[(int) $cid] = (int) $cid;
                }
            }
            $clients = implode(',', array_slice(array_values($ids), 0, 60));
        }

        $row = [
            'webhook_name' => $name,
            'webhook_events' => $eventsCsv,
            'webhook_enabled' => isset($post['webhook_enabled']) ? 1 : 0,
            'webhook_type' => $type,
            'webhook_min_priority' => $min,
            'webhook_client_ids' => $clients,
            'webhook_destination' => $d->id,
            'webhook_format' => $format,
            'webhook_method' => $method,
            'webhook_template' => $template === '' ? null : $template,
            'webhook_auth_mode' => $mode,
            'webhook_auth_enc' => $authEnc === '' ? null : $authEnc,
            'webhook_extra' => $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ];
        if ($authEnc === null) {
            unset($row['webhook_auth_enc']);
        }
        if (!$keepUrl) {
            $enc = '';
            if ($urlStored !== '') {
                try {
                    $enc = ($isChat || self::urlIsSecret($d->id)) ? self::encrypt($urlStored) : $urlStored;
                } catch (\RuntimeException $e) {
                    $errors[] = $e->getMessage();
                }
            }
            $row['webhook_url'] = $enc;
        }
        if ($secretEnc !== null) {
            $row['webhook_secret'] = $secretEnc;
        }

        return ['errors' => array_values(array_unique($errors)), 'row' => $row, 'keep_url' => $keepUrl, 'destination' => $d];
    }

    /**
     * The row a form describes, as the dispatcher would read it from the database: the validated values laid over the saved row
     * (a kept URL or secret comes from the saved row). Used to test or preview before anything is saved.
     *
     * @param array{row:array<string,mixed>,keep_url:bool} $validated
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    public static function draftRow(array $validated, ?array $existing): array
    {
        $row = $validated['row'];
        $existing ??= [];
        if (!empty($validated['keep_url'])) {
            $row['webhook_url'] = (string) ($existing['webhook_url'] ?? '');
        }
        if (!array_key_exists('webhook_secret', $row)) {
            $row['webhook_secret'] = (string) ($existing['webhook_secret'] ?? '');
        }
        if (!array_key_exists('webhook_auth_enc', $row)) {
            $row['webhook_auth_enc'] = $existing['webhook_auth_enc'] ?? null;   // unchanged auth is not rewritten
        }
        $row['webhook_id'] = (int) ($existing['webhook_id'] ?? 0);

        return $row;
    }

    /**
     * Exactly what would be sent for a sample event, with secrets masked: the method, the URL's host, the headers and the body.
     *
     * @param array<string,mixed> $row a draft or stored row
     * @return array{method:string,url:string,headers:list<string>,body:string,format:string}
     */
    public static function preview(array $row, string $event): array
    {
        $ctx = PayloadTemplate::sampleContext($event);
        $data = $ctx['data'];
        $url = ChatDelivery::maskUrl(decryptSetting((string) ($row['webhook_url'] ?? '')));
        $type = ChatFormatter::normalizeType($row['webhook_type'] ?? '');
        if (ChatFormatter::isChatType($type)) {
            $msg = ChatFormatter::format($type, $event, $data, ChatDelivery::formatterOptions($data)) ?? [];

            return ['method' => 'POST', 'url' => $url, 'format' => $type, 'headers' => ['Content-Type: application/json; charset=utf-8', 'User-Agent: RivetIT-Chat-Webhook'],
                'body' => (string) json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE)];
        }
        $opts = self::options($row, $event, $data);
        $secret = decryptSetting((string) ($row['webhook_secret'] ?? ''));
        $ts = time();
        if ($opts === []) {
            $body = (string) json_encode(['event' => $event, 'timestamp' => $ctx['timestamp'], 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers = ['Content-Type: application/json'];
            $method = 'POST';
            $format = 'json';
            $masked = [];
        } else {
            $fo = (array) ($opts['format_options'] ?? []);
            foreach (['template', 'template_encoding'] as $k) {
                if (isset($opts[$k])) {
                    $fo[$k] = $opts[$k];
                }
            }
            try {
                $f = \RivetCore\Webhooks\PayloadFormatter::format((string) $opts['format'], ['event' => $event, 'timestamp' => $ctx['timestamp'], 'data' => $data], $fo);
            } catch (\Throwable $e) {
                return ['method' => (string) $opts['method'], 'url' => $url, 'format' => (string) $opts['format'], 'headers' => [], 'body' => 'Could not build the body: ' . $e->getMessage()];
            }
            $body = $f->body;
            $headers = ['Content-Type: ' . $f->contentType];
            foreach ($f->headers as $k => $v) {
                $headers[] = $k . ': ' . $v;
            }
            $masked = [];
            try {
                $masked = array_keys(Authentication::headers(self::authConfig($row)));
            } catch (\Throwable) {
            }
            foreach ((array) $opts['extraHeaders'] as $k => $v) {
                $headers[] = $k . ': ' . (in_array($k, $masked, true) ? (preg_match('/^(Bearer|Basic) /', (string) $v, $sm) ? $sm[1] . ' ' : '') . '********' : $v);
            }
            $method = (string) $opts['method'];
            $format = (string) $opts['format'];
        }
        $headers[] = 'X-Rivet-Timestamp: ' . $ts;
        $headers[] = 'X-Rivet-Signature-V2: ' . \RivetCore\Webhooks\WebhookDispatcher::signatureV2($ts, $body, $secret);
        foreach (function_exists('rivetWebhookHeaderPrefixes') ? rivetWebhookHeaderPrefixes() : ['X-ITFlow', 'X-RivetIT'] as $prefix) {
            $headers[] = $prefix . '-Signature: sha256=' . hash_hmac('sha256', $body, $secret);
            $headers[] = $prefix . '-Event: ' . $event;
        }
        if ($format === 'json' && str_starts_with($body, '{')) {
            $pretty = json_decode($body, true);
            if (is_array($pretty)) {
                $body = (string) json_encode($pretty, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            }
        }

        return ['method' => $method, 'url' => $url, 'format' => $format, 'headers' => $headers, 'body' => $body];
    }

    /** encryptSetting() refuses to store a secret in clear text; surface that as a form error instead of a fatal. */
    private static function encrypt(string $plain): string
    {
        return encryptSetting($plain);
    }

    private static function clip(string $s, int $n = 60): string
    {
        $s = preg_replace('/[^\x20-\x7E]/', '?', $s) ?? '';

        return strlen($s) > $n ? substr($s, 0, $n) . '...' : $s;
    }
}

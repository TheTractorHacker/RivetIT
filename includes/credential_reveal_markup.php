<?php
declare(strict_types=1);

/*
 * IT-DS-20: the one place that renders a credential username / password on a page.
 *
 * A page must never carry the plaintext. credentialRevealControl() prints a masked placeholder plus a Reveal and a Copy
 * button; js/credential_reveal_inline.js fetches the value on demand from agent/credential_reveal.php, which enforces the
 * password step-up, the per-user reveal cap and the audit trail. Everything here is escaped and passed as data-attributes
 * (the CSP forbids inline handlers).
 */

if (!function_exists('credentialRevealControl')) {
    /**
     * @param string $field 'username' or 'password' (anything else renders nothing)
     */
    function credentialRevealControl(int $credentialId, string $field, bool $withCopy = true): string
    {
        if ($credentialId <= 0 || !in_array($field, ['username', 'password'], true)) {
            return '<span class="text-muted">-</span>';
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $csrf = (string) ($_SESSION['csrf_token'] ?? '');
        $id = (string) $credentialId;
        $label = $field === 'username' ? 'username' : 'password';

        $html = '<span class="cred-cell js-credx" data-credential-id="' . $e($id) . '" data-field="' . $e($field) . '"'
            . ' data-csrf="' . $e($csrf) . '" data-reveal-url="/agent/credential_reveal.php">'
            . '<span class="cred-mask js-credx-value" data-masked="1">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</span>'
            . '<button class="btn btn-sm cred-btn js-credx-reveal" type="button" title="Show ' . $e($label) . '" aria-label="Show ' . $e($label) . '"><i class="far fa-eye" aria-hidden="true"></i><span class="visually-hidden"> Reveal</span></button>';
        if ($withCopy) {
            $html .= '<button class="btn btn-sm cred-btn js-credx-copy" type="button" title="Copy ' . $e($label) . '" aria-label="Copy ' . $e($label) . '"><i class="far fa-copy" aria-hidden="true"></i></button>';
        }
        $html .= '<span class="small text-danger js-credx-msg" role="alert" hidden></span></span>';

        return $html;
    }
}

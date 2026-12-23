<?php
if (defined('FROM_POST_HANDLER')) return;
/*
 * The switches and named fields of the settings pages, read from the pages' own source, so the settings search cannot go stale: a label added to a page is
 * found without anyone listing it. Only fixed label text is read (a label that is built by PHP is skipped). The result opens the page at that control.
 */

/** @return list<array{label:string,id:string}> the fixed labels of one settings page file (or a card file it includes) */
function rivetSettingsSwitches(string $source): array
{
    preg_match_all('~<label\b[^>]*\bclass="(?:form-label|form-check-label|custom-control-label)[^"]*"[^>]*\bfor="([A-Za-z][A-Za-z0-9_\-]*)"[^>]*>(.*?)</label>~s', $source, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as [, $id, $html]) {
        if (str_contains($html, '<?') || str_contains($html, "' .")) {
            continue;
        }
        $label = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('~<code>.*?</code>~s', '', $html)), ENT_QUOTES)));
        $label = trim(str_replace('()', '', $label));
        if ($label !== '') {
            $out[] = ['label' => $label, 'id' => $id];
        }
    }

    return $out;
}

/** The files a settings page draws its controls in. @return list<string> */
function rivetSettingsPageFiles(string $url): array
{
    $root = dirname(__DIR__);
    $path = (string) parse_url($url, PHP_URL_PATH);
    if (!preg_match('~^/admin/(settings_[a-z_]+)\.php$~', $path, $m) || str_contains($url, '?')) {
        return [];   // a tab of a page with its own tabs: an #id alone would not open it
    }
    $files = [$root . $path];
    if ($m[1] === 'settings_endpoint_agent') {
        $files[] = $root . '/includes/rmm_vuln_admin.php';
    }

    return array_values(array_filter($files, 'is_file'));
}

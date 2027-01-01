<?php

/*
 * ppa:ondrej/php is frozen and gets no more PHP security updates; its packages moved to https://packages.sury.org/php/. This finds a server
 * that still has the PPA configured, for the Update page and update_cli.php. It only reads the apt source files, never changes anything, and
 * a file it cannot read counts as "not there". The shell counterpart is deploy/lib/php_repo.sh.
 */

/** @return list<string> the apt source files with an enabled ppa:ondrej/php entry */
function phpRepoFrozenPpaFiles(string $aptDir = '/etc/apt'): array
{
    $re = '#ppa\.launchpad(content)?\.net/ondrej/php(/|\s|$)#';
    $files = array_merge(
        [$aptDir . '/sources.list'],
        @glob($aptDir . '/sources.list.d/*.list') ?: [],
        @glob($aptDir . '/sources.list.d/*.sources') ?: []
    );
    $found = [];
    foreach ($files as $file) {
        if (!@is_file($file) || !@is_readable($file)) {
            continue;
        }
        $text = @file_get_contents($file);
        if ($text === false) {
            continue;
        }
        $text = (string) preg_replace('/^#.*\R?/m', '', $text);
        if (str_ends_with($file, '.sources')) {
            // deb822: stanzas end at an empty line; "Enabled: no" switches one off; URIs may continue on indented lines
            foreach (preg_split('/\R[ \t]*\R/', $text) ?: [] as $stanza) {
                if (preg_match('/^Enabled:[ \t]*(no|false|off|0)[ \t]*$/mi', $stanza)) {
                    continue;
                }
                if (preg_match('/^URIs:(.*(?:\R[ \t]+.*)*)/mi', $stanza, $m) && preg_match($re, $m[1])) {
                    $found[] = $file;
                    break;
                }
            }
        } else {
            foreach (preg_split('/\R/', $text) ?: [] as $line) {
                $line = (string) preg_replace('/\s#.*$/', '', $line);
                if (preg_match('/^\s*deb(-src)?\s/', $line) && preg_match($re, $line)) {
                    $found[] = $file;
                    break;
                }
            }
        }
    }

    return $found;
}

/** The distribution's code name ("noble"), or '' when it cannot be read. */
function phpRepoOsCodename(string $osRelease = '/etc/os-release'): string
{
    $text = (string) @file_get_contents($osRelease);

    return preg_match('/^VERSION_CODENAME=["\']?([a-z]+)/m', $text, $m) ? $m[1] : '';
}

/** What the administrator runs to get off the frozen PPA. */
function phpRepoFrozenPpaCommands(string $codename): string
{
    if ($codename === 'resolute') {
        return 'sudo add-apt-repository --remove ppa:ondrej/php && sudo apt update';
    }
    if ($codename === 'noble' || $codename === 'jammy') {
        return "sudo apt update\n"
            . "sudo apt install debsuryorg-repository-php\n"
            . "sudo add-apt-repository --remove ppa:ondrej/php\n"
            . "sudo apt update\n"
            . "sudo apt upgrade      # read the list before you answer yes\n"
            . 'sudo systemctl restart php8.5-fpm';
    }

    return "# See https://packages.sury.org/php/README.txt for the supported source, then:\n"
        . 'sudo add-apt-repository --remove ppa:ondrej/php && sudo apt update';
}

/** The notice as plain text for the command line, or '' when the PPA is not configured. */
function phpRepoFrozenPpaNotice(string $aptDir = '/etc/apt', string $osRelease = '/etc/os-release'): string
{
    $files = phpRepoFrozenPpaFiles($aptDir);
    if (!$files) {
        return '';
    }

    return 'Notice: this server still uses ppa:ondrej/php (' . implode(', ', $files) . '). That PPA is frozen: PHP from it gets no more '
        . "security updates. Nothing is switched automatically; run these yourself:\n  "
        . str_replace("\n", "\n  ", phpRepoFrozenPpaCommands(phpRepoOsCodename($osRelease))) . "\n";
}

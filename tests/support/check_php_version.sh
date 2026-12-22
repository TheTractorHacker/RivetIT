#!/usr/bin/env bash
# CI: the PHP that deploy/install.sh installs (and the deploy templates and Dockerfile point at) satisfies what composer.json / composer.lock require.
set -u
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || exit 2

# The highest minimum among composer.json's own require.php and every locked (non-dev) package's: what vendor's platform check enforces.
need="$(php -r '
    $min = static function (string $c): ?string {
        if (!preg_match_all("/(?:>=|\^|~)\s*(\d+\.\d+)/", $c, $m)) { return null; }
        usort($m[1], "version_compare");
        return $m[1][0];
    };
    $packages = json_decode(file_get_contents("composer.lock"), true)["packages"];
    $packages[] = json_decode(file_get_contents("composer.json"), true);
    $need = [];
    foreach ($packages as $p) { if (($v = $min((string) ($p["require"]["php"] ?? ""))) !== null) { $need[] = $v; } }
    usort($need, "version_compare");
    echo end($need);
')"
have="$(sed -n -E 's/^PHP_VERSION="([0-9]+\.[0-9]+)".*/\1/p' deploy/install.sh | head -n 1)"
[[ -n "$need" ]] || { echo "composer.json / composer.lock: no PHP requirement found"; exit 1; }
[[ -n "$have" ]] || { echo "deploy/install.sh: no PHP_VERSION=\"x.y\" line found"; exit 1; }

rc=0
older() { [[ "$1" != "$need" && "$(printf '%s\n%s\n' "$1" "$need" | sort -V | head -n 1)" == "$1" ]]; }
older "$have" && { echo "deploy/install.sh installs PHP $have but composer requires $need"; rc=1; }

# Versions written out elsewhere in what gets installed: socket paths, package and image names.
shopt -s nullglob
for f in deploy/install.sh deploy/templates/* docker/Dockerfile*; do
    while IFS=: read -r line match; do
        v="$(grep -oE '[0-9]+\.[0-9]+' <<<"$match")"
        older "$v" && { echo "$f:$line names PHP $v but composer requires $need"; rc=1; }
    done < <(grep -noE '(php-fpm|php/|php:|php)[0-9]+\.[0-9]+' "$f")
done
[[ $rc -eq 0 ]] && echo "PHP $have installed, $need required: ok"
exit $rc

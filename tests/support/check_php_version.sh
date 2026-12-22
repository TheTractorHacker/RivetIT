#!/usr/bin/env bash
# CI: the PHP that deploy/install.sh installs (and the deploy templates and Dockerfile point at) satisfies what composer.json / composer.lock require.
set -u
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || exit 2

have="$(sed -n -E 's/^PHP_VERSION="([0-9]+\.[0-9]+)".*/\1/p' deploy/install.sh | head -n 1)"
[[ -n "$have" ]] || { echo "deploy/install.sh: no PHP_VERSION=\"x.y\" line found"; exit 1; }

# Every constraint (composer.json and each locked non-dev package: what vendor's platform check enforces) must allow PHP x.y.0, judged by
# Composer's own version library. Prints what does not, and the highest lower bound (for the files that name a version).
composer_phar=""
for c in ${COMPOSER_PHAR:-} $(type -aP composer); do
    if head -c 4096 "$c" | grep -q '__HALT_COMPILER\|Phar::mapPhar'; then composer_phar="$(readlink -f "$c")"; break; fi
done
[[ -n "$composer_phar" ]] || { echo "composer (phar) not found; set COMPOSER_PHAR"; exit 1; }
tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
cp "$composer_phar" "$tmp/composer.phar"   # phar:// needs the extension
need="$(php -r '
    require "phar://" . $argv[1] . "/vendor/autoload.php";
    $json = json_decode(file_get_contents("composer.json"), true);
    $all = json_decode(file_get_contents("composer.lock"), true)["packages"];
    $all[] = ["name" => "composer.json"] + $json;
    $parser = new Composer\Semver\VersionParser();
    $lowest = [];
    $bad = 0;
    foreach ($all as $p) {
        $c = $p["require"]["php"] ?? null;
        if ($c === null) { continue; }
        if (!Composer\Semver\Semver::satisfies($argv[2] . ".0", $c)) {
            fwrite(STDERR, "deploy/install.sh installs PHP {$argv[2]} but {$p["name"]} requires \"$c\"\n");
            $bad = 1;
        }
        $v = $parser->parseConstraints($c)->getLowerBound()->getVersion();
        $lowest[] = implode(".", array_slice(explode(".", $v), 0, 2));
    }
    usort($lowest, "version_compare");
    echo end($lowest);
    exit($bad);
' "$tmp/composer.phar" "$have")"
bad=$?
[[ -n "$need" ]] || { echo "composer.json / composer.lock: no PHP requirement found"; exit 1; }

rc=$bad
older() { [[ "$1" != "$need" && "$(printf '%s\n%s\n' "$1" "$need" | sort -V | head -n 1)" == "$1" ]]; }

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

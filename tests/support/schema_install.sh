#!/usr/bin/env bash
# CI only, on a disposable runner or against a private scratch MariaDB. Builds a database the way an install does, with a database account
# holding EXACTLY the privileges deploy/install.sh grants, so a missing grant or a half-run migration fails here.
#
#   schema_install.sh fresh     install, update the database, compare the schema with expected_schema.txt
#   schema_install.sh upgrade-current   like upgrade, but the release was fully working and lost the grant: the database matches it, so the
#                               way back is offered and must work
#   schema_install.sh upgrade   install the release FROM_REF without the view grants, update it with that release's OWN updater, expect the
#                               stop and its instructions, run the printed go-back and GRANT commands, then finish the update
#   schema_install.sh write     like fresh, but rewrite expected_schema.txt (after a change that adds tables, views or migrations)
#
# Needs: SCHEMA_SOCKET (a MariaDB socket whose root has no password; never the host's), php, git, composer.
set -euo pipefail
mode="${1:-fresh}"
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo="$(cd "${here}/../.." && pwd)"
sock="${SCHEMA_SOCKET:?set SCHEMA_SOCKET to a private MariaDB socket}"
[[ "$(readlink -f "${sock}")" != /run/mysqld/mysqld.sock ]] || { echo "refusing the host database"; exit 2; }
FROM_REF="${FROM_REF:-}"
# RivetIT does not track vendor/; RivetMSP does.
composer_needed=0; [[ -n "$(git -C "${repo}" ls-files vendor/rivet/rivet-core/composer.json)" ]] || composer_needed=1

work="$(mktemp -d /tmp/schema.XXXXXX)"; chmod 755 "${work}"
trap 'rm -rf "${work}" 2>/dev/null || sudo rm -rf "${work}"' EXIT
umask 022
app="${work}/app"; db="ci_schema_$$"
root() { mariadb --no-defaults --skip-ssl -S "${sock}" -uroot "$@"; }   # a socket needs no TLS; newer clients insist and MariaDB 10.6 has none
mkdir "${work}/ini"; printf 'mysqli.default_socket=%s\npdo_mysql.default_socket=%s\n' "${sock}" "${sock}" > "${work}/ini/zz-schema.ini"
export PHP_INI_SCAN_DIR=":${work}/ini" RIVETIT_KEYFILE="${work}/keys.json" RIVETMSP_KEYFILE="${work}/keys.json"
export RIVETIT_REDIS_HOST=127.0.0.1 RIVETIT_REDIS_PORT=1 RIVETMSP_REDIS_HOST=127.0.0.1 RIVETMSP_REDIS_PORT=1
fail() { echo "FAIL: $*"; exit 1; }
libs() { if [[ "${composer_needed}" -eq 1 ]]; then composer install --no-dev --no-interaction -q --working-dir="${app}"; fi; }

# grants REF: the privilege list install.sh gives the app account at that commit.
grants() { git -C "${repo}" show "$1:deploy/install.sh" | sed -n -E 's/^GRANT ([A-Z, ]+) ON .*/\1/p' | head -n 1; }

install_app() {   # install_app <privileges>: create the account, then the app's own command-line setup
    root -e "DROP DATABASE IF EXISTS ${db}; CREATE DATABASE ${db} CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; CREATE OR REPLACE USER ${db}@localhost IDENTIFIED BY 'scratch-only'; GRANT $1 ON ${db}.* TO ${db}@localhost"
    rm -f "${app}/config.php" "${work}/keys.json"
    ( cd "${app}/scripts" && php setup_cli.php --non-interactive --host=localhost --username="${db}" --password=scratch-only --database="${db}" \
        --base-url=ci.example.test --locale=en_US --timezone=UTC --currency=USD --company-name=CI --country="United States" \
        --user-name="CI Admin" --user-email=ci@example.test --user-password="Scratch-only-pass-1234" </dev/null )
    # a PHP die("message") exits 0, so look at the result: a setup that stopped partway has no user
    [[ "$(root -N "${db}" -e "SELECT COUNT(*) FROM users" 2>/dev/null || echo 0)" -ge 1 ]]
}

update_db() {   # repeat until the updater says there is nothing left; any error stops with a non-zero status
    local i out
    for (( i = 1; i <= 200; i++ )); do
        out="$( cd "${app}/scripts" && php update_cli.php --update_db 2>&1 </dev/null )" || { printf '%s\n' "${out}"; return 1; }
        printf '%s\n' "${out}" | grep -v '^$' | tail -n 4
        grep -q 'already at the latest version' <<<"${out}" && return 0
    done
    return 1
}

snapshot() {
    root -N "${db}" -e "SELECT CONCAT(IF(table_type='VIEW','view ','table '), table_name) FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY 1;
        SELECT CONCAT('trigger ', trigger_name) FROM information_schema.triggers WHERE trigger_schema = DATABASE() ORDER BY 1;
        SELECT CONCAT('routine ', routine_name) FROM information_schema.routines WHERE routine_schema = DATABASE() ORDER BY 1;"
    local col
    col="$(root -N "${db}" -e "SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'rivet_core_migrations' ORDER BY ordinal_position LIMIT 1")"
    root -N "${db}" -e "SELECT CONCAT('migration ', \`${col}\`) FROM rivet_core_migrations ORDER BY 1"
}

git clone -q --shared "${repo}" "${app}"

case "${mode}" in
    fresh|write)
        git -C "${app}" checkout -q "$(git -C "${repo}" rev-parse HEAD)"
        libs
        install_app "$(grants HEAD)"
        update_db || fail "the database update did not finish"
        if [[ "${mode}" == write ]]; then snapshot > "${here}/expected_schema.txt"; echo "wrote ${here}/expected_schema.txt"; php "${here}/schema_reference.php" write "${db}"; exit 0; fi
        diff -u "${here}/expected_schema.txt" <(snapshot) || fail "the installed schema differs from expected_schema.txt (if the change is intended: tests/.../schema_install.sh write)"
        echo "OK: fresh install matches expected_schema.txt"
        php "${here}/schema_reference.php" check "${db}" || fail "the column list differs"
        ;;
    upgrade|upgrade-current)
        [[ -n "${FROM_REF}" ]] || fail "set FROM_REF to the current release tag"
        new="$(git -C "${repo}" rev-parse HEAD)"; old="$(git -C "${repo}" rev-parse "${FROM_REF}^{commit}")"
        # the branch a server on the default (production) channel is on
        branch="$(git -C "${repo}" show "${old}:includes/release_channel.php" | sed -n -E "s/.*define\('RELEASE_BRANCH_PRODUCTION', *'([^']+)'\).*/\1/p" | head -n 1)"
        git -C "${app}" checkout -q -B "${branch}" "${old}"
        git init -q --bare "${work}/remote.git"
        git -C "${app}" push -q "${work}/remote.git" "${old}:refs/heads/${branch}"
        # the editions name their update remote differently (RivetIT origin, RivetMSP fork): point both at the scratch repository
        for r in origin fork; do
            git -C "${app}" remote remove "${r}" 2>/dev/null || true
            git -C "${app}" remote add "${r}" "${work}/remote.git"
            git -C "${app}" fetch -q "${r}"
        done
        remote="$(git -C "${repo}" show "${old}:includes/release_channel.php" | grep -q "'fork'" && echo fork || echo origin)"
        git -C "${app}" branch -q --set-upstream-to="${remote}/${branch}" "${branch}"
        libs
        privs="$(grants "${old}")"
        echo "== ${FROM_REF} installed with its own grants: ${privs}"
        if [[ "${mode}" == upgrade-current ]] || ! install_app "${privs}" > "${work}/setup.log" 2>&1; then
            # this release cannot even load db.sql without the grant: install with it, then take it away (an account restored or hand-made without it)
            install_app "${privs}, CREATE VIEW, SHOW VIEW" > "${work}/setup.log" 2>&1 || { cat "${work}/setup.log"; fail "setup of ${FROM_REF} failed"; }
            [[ "${mode}" != upgrade-current ]] || update_db || fail "${FROM_REF} did not reach its own latest version"
            root -e "REVOKE CREATE VIEW, SHOW VIEW ON ${db}.* FROM ${db}@localhost"
        fi
        [[ "${mode}" == upgrade-current ]] || update_db || echo "== (${FROM_REF} stops here, as released)"
        at="$(root -N "${db}" -e "SELECT config_current_database_version FROM settings LIMIT 1")"
        code="$(git -C "${repo}" show "${old}:includes/database_version.php" | sed -n -E 's/.*LATEST_DATABASE_VERSION",[[:space:]]*"([0-9.]+)".*/\1/p')"
        echo "== database at ${at}; ${FROM_REF} code expects ${code}"
        git -C "${repo}" push -q "${work}/remote.git" "+${new}:refs/heads/${branch}"

        echo "== update with ${FROM_REF}'s own updater"
        rc=0
        if [[ "${GITHUB_ACTIONS:-}" == true ]]; then
            # that release's deploy/update.sh, from a root-owned copy as install.sh leaves it; sudo drops PHP_INI_SCAN_DIR, so set the socket system-wide
            sudo cp "${work}/ini/zz-schema.ini" "$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')/zz-schema.ini"
            # RivetIT's update.sh runs only from its own trusted folder
            tooling=/usr/local/lib/schema-old-deploy
            # no grep -q: it closes the pipe early, git then fails under pipefail and the answer comes out wrong
            ! git -C "${repo}" show "${old}:deploy/update.sh" | grep RIVETIT_TRUSTED_DIR >/dev/null || tooling=/usr/local/lib/rivetit
            sudo rm -rf "${tooling}/deploy"; sudo mkdir -p "${tooling}"
            git -C "${repo}" archive "${old}" deploy | sudo tar -x -C "${tooling}" --no-same-owner
            sudo chmod -R go-w "${tooling}"   # git archive writes group-writable modes; the updater refuses those
            sudo bash "${tooling}/deploy/update.sh" --app-dir="${app}" --no-backup-confirmed 2>&1 | tee "${work}/update.log" >/dev/null || rc=$?
        else
            # not on a runner (no root): the two commands that updater runs
            { ( cd "${app}/scripts" && php update_cli.php --update ) && libs && ( cd "${app}/scripts" && php update_cli.php --update_db ); } > "${work}/update.log" 2>&1 || rc=$?
        fi
        tail -n 25 "${work}/update.log"
        [[ "${rc}" -ne 0 ]] || fail "the update reported success although the account cannot create views"
        grep -q 'sudo mysql -e' "${work}/update.log" || fail "no GRANT command in the output"
        [[ "$(git -C "${app}" rev-parse HEAD)" == "${new}" ]] || fail "the new code was not pulled"

        if [[ "${at}" != "${code}" ]]; then
            # older files on a database they do not match are not offered
            [[ "${mode}" == upgrade ]] || fail "the database does not match ${FROM_REF}"
            grep -q 'Do not move the files back' "${work}/update.log" && ! grep -q 'reset --keep' "${work}/update.log" || fail "a go-back command was printed for a database that does not match"
        else
        echo "== the printed go-back command"
        back="$(grep -E 'reset --keep' "${work}/update.log" | head -n 1 | sed -E 's/ && sudo systemctl .*//; s/sudo -u [^ ]+ //g')"
        [[ -n "${back}" ]] || fail "no go-back command in the output"
        ( eval "${back}" ) || fail "the go-back command failed: ${back}"
        [[ "$(git -C "${app}" rev-parse HEAD)" == "${old}" ]] || fail "go-back did not return to ${FROM_REF}"
        git -C "${app}" checkout -q -- . && git -C "${app}" merge -q --ff-only "${new}"; libs

        fi
        echo "== the printed GRANT, then the update again"
        sql="$(grep -E "sudo mysql -e" "${work}/update.log" | head -n 1 | sed -E "s/^[^']*'//; s/'[^']*$//")"
        root -e "${sql}"
        update_db || fail "the update did not finish after the GRANT"
        diff <(grep -E '^(view|migration) ' "${here}/expected_schema.txt") <(snapshot | grep -E '^(view|migration) ') || fail "views or migrations differ from a fresh install"
        echo "OK: ${FROM_REF} updated, stopped with instructions, and completed after the GRANT"
        ;;
    *) echo "usage: $0 fresh|upgrade|upgrade-current|write"; exit 2 ;;
esac

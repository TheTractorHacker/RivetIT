# Tests not run by CI

See ci_tests.txt for what does run. Remove a line here when its test is added there.

## Run by its own CI job (`update-path` in scratch-tests.yml; needs tags, full history and real composer downloads) (1)

- `tests/update_path_core.sh`

## Needs a browser (Playwright, currently loaded from a path on the developer machine) (3)

- `tests/a11y_new_pages.js`
- `tests/i34_browser_smoke.js`
- `tests/service_catalog_browser.js`

## Needs something this job does not provide (PostgreSQL, Docker, a second database or server, extra environment variables); they skip or refuse (13)

- `tests/backup_rmm_postgres.php`
- `tests/directory_api_test.php`
- `tests/it_rt17_session_pin.sh`
- `tests/it_rt3_upload_guards.php`
- `tests/it_rt5_dump_import.sh`
- `tests/it_rt5_inapp_dump.php`
- `tests/it_rt6_restore_server.sh`
- `tests/it_rt8_bootstrap_guard.php`
- `tests/it_rt9_restore_server.sh`
- `tests/reporting_page.php`
- `tests/reporting_views.php`
- `tests/security_findings_i29.php`
- `tests/service_catalog_i30_migration.php`

## Fails on beta today; not yet sorted into stale test or real bug (details are kept out of this public file) (4)

- `tests/i34_reports_migration.php`
- `tests/it_rt_delta10_dump_preflight.sh`
- `tests/quality_module.php`
- `tests/service_catalog_browser_seed.php`

- `tests/deploy_refresh_other_owner.sh`: needs root on a disposable machine; the restore drill runs it.

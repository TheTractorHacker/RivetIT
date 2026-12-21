# Tests not run by CI

See ci_tests.txt for what does run. Remove a line here when its test is added there.

## Needs a browser (Playwright, currently loaded from a path on the developer machine) (3)

- `tests/a11y_new_pages.js`
- `tests/i34_browser_smoke.js`
- `tests/service_catalog_browser.js`

## Needs something this job does not provide (PostgreSQL, Docker, a second database or server, extra environment variables); they skip or refuse (17)

- `tests/backup_rmm_postgres.php`
- `tests/directory_api_test.php`
- `tests/ds2R2_round2.php`
- `tests/ds_d1_cron_isolation.php`
- `tests/it_rt17_session_pin.sh`
- `tests/it_rt21_vet_stamp.php`
- `tests/it_rt3_upload_guards.php`
- `tests/it_rt4_mcp_mfa.php`
- `tests/it_rt5_dump_import.sh`
- `tests/it_rt5_inapp_dump.php`
- `tests/it_rt6_restore_server.sh`
- `tests/it_rt8_bootstrap_guard.php`
- `tests/it_rt9_restore_server.sh`
- `tests/reporting_page.php`
- `tests/reporting_views.php`
- `tests/security_findings_i29.php`
- `tests/service_catalog_i30_migration.php`

## Runs longer than the 120 s per-test limit (1)

- `tests/it_rt5_guards.php`

## Fails on beta today; not yet sorted into stale test or real bug (details are kept out of this public file) (57)

- `tests/api_auth_unify_test.php`
- `tests/asset_trash.php`
- `tests/automation_api_i33.php`
- `tests/automation_engine.php`
- `tests/chat_integration.php`
- `tests/console_connect_live.php`
- `tests/csp_inline_handlers.php`
- `tests/ds2_r14_guest_key_rotation.php`
- `tests/ds2_r25_r18_r26_api_me.php`
- `tests/ds2_r6_contact_login_actions.php`
- `tests/ds3_ir39_server_tasks_paths.php`
- `tests/ds3_ir6_git_safe_directory.php`
- `tests/employee_portal.php`
- `tests/exec_hardening_rc80.php`
- `tests/i34_reports_helper_filters.php`
- `tests/i34_reports_migration.php`
- `tests/it_ds_b_api.php`
- `tests/it_rt11_setup_public_grants.php`
- `tests/it_rt12_edit_ticket_foreign_ref.php`
- `tests/it_rt12_recog_lifecycle.php`
- `tests/it_rt13_recog_backfill.php`
- `tests/it_rt14_docs_truth.php`
- `tests/it_rt17_docs_truth.php`
- `tests/it_rt17_test_key_guard.php`
- `tests/it_rt20_migration_2_6_240.php`
- `tests/it_rt20_unit_dropins.sh`
- `tests/it_rt2_rmm5_json_for_script.php`
- `tests/it_rt3_dump_filter.php`
- `tests/it_rt3_rmm_counts_alert_scope.php`
- `tests/it_rt4_rmm_dashboard_lists.php`
- `tests/it_rt4_test_db_guard.php`
- `tests/it_rt6_api_signin.php`
- `tests/it_rt6_tenant.php`
- `tests/it_rt9_agent.php`
- `tests/it_rt_delta10_dump_preflight.sh`
- `tests/lifecycle_automation_test.php`
- `tests/lifecycle_life33.php`
- `tests/onboarding_packet_endpoint.php`
- `tests/onboarding_packet_modal.php`
- `tests/onboarding_packet_pdf.php`
- `tests/onboarding_packet_request.php`
- `tests/project_tasks_phase1_test.php`
- `tests/project_tasks_phase2_3_test.php`
- `tests/quality_module.php`
- `tests/redis_isolation_scan.php`
- `tests/reports_department_scope.php`
- `tests/rmm_asset_lifecycle.php`
- `tests/rmm_display_name.php`
- `tests/rr4_literal_close_ids.php`
- `tests/rr4_vault_reveal_lock.php`
- `tests/rr4b_system_closers_outtake.php`
- `tests/rr5_set_field_gate.php`
- `tests/secauthz_inj_9.php`
- `tests/security_login_http.php`
- `tests/service_catalog_browser_seed.php`
- `tests/shared_vendors.php`
- `tests/shared_vendors_handlers.php`

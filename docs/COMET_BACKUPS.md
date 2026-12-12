# Comet Backups pages

RMM > Backups (`agent/backups.php`) has five read-only tabs: Overview (the original device table), Jobs, Storage, Devices and Verification. Nothing on them starts, cancels or deletes anything. The page needs the RMM module permission, and a technician restricted to some departments only sees backup users mapped (Settings > Comet Backup > client map) to those departments on every tab, including a single job opened by its id. Backup users that are not mapped to a department are visible only to technicians with access to every department. Server-wide figures (server free space, buckets, shared quotas, Constellation) cannot be tied to a department, so they are shown only to those unrestricted technicians.

Code: `includes/comet_reports.php` (pure logic and API wrappers), `includes/comet_reports_ui.php` (renderers), `includes/comet_backups_tabs.php` (controller), tests in `tests/comet_reports.php`.

## Endpoints called

All are POST `/api/v1/admin/...` through `comet_api()`; names and parameters follow the official Comet PHP SDK (not a dependency).

| Tab | Endpoint | SDK request class | Parameters |
| --- | --- | --- | --- |
| Overview | `list-users-full`, `get-jobs-for-user` | (existing) | |
| Jobs | `get-jobs-for-date-range` | AdminGetJobsForDateRangeRequest | Start, End (unix seconds) |
| Jobs | `get-job-properties` | AdminGetJobPropertiesRequest | JobID |
| Jobs | `get-job-log-entries` (failed or warning jobs only) | AdminGetJobLogEntriesRequest | JobID |
| Jobs, Storage, Devices | `list-users-full` | AdminListUsersFullRequest | none; reduced to a safe slice, secrets are never kept |
| Storage | `storage/list-buckets` | AdminStorageListBucketsRequest | none |
| Storage | `storage/free-space` | AdminStorageFreeSpaceRequest | none (server-wide) |
| Storage | `squota/list-all` | AdminSquotaListAllRequest | none |
| Devices | `dispatcher/list-active` | AdminDispatcherListActiveRequest | none |
| Devices | `policies/list` | AdminPoliciesListRequest | none |
| Devices | `get-jobs-for-date-range` (7 days) | AdminGetJobsForDateRangeRequest | Start, End |
| Verification | `constellation/status`, `constellation/last-report` | AdminConstellationStatusRequest, AdminConstellationLastReportRequest | none |

Only the open tab calls its endpoints. Answers are cached for about 30 to 120 seconds (Redis when available, otherwise per request), so refreshing does not hit the Comet server each time. Views show at most 500 rows and say when they are shortened; a date range response is read up to 20,000 jobs. The job log is shown warnings and errors first, at most 200 lines of 300 characters, and is always HTML-escaped (it comes from backup clients).

## What the tabs mean

- Success rate = succeeded / (succeeded + warnings + failed) over the matching jobs. Running jobs are not counted. A warning is not a success.
- Devices: "Nothing protected" = the device owns no protected item (silent gap). "No recent backup" = it has items but no backup job in the last 7 days. Live status comes from the dispatcher (devices connected to the server now).
- Storage: usage per backup user is the size of the Comet bucket its destinations use, or the size the client reported when the destination is not a known bucket. Server free space turns amber at 85 percent used and red at 95 percent.
- Verification: Constellation is Comet's check for unused storage. A server without it shows "Constellation is not enabled".

Not verified against a real Comet server: field shapes follow the SDK data classes; unexpected shapes show an empty state, never an error page.

# Laboratory field validation — 2026-12-02 (beta.64 candidate changes)

## Evidence and scope

Code under test: integrated `main` at `51555ee`
(`Merge fix/update-dependency-preflight into main`), installed with
`install.sh --reinstall` while `VERSION` was still `0.1.0-beta.63`. The same code was
then versioned as the `0.1.0-beta.64` candidate without functional changes.

The published `v0.1.0-beta.64` tag (`9faa223`) differs from `51555ee` only in version metadata and documentation; module code under `src/`, `actions/`, `views/` and `assets/` is identical.

Environment reported by the operator: Zabbix 8.0 line laboratory frontend (exact minor
version not recorded), PHP CLI 8.4.28.

This is a **targeted regression check** for two changes. It does not certify the
complete Zabbix 7.x/8.x field matrix.

## A. Stream fetch without `$http_response_header`

The installed module was confirmed to contain the new code
(`grep -c stream_get_meta_data` = 1). `fetchWithStream()` was invoked directly with
the installed module code and the server's PHP CLI:

| Request | Expected | Observed |
| --- | --- | --- |
| Official 8.0 initial-release index | HTTP 200, content returned | 275649 bytes returned |
| Same path with a missing file name | Refused with `HTTP 404` | `HTTP 404` |
| `E_DEPRECATED` output (`error_reporting=-1`) | None | None |

The test script printed a spurious `OK` before the 404 exception text. This comes from
PHP evaluating `echo` arguments left to right and is a test-script artifact, not a
module defect.

**Limitation:** PHP 8.4 does not emit the `$http_response_header` deprecation; it
starts in PHP 8.5. This laboratory proves that the new code path works without
regression on PHP 8.4. Removal of the deprecation was verified only during development
on PHP 8.5.12 and is enforced by `tests/unit/PhpRuntimeDeprecationGuardTest.php`.

## B. Missing template-link prerequisites block the update

Field case before the fix: `Azure by HTTP` installed 7.0-7, candidate 8.0-7, 0 linked
hosts. Batch execution reached `configuration.import` and Zabbix refused it with
`Cannot find template "Azure Container Apps by HTTP" for host prototype "Azure
Container App {#NAME}"`. The UI reported no configuration write.

After installing the fix, the operator reported (2026-12-02) that the scenario was
tested and works as expected, and that the workflow is better. Expected behavior
under test:

- compare page shows **Blocked — required templates are not installed** with the list
  of missing templates and no **Prepare and review update** action;
- batch preparation classifies the template as **Blocked** with
  *Install required templates first: …* and offers no confirmation;
- no new rollback backup is created for the blocked template.

**Evidence level:** operator-reported outcome. Screenshots, the exact list of missing
templates and before/after backup counts were not recorded in this file.

## Claims not established

- Behavior on Zabbix 7.x frontends.
- Removal of the deprecation on a PHP 8.5 frontend.
- Completing the `Azure by HTTP` update after installing its prerequisites.
- Any other item of the open field matrix in
  [production readiness](production-readiness.md).

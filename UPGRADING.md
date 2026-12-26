# Upgrading

Notes for developers and site administrators moving between versions of Site Guardian.

## 1.1.0

- The upgrade runs by itself. Everything new that sends or publishes something is off until you switch it on.
- Set *Address of the real site* in the settings now, so that the script for test copies recognises the real site.
- `audit.php` and `upgrade_check.php` keep their exit codes without `--strict`. In pipelines, use `--strict` and treat every code above 0 as
  a failure.
- After the first scan, approve the configuration on the page *Upgrade*, else changes cannot be noticed.

## 1.0.0

First release. No upgrade steps.

- Every action that changes something goes through `\tool_siteguardian\lifecycle\cleanup_executor`. It writes the log, checks the
  policy again and triggers the events. Do not call the classes in `lifecycle\action` directly.
- Other plugins can listen to the events `cleanup_executed`, `lifecycle_actioned`, `policy_changed` and `task_retried`.
- The log holds ids only. Do not add names to it.

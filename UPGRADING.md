# Upgrading

Notes for developers and site administrators moving between versions of Site Guardian.

## 1.0.0

First release. No upgrade steps.

- Every action that changes something goes through `\tool_siteguardian\lifecycle\cleanup_executor`. It writes the log, checks the
  policy again and triggers the events. Do not call the classes in `lifecycle\action` directly.
- Other plugins can listen to the events `cleanup_executed`, `lifecycle_actioned`, `policy_changed` and `task_retried`.
- The log holds ids only. Do not add names to it.

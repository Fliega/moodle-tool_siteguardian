# Security policy

## Supported versions

Security fixes are made for the latest release. Site Guardian supports Moodle 4.5 LTS and later; see the README for the tested
versions.

## Reporting a vulnerability

Do not report security problems in public issues, discussions or pull requests. Use
[private vulnerability reporting](https://github.com/Fliega/moodle-tool_siteguardian/security/advisories/new) instead (**Security** tab, **Report a vulnerability**).

Include the plugin version, the Moodle version, the steps to reproduce the problem and the impact you see. Leave out
personal data, passwords and tokens.

## Scope

This plugin can delete courses, files and role assignments. Please report it here if you can make it delete something that
was not in the preview, get around the time between the message to teachers and the deletion, run a cleanup without the
capability, or get personal data into a request to the AI provider that the filter claims to remove.

The same is true if you can read the metrics without the token, get a secret or a name out of an export, a message or the
summary for a fleet server, make the plugin send requests to an internal server, run the script for copies on a real site, or open a site whose
upgrade has failed.

## Tests that attack the plugin

The folder `tests/attack` holds unit tests that behave like an attacker. They run with all other tests on every pull request, on
each supported version of Moodle, with PostgreSQL and MariaDB.

| Test | What is tried | What protects |
| --- | --- | --- |
| `metrics_endpoint_test` | Read the metrics without a token, with a wrong one, with the hash from a copy of the database, or from another network. Add false numbers through a prepared name | Closed until switched on, only a hash is stored, comparison in constant time, list of networks, escaped labels |
| `outgoing_test` | Send to internal servers or without HTTPS, forge or repeat a message, call a whole channel or add links through a name, flood the receiver, take the token of the fleet server to another host, find personal data in the summary | Moodle's rules for blocked hosts, no redirects, signature over time and content, escaping for each chat, limits, encrypted secrets, token bound to its host |
| `config_drift_test` | Find passwords, keys and tokens in the exported configuration, give more rights quietly, approve a state that nobody has seen, read values without being an administrator | Keyed fingerprints instead of secrets, list of far-reaching changes, approval only of the state that was shown |
| `policy_import_test` | Switch on a deletion through a file, use an approval twice or for changed rules, match a category with the same name, leave half an import behind, delete more through a setting | Imported policies are off, settings that delete more wait, code for one use, one person and one state, one transaction |
| `pipeline_output_test` | Give commands to a build pipeline through the name of a plugin or a table | Escaping for each format |
| `log_archive_test` | Lose log entries through a broken or changed file, delete young entries with a forged one, name another table, put files where a browser can reach them | File is read again before rows are deleted, fixed list of tables, lowest age, check of the folder |
| `staging_copy_test` | Run the script on the real site, find people, passwords or a way out in the finished copy | Several independent locks, search for what is left |
| `upgrade_order_test` | Start without a backup or with running tasks, open a site after a failed upgrade, open a site that somebody else has closed, get text into a shell | Fixed order with a stored state, checks before opening, commands without a shell |

More tests of this kind are beside the code they protect: previews that belong to another person or have expired, courses that change between
preview and deletion, an old notice that must not count, missing capabilities for every web service, rights that were given after the list was opened, and personal data in texts for the AI provider.

Run them from the Moodle root after setting up PHPUnit:

```bash
vendor/bin/phpunit --testsuite tool_siteguardian_testsuite --filter attack
```

These tests are written by the author of the plugin. They are no replacement for an audit by an outside company, and there was none so far.

## Process

1. Reports are acknowledged within 5 working days.
2. The problem is confirmed and fixed, and a new version is released.
3. The advisory is published after the fixed release is available (coordinated disclosure). Reporters are credited unless
   they prefer to stay anonymous.

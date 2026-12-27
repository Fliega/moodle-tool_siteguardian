# Site Guardian for operators

How to use Site Guardian in deployments, monitoring, copies for tests and upgrades. All commands run from the folder of Moodle, as the
user of the web server. From Moodle 5.1, the path starts with `public/admin/tool`. Every command explains its options with `--help`.

- [Checks in a pipeline](#checks-in-a-pipeline)
- [Configuration and policies in version control](#configuration-and-policies-in-version-control)
- [Monitoring](#monitoring)
- [Messages](#messages)
- [Exam times](#exam-times)
- [Copies for tests](#copies-for-tests)
- [Upgrades](#upgrades)
- [Old logs](#old-logs)
- [Risk of plugins](#risk-of-plugins)
- [Summary for a fleet server](#summary-for-a-fleet-server)

## Checks in a pipeline

```bash
php admin/tool/siteguardian/cli/upgrade_check.php --target=5.3 --strict --format=github
php admin/tool/siteguardian/cli/audit.php --strict --format=sarif > siteguardian.sarif
```

`upgrade_check.php` looks at plugins, tables, requirements of the server and very large tables. `audit.php` looks at the whole site.
Output: `text`, `json`, `github` (annotations) or `sarif`.

| Code | With `--strict` |
| --- | --- |
| 0 | Passed |
| 1 | An error, for example a plugin that is not ready, a table that differs, a missing requirement |
| 2 | A warning, only with `--fail-on-warn` |
| 3 | The script could not do its work |

Treat code 3 as a failure too: nothing was checked.

## Configuration and policies in version control

```bash
php admin/tool/siteguardian/cli/config_snapshot.php --export > config-baseline.json
php admin/tool/siteguardian/cli/config_snapshot.php --diff=/srv/config-baseline.json --strict --format=github
php admin/tool/siteguardian/cli/config_snapshot.php --compare /srv/staging.json /srv/live.json --ignore-keys=wwwroot,noreplyaddress
```

The file holds settings, roles with their capabilities, web services and login methods. Secrets are replaced by a keyed fingerprint: a
change of a secret is visible, the secret is not. The file still shows how the site is set up, so keep it in a private repository.

The present state can also be approved on the page *Upgrade*. The nightly scan then reports every change.

```bash
php admin/tool/siteguardian/cli/policies.php --export > policies.json
php admin/tool/siteguardian/cli/policies.php --import=/srv/policies.json --dry-run
php admin/tool/siteguardian/cli/policies.php --import=/srv/policies.json
```

Imported policies are off, and settings with which more would be deleted are not changed yet. `--activate --user=NAME` shows what waits
and a code; the same command with `--approve=CODE` approves it. The code works once, for 30 minutes.

## Monitoring

Switch on *Metrics for Prometheus* in the settings and create a token on the page *Monitoring*. The page shows the entry for the
configuration of Prometheus.

```yaml
- job_name: moodle_siteguardian
  scheme: https
  metrics_path: /admin/tool/siteguardian/metrics.php
  scrape_interval: 60s
  authorization:
    credentials_file: /etc/prometheus/siteguardian.token
  static_configs:
    - targets: ['moodle.example.edu']
```

The address is closed until it is switched on, takes the token only from the header, and can be limited to networks. Task queues and locks are
read live; everything else comes from the last scan, whose time is one of the metrics. A value that nobody has measured is left out.

## Messages

Site Guardian can send problems to Slack, Microsoft Teams or an own program. A problem is sent when it is new, when it grows, after the
chosen time if it is still open, and once when it is solved. A task queue goes up and down, so it counts as solved after one hour below
its limit.

Requests to an own program carry the header `X-SiteGuardian-Signature: t=TIME,v1=HASH`. The receiver should compute HMAC-SHA256 with the
shared secret over the time, a dot and the body, compare it with the hash in constant time, and refuse old times.

Moodle's own rules for blocked hosts and ports apply (*Site administration > General > Security > HTTP security*).

## Exam times

```bash
php admin/tool/siteguardian/cli/concurrency_forecast.php --hours=48 --format=json
```

Counts the learners who are enrolled in courses with a quiz, in steps of 15 minutes. This is the highest number that can come, not a
prediction. With `--strict`, code 1 says that a time is above the limit, for example to add servers.

## Copies for tests

**This changes the database for good. Run it only on a copy.**

```bash
php admin/tool/siteguardian/cli/sanitize_for_staging.php --target-wwwroot=https://staging.example.edu --dry-run
php admin/tool/siteguardian/cli/sanitize_for_staging.php --target-wwwroot=https://staging.example.edu --confirm-non-prod \
  --allowlist-users=admin,tester
```

It replaces names, addresses and IP addresses of people, empties secrets and sessions, closes the ways out (mail, push, webhooks, AI,
payments, grades to other systems) and changes the old address in texts. It refuses to run if

- the address is one of the real site (setting *Address of the real site*), or not the one in `config.php`,
- `SITEGUARDIAN_PROD=1` or `$CFG->tool_siteguardian_production = true` is set,
- somebody or cron used the database in the last 10 minutes.

Set the address and the variable on the real site **before** you need them.

Sent text messages, notifications, old logs and the simple search index are emptied. If the copy uses the simple search, fill it again
with `php search/cli/indexer.php --reindex`.

These things stay, and can hold names or other personal data. The copy still needs protection:

- Files, posts, chats, submissions, answers, comments, feedback on grades, entries in databases, glossaries and wikis, drafts of
  the editor, questions to an AI service and its answers
- Names of groups, conversations, blogs, news feeds and calendar entries, and their descriptions and places
- Badges and evidence of competencies, with names and links that people entered themselves
- Payments and the result of a payment, but not the notes and e-mail addresses of PayPal
- Ids of people at other systems (`enrol_lti_users`, `enrol_lti_lti2_user_result`), without the keys that belong to them
- Names of files in the list of infected files, and names of courses in the recycle bin
- Tables of additional plugins, except for columns with IP addresses. The script names the columns that you should look at

## Upgrades

Put the new code in place, make a backup, then:

```bash
php admin/tool/siteguardian/cli/orchestrate_upgrade.php --target=5.3 --drain-timeout=300 --backup-verified
```

1. Checks plugins, tables, requirements and the backup.
2. Closes the site and waits for running tasks.
3. Runs Moodle's `admin/cli/upgrade.php`.
4. Empties the caches and checks version, tables, database, caches, locks and the data folder.
5. Opens the site, only if everything has passed.

| Code | Meaning |
| --- | --- |
| 0 | Done, or nothing to do |
| 1 | Stopped before any change. The site is open |
| 3 | Wrong options or broken |
| 4 | Failed. The site stays closed, and the steps to go on or back are printed |

Each run has a journal in the folder `siteguardian_upgrade` of the data folder. Site Guardian does not make the backup; it only asks for
your confirmation or runs the script in `$CFG->tool_siteguardian_backupcheck`. With several web servers, put the new code on all of them
first and stop cron on the others.

## Old logs

```bash
php admin/tool/siteguardian/cli/archive_logs.php --months=12
php admin/tool/siteguardian/cli/archive_logs.php --months=12 --execute
php admin/tool/siteguardian/cli/archive_logs.php --verify
```

Moves old rows of the standard log and of the grade history into compressed files with SHA-256 checksums. Rows are deleted only after their
file was read again and compared. The folder can be set with `$CFG->tool_siteguardian_archivedir` and must not be reachable by a
browser. The files hold personal data, and requests to delete data do not reach them: use *Delete these files after* in the settings.

## Risk of plugins

Each additional plugin has a score from 0 to 100 on the page *Upgrade*. It counts the time since the last release, declared
Moodle versions, waiting updates and patterns in the code, such as variables in SQL or a page without a login check. The
reasons are listed with it. **A pattern is a hint to look at the code, not proof of a fault, and a low score is no guarantee.**

A site without access to the internet can use a file from another site:

```bash
php admin/tool/siteguardian/cli/plugin_catalogue.php --export > plugins.json
php admin/tool/siteguardian/cli/plugin_catalogue.php --import=/srv/plugins.json
```

## Summary for a fleet server

For people who run many sites and have their own server that collects their state. It is off at first, and Site Guardian does not come with such a
server. After each nightly scan it sends versions, counts and sizes by HTTPS, no names of people or courses and not the address of the site. The
page *Monitoring* shows what would be sent and what was sent last.

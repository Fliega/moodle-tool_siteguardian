# Site Guardian for Moodle

An admin tool for people who run Moodle sites. It shows on one page what needs attention, cleans up files and old courses after a preview,
checks plugins, settings, rights, tasks and caches, and helps with upgrades, monitoring and copies for tests.

[![CI](https://github.com/Fliega/moodle-tool_siteguardian/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Fliega/moodle-tool_siteguardian/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/Fliega/moodle-tool_siteguardian?label=release)](https://github.com/Fliega/moodle-tool_siteguardian/releases)
![Moodle 4.5 to 5.3](https://img.shields.io/badge/Moodle-4.5%20to%205.3-f98012)
[![License: GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

[Features](#features) · [Compatibility](#compatibility) · [Installation](#installation) · [First steps](#first-steps) ·
[What is protected](#what-is-protected) · [Command line](#command-line) · [Security testing](#security-testing) · [Privacy](#privacy) · [Changelog](CHANGELOG.md) ·
[Support](SUPPORT.md)

![Overview with ten key figures and the list of next steps](docs/screenshots/overview.png)

## Overview

Moodle sites grow for years: courses nobody opens, automated backups, draft files, plugins nobody uses and roles somebody
once gave out. Site Guardian scans the site every night and shows the result on one page under
*Site administration > Server > Site Guardian*. Cleaning up is always a decision of a person: either by hand after a preview, or by
a policy that somebody switched on after its preview.

The plugin works without other services. It is made by an independent developer and has no connection to other products with a
similar name.

## Features

### Files

- Space by area and by file type: on the disk, and what the same files would need without sharing
- Old draft files, expired items in the recycle bin, and database entries whose file is missing on the disk
- Very large files in activities, with a message to the teachers

![Files with the space in use and the cleanups](docs/screenshots/files.png)

### Courses

- Policies for old courses: archive (hide and tag), tell teachers, delete. Conditions are the category, the end date, the last visit or
  the creation, and the number of enrolments
- Policies for course backups, both automated ones and those teachers made in the course: how many to keep, and how long
- Recommended policies that can be added with one click. They are switched off at first
- Empty and test courses in one list

![Policies for old courses and backups](docs/screenshots/courses.png)

### Overview

- The state of every area on one page, and one list of what to do next, the most urgent first
- Each entry says why it matters, what to do, and leads to the place where it is solved. Every page links back and to related pages

### Upgrade, configuration and database

- Every additional plugin with its use on this site, the Moodle versions it declares, waiting updates and a risk score with its reasons
- Differences between the database and the `install.xml` files of these plugins, and requirements of the Moodle version you want to move to
- Changes of settings, roles, web services and login methods since you approved them
- Caches and locks: a slow or unreachable store, or locks that several servers do not share
- Size of the database, its largest tables and the standard log. Old log entries can be moved into checked, compressed files
- A command that does the upgrade in the right order and opens the site only if all checks have passed

![Upgrade with open points, requirements and the last upgrade](docs/screenshots/upgrade.png)

### Failed tasks

- The same error is shown once with the number of failures. A failed task can be started again
- If an AI provider is set up in Moodle, it can explain the error and suggest steps. Suggestions are only shown, never carried out

### Exams

- How many learners can be in quizzes at the same time in the next 72 hours, and a message a day before a busy time

![Expected learners in quizzes over 72 hours with the limit](docs/screenshots/exams.png)

### Monitoring

- Metrics for Prometheus, messages to Slack, Microsoft Teams or an own program, and checks for build pipelines
- A command that turns a copy of the site into one for tests, without names, secrets and outgoing mail

![Monitoring with the address for Prometheus](docs/screenshots/monitoring.png)

### Rights

- Roles for the whole site or for categories with far-reaching capabilities, such as managing users or roles
- What is new since the last review, and which of these people no longer log in
- Roles of all users or of guests with such capabilities

## Compatibility

| Moodle | PHP | Databases |
| --- | --- | --- |
| 4.5 LTS to 5.3 LTS | 8.1 to 8.4, as Moodle requires | PostgreSQL, MariaDB, MySQL |

On other databases, everything except the check of the database itself is available. It has not been tested there.

## Quality

Version 1.1.1, 27 December 2026:

| What | How much |
| --- | --- |
| Unit tests | 274 tests with about 3,360 checks on Moodle 5.3 (PostgreSQL and MariaDB) and 3,240 on Moodle 4.5 (PostgreSQL) |
| Browser tests | 14 scenarios with 185 steps in Chrome, among them the accessibility of the pages |
| Security | Tests that attack the plugin, see [SECURITY.md](SECURITY.md); pages, exports and requests as visitor, student, teacher, manager and administrator |
| Checks | Each cause was created on a running site: the message appeared, and was gone after the solution |
| Messages | Receiver that refuses, redirects, hangs or answers without end; no flood and no repetition |
| Load | 1,000,000 log rows, 200,000 file entries, 5,000 courses, 30,000 failed tasks: whole scan in about 5 s with 54 MB, slowest page 0.9 s |

Not tested: a real AI provider, several web servers, object storage, and browsers other than Chrome. The security tests are
tests by the author, not an outside audit. These figures come from generated data on a development machine and do not
replace a trial on your own site. The [test plan](docs/TEST_PLAN.md) has all cases, the test data and the measured times.

## Installation

1. Download the ZIP file of the [latest release](https://github.com/Fliega/moodle-tool_siteguardian/releases).
2. Install it under *Site administration > Plugins > Install plugins*, or unpack it to `admin/tool/siteguardian`
   (`public/admin/tool/siteguardian` from Moodle 5.1).
3. Open *Site administration > Notifications*.

Cron has to run. The first scan takes place in the following night, or when you choose *Scan now*.

## First steps

1. Open *Site administration > Server > Site Guardian* and choose *Scan now*.
2. *Rights*: read the list and accept it. From then on, you get a message about new far-reaching rights.
3. *Files*: open the previews and run the cleanups you agree with.
4. *Courses*: add the recommended policies, change them to fit your rules, open the preview of each one and switch it on.

Before the first deletion, make sure that you have a backup of the database and of the files of the site, and that your rules about
keeping records allow it. **A course that was deleted by this plugin comes back only from its backup, and this backup has no work or
grades of learners.**

### Capabilities

| Capability | Allows | Given to |
| --- | --- | --- |
| `tool/siteguardian:view` | See the dashboard, including names of people with far-reaching rights | Managers |
| `tool/siteguardian:managepolicies` | Create and change policies, protect courses, accept the list of rights. With `moodle/site:config`: approve the configuration | Nobody |
| `tool/siteguardian:executecleanup` | Run cleanups, switch policies on, delete, take away roles | Nobody |
| `tool/siteguardian:manageintegrations` | Create and delete the token for monitoring, send a test message | Nobody |
| `tool/siteguardian:useai` | Ask the AI provider | Nobody |

Site administrators have all of them. The dashboard is in the site administration under *Server*. People who are not managers also need
`moodle/site:configview` to find the link there.

## What is protected

- A preview is valid for 30 minutes, for one person and one run. A run changes only what the preview listed, and checks every item
  again.
- These courses are never archived or deleted: the site home, courses created or visited by anybody except an administrator within the last
  30 days, courses marked as *Never touch*, courses that were made visible again, and courses whose participants are used by other courses.
- Before a course is deleted, its content is backed up, its teachers get a message, and at least seven days pass (default: 14). If
  the backup fails or somebody opens the course, it stays. Only empty test courses without any participants, chosen by hand, are deleted without
  this time.
- A policy stops when the person who switched it on may no longer run cleanups.
- If many files are missing at once, the disk with the files is probably not connected. The cleanup of these entries is blocked then.
- Roles of site administrators, your own role and roles managed by other plugins cannot be taken away here.

Backups of deleted courses are kept in the file storage of Moodle or in a folder of the repository type *File system*. **Files in
the file storage of Moodle are deleted when this plugin is uninstalled.** The folders `siteguardian_archive` (moved log entries) and
`siteguardian_upgrade` (journals) in the data folder stay; delete them yourself if you no longer need them.

## Command line

Run from the folder of Moodle, as the user of the web server. All scripts explain their options with `--help` and can print JSON.

| Command | Does |
| --- | --- |
| `audit.php` | Scans the site. With `--strict` for pipelines |
| `upgrade_check.php` | Checks plugins, tables and the server for a version of Moodle |
| `orchestrate_upgrade.php` | Does the upgrade: checks, waiting for tasks, upgrade, checks again |
| `config_snapshot.php` | Exports, compares and approves the configuration |
| `policies.php` | Exports and imports policies |
| `cleanup.php` | Runs a cleanup, with `--dry-run` as a preview |
| `archive_logs.php` | Moves old log entries into checked files |
| `sanitize_for_staging.php` | Turns a copy of the site into one for tests |
| `concurrency_forecast.php` | Learners in quizzes at the same time |
| `plugin_catalogue.php` | Dates of plugin releases for a site without access to the internet |

```bash
php admin/tool/siteguardian/cli/upgrade_check.php --target=5.3 --strict --format=github
```

From Moodle 5.1, the path starts with `public/admin/tool`. Examples, exit codes and the set-up of monitoring are in
[Site Guardian for operators](docs/OPERATIONS.md).

## Security testing

A tool with such rights has to withstand attacks itself. Besides the usual tests, the plugin has tests that attack it: wrong and
stolen tokens, prepared policy files, forged archives, names that try to give commands to a build pipeline or a chat, messages to internal
servers, a staging script on the real site, and an upgrade that breaks in the middle. They run on every change, for each supported version of Moodle.

```bash
vendor/bin/phpunit --testsuite tool_siteguardian_testsuite --filter attack
```

[SECURITY.md](https://github.com/Fliega/moodle-tool_siteguardian/blob/main/SECURITY.md#tests-that-attack-the-plugin) lists what each test tries and what protects
against it. These are automated tests by the author, not an audit by an outside company.

## Privacy

- The plugin stores who ran, approved or changed something, and whose role was taken away. The log contains ids, no names of courses or
  files. All of this can be exported and deleted with the privacy tools of Moodle.
- Results of scans contain no personal data. The list of reviewed rights is stored as keyed hashes.
- Metrics, messages and the summary for a fleet server are off at first. They contain counts, sizes and versions, no names of people.
- Moved log entries hold personal data. Requests to delete data do not reach these files, so set a time after which they are deleted.
- The end of a log goes to the AI provider only after a click, and only if the person accepted the AI policy of the site. Email and IP
  addresses, passwords, keys, phone numbers and the names of known users are removed first. **The filter cannot recognise every
  name.** Use a provider that your institution trusts with this data, or switch the function off in the settings.

## Limitations

- The risk score of plugins is based on dates and patterns in the code. It is a hint, not proof.
- The numbers about exams are the most learners that can come. Fewer usually do.
- A copy prepared for tests still holds files and texts of people, such as posts and submissions.
- Moodle does not know for sure how many web servers run it. You can set this for the check of caches and locks.
- The use of a plugin is only counted for the most common types. For others, *Not known* is shown.
- *Ready* means that a plugin declares the Moodle version. Test the upgrade on a copy of your site.
- A backup of a very large course can take longer than cron allows. The course is then not deleted.
- Storage of files outside of the server (such as object storage) works through the file system plugin of the site. Free disk space is not
  shown for it.

## License

GNU General Public License v3 or later, see [LICENSE](LICENSE). Made by [Fliega](https://github.com/Fliega). Use at your own risk.

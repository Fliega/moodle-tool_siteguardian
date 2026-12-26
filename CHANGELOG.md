# Changelog

All notable changes to this plugin are listed here. Versions follow [semantic versioning](https://semver.org/).

## 1.1.0

### Overview

- One page with the state of every area and one list of what to do next. Each entry leads to the place where it is solved
- Pages are grouped, and each one shows its open points and links to related pages

### Pipelines and version control

- `audit.php` and `upgrade_check.php` have exit codes for pipelines (`--strict`, `--fail-on-warn`) and output for GitHub and SARIF
- `policies.php` exports and imports policies. Imported ones are off until somebody approves their preview
- `config_snapshot.php` and the page *Upgrade* compare settings, roles, web services and login methods with an approved state

### Monitoring

- Metrics for Prometheus, protected by a token and, if you like, by a list of networks
- Messages to Slack, Microsoft Teams or an own program, with a signature
- Optional summary for an own server that collects the state of many sites
- Check of caches and locks
- Learners in quizzes at the same time in the next 72 hours, with a message a day before

### Upgrade and database

- `orchestrate_upgrade.php` does the upgrade in the right order and keeps the site closed if something fails
- Risk score for additional plugins, with its reasons
- Old rows of the standard log and the grade history can be moved into compressed files with checksums
- Warning about very large tables

### Copies for tests

- `sanitize_for_staging.php` replaces names, empties secrets and closes the ways out in a copy of the site

### Fixed

These points also concern 1.0.0 and 1.0.1. An update is recommended if you use policies that delete courses.

- A course that was opened after its teachers were told, or whose policy was off for a while, could later be deleted because of the old message.
  Now the old message no longer counts: a new backup, a new message and the full waiting time come first
- If the content of a course has changed since the message, a new backup is made before the course is deleted
- *Show again* works only for courses that were archived by this plugin, not for other hidden courses
- *Accept as reviewed* accepts only the rights that were shown, and administrators get their message about new rights before
- People who may only look can start a scan every 15 minutes, and see no names of files that learners have handed in

### Security

- Tests that attack the plugin, see `SECURITY.md`

## 1.0.1

- The page about the database and the page about failed tasks open quickly on sites with millions of entries in the standard log or the task log.
  They read these tables in full before.

## 1.0.0

First release.

### Files

- Space by area and by file type, on the disk and with all copies
- Cleanup of old draft files, expired items in the recycle bin and database entries without a file, with a preview first
- List of very large files, and a message to the teachers of the course

### Courses

- Policies that archive, announce and delete old courses, and that remove old course backups
- Backup without data of learners, message to teachers and at least seven days before a course is deleted
- List of empty and test courses that can be archived or deleted by hand

### Upgrade and database

- Additional plugins with their use, the Moodle versions they declare, waiting updates and differences between database and `install.xml`
- Requirements of the chosen Moodle version for this server
- Size, encoding, engine and collation of the database, and the size of the standard log
- CSV reports about plugins and about their declarations of personal data

### Failed tasks

- Same errors shown once, with a filter, a link to the log and another try
- Optional explanation by the AI provider of the site, after personal data that can be recognised is removed

### Rights

- Far-reaching rights that are new since the last review, that are not used, or that belong to everybody
- Message to site administrators about new far-reaching rights

### For administrators

- Three command line scripts, two scheduled tasks and a check in the status report
- Log of every preview and every change

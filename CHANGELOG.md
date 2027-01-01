# Changelog

All notable changes to this plugin are listed here. Versions follow [semantic versioning](https://semver.org/).

## 1.1.3 - 2027-01-01

### Changed

- Every template and stylesheet names its copyright holder and licence, as Moodle asks for. Nothing changes in use.

## 1.1.2 - 2027-01-01

### Fixed

- If the message to the teachers of an old course could not be sent, the time to object started all the same, and the course could be
  deleted without anybody knowing. The message is now tried again, and the time starts when a teacher was told
- A message to the administrators about new far-reaching rights that could not be sent was never repeated
- One policy, one log table or one message that failed ended the whole task for that night. The other parts now run, and the task still
  counts as failed
- After a failed cleanup the page referred to the server log, which had no entry. The reasons are now there, and in the output of the
  tasks and of `cleanup.php`
- Names of courses, categories and activities were cut at a "<", as in "Dosage <5 mg", in lists, previews and mails. A role named
  "Help & support" showed as "Help &amp; support" in the preview for taking away roles
- Deleting a policy or showing a course again that somebody else had just handled ended in an error of the database
- After a click that changed something, the buttons worked again before the new page was there, so that a second click did it twice
- A server that did not answer left a button blocked for ever, and a lost connection showed a technical or an empty message
- *Copy* failed with an error on sites without https. The text is now marked instead
- A search that the browser had kept after loading the page again was not applied to the list
- After a new login, the choice of the version for the upgrade led to the overview
- "1 files", "1 tasks" and similar texts

## 1.1.1 - 2026-12-26

### Fixed

- A plugin with a syntax error, or with a folder that the web server may not open, ended the nightly scan: the parts after it did not
  run, no message was sent, and the page kept old results without saying so
- A single part of the scan that fails every night is now reported as old on the overview, in the status check and in the metrics.
  Before, only the check of files counted
- A part of the scan that has never succeeded was not mentioned anywhere, and without the check of files the page said for ever that the
  first scan is still to come. One day after its first attempt, such a part is now named on the overview, in the status check and in messages
- *Scan now* stopped at the first part that failed. The other parts now run, and the error is shown at the end
- A task queue around its limit sent "New" and "Solved" in turns every five minutes. It now counts as solved after one hour below the
  limit
- Copies for tests kept some data of people: phone numbers and texts of sent text messages, private messages and logs from before
  Moodle 3.5, the simple search index, authors of files, addresses in badges and PayPal payments, notes on data requests and policies,
  addresses of private calendars, passwords in presets of settings, notes of teachers about learners, the reasons of exceptions for
  quizzes, assignments and lessons (these can be about health) and of course requests, conditions of custom reports, and the contacts in
  the settings. The script also names the folders with old sessions and deleted files, which a copy does not need. If you use a copy that an earlier version has prepared, run
  `sanitize_for_staging.php` on it again. *Copies for tests* in the operations guide lists what stays
- After a right was taken away or a missing file was found again, the next new one was not reported, because the lower number was
  not remembered
- The forecast for exams left out groups for which only the end or only the beginning of a quiz was changed, or whose end was removed
- Names of policies such as "p<0.05" were cut when a policy was saved. `policies.php --import` accepts every name that the form accepts;
  before, one such name kept the whole file from being imported
- The name of a policy from an imported file was put into the title of a dialogue as HTML, so markup in such a file could run a script
  in the browser of the administrator who opened its preview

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

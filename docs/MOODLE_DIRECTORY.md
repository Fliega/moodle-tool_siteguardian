# Listing for the Moodle plugins directory

## Name

Site Guardian

## Short summary

Moodle admin tool for site health: free disk space, retire old courses, check plugins and settings before an upgrade, forecast exam load, review rights and failed tasks, and send metrics to Prometheus. For Moodle 4.5 to 5.3.

## Description

Site Guardian is an admin tool for Moodle sites that have been running for years. Every night it checks files, courses, plugins, settings, the database, caches, scheduled tasks and roles. The overview shows the state of every area and one list of next steps, the most urgent first. Each entry says why it matters and leads to the page where it is solved. You decide what happens: nothing is deleted without a preview.

### Questions it answers

- The disk is filling up. Which files take the space, and which of them does nobody need?
- Hundreds of courses ended long ago. Which ones can be hidden or deleted, and who should be told first?
- An upgrade is coming. Which additional plugins are still used, and which are not ready for the new version?
- Cron reports hundreds of failures. How many different problems are behind them?
- Who has manager rights on this site, and do these people still log in?
- Which settings were changed since we last checked them?
- How many learners will be in quizzes at the same time this week?

### Free disk space

The Files page shows space by area and file type. After a preview, you can remove draft files that were left behind, expired items in the recycle bin, and database entries whose file is gone. Very large files in activities are listed too, and one click sends their teachers a message.

Policies for course backups decide how many backups of each course stay and for how long. They cover automated backups and those teachers made themselves.

### Course retention in steps

A policy looks at the category, end date, last visit, creation date and number of enrolments of a course. It then does one of three things:

1. Archive: the course is hidden and tagged.
2. Tell teachers: they get a message with the planned date.
3. Delete: the content is backed up, teachers are told, and at least seven days pass. If anyone opens the course in this time, it stays.

Suggested policies can be added with one click. They stay off until you have seen the preview and switched them on.

Please note: the backup made before a deletion contains the course content, but no work, grades or other data of learners. Check your institution's rules on keeping records before you switch on a deletion policy.

### Upgrade check and configuration

For each additional plugin, you see how often it is used, which Moodle versions its developers declare, whether an update is waiting, and whether its database tables differ from its definition. The page also compares your server with the requirements of the Moodle version you choose. Both reports, one on plugins and one on their privacy declarations, can be downloaded as CSV files.

You can approve the present configuration once. After that, the page lists settings, roles, web services and login methods that differ from it. It also shows whether caches and locks are slow or not shared by all servers, and how large the database and its log have become.

### Exam load

The Exams page shows how many learners can be in quizzes at the same time in the next 72 hours. If a time is above the limit you set, administrators get a message a day before. The number is the highest possible one; usually fewer learners come.

### For server administrators

Command line scripts cover the work around an upgrade and the operation of a site:

- Check a site in a build pipeline, with exit codes and results as SARIF, GitHub annotations or JSON
- Do an upgrade in the right order: checks, waiting for running tasks, maintenance mode, upgrade, checks again. If a check after the upgrade fails, the site stays closed
- Move old log entries into compressed files with checksums
- Turn a copy of the site into one for tests: names, addresses, passwords and keys are removed and outgoing mail is switched off. Files and texts of people, such as forum posts, stay in the copy
- Export and import policies. Imported ones stay off until somebody approves them

Metrics for Prometheus and messages to Slack, Microsoft Teams or an own program are available and switched off at first.

### Security

The metrics address needs a token. Messages are signed and are not sent to internal addresses. The repository contains automated tests that attack the plugin, for example with stolen tokens, prepared policy files and forged archives; SECURITY.md lists them. They are tests by the author, not an audit by an outside company.

### Failed tasks and rights

Repeated errors of scheduled and ad hoc tasks are combined into one entry with a count and a button to try again. Passwords, addresses and names of known users are masked in the list.

The Rights page lists people with far-reaching capabilities for the whole site or a category, marks what is new since your last review, and shows who has not logged in for 90 days. Site administrators get a message when somebody receives such rights.

### Who can use it

Managers can open the dashboard by default, but change nothing. Three more capabilities allow changing policies, running cleanups and using the AI explanation. Only site administrators have them until you give them to a role. Teachers and students never see the plugin, except for messages about their own courses.

### Privacy and GDPR

The plugin works on your own server and needs no account or external service. If you switch on metrics or messages, they contain counts, sizes and versions, but no names of people. It stores user ids only: who ran, approved or changed something, and whose role was removed. For the Rights page, it reads names, user names, roles and last visits from Moodle, but keeps no copy; the reviewed list is saved as keyed hashes. It implements the Moodle Privacy API, so stored data can be exported and deleted.

AI is optional, and everything else works without it. If an administrator has set up a provider under Site administration > AI, where its address and key are entered too, a person with the right capability can ask it to explain a failed task. Without a provider, the button does not appear. Only the end of that log is sent, after a click and after accepting the AI policy. Email and IP addresses, passwords, keys and names of known users are removed first, but a filter cannot recognise every name. Suggestions are only displayed, never carried out. The function can be switched off.

### Getting started

1. Install the plugin and make sure that cron runs.
2. Open Site administration > Server > Site Guardian and choose Scan now.
3. On the Rights page, check the list and accept it.
4. On the Files page, open a preview and run the cleanups you agree with.
5. On the Courses page, add the suggested policies, adapt them and preview each one before you switch it on.

### Good to know

- Make a backup of the database and the files of your site before the first deletion.
- Archived backups in Moodle's own file storage are removed when the plugin is uninstalled. They can be kept in a File system repository instead.
- Tested on PostgreSQL and MariaDB with Moodle 4.5 to 5.3.
- Site Guardian is made by an independent developer and is not connected to other products with a similar name.

Use at your own risk.

## Tags

course retention, site cleanup, disk space, upgrade check, configuration drift, exam load, monitoring, role audit

## Screenshots

| File | Alternative text |
| --- | --- |
| `docs/screenshots/overview.png` | Overview with ten key figures, each with its state, and the list of next steps |
| `docs/screenshots/upgrade.png` | Upgrade page with open points, the result of the last upgrade and the requirements of the server |
| `docs/screenshots/exams.png` | Chart of expected learners in quizzes over 72 hours, with three hours above the limit |
| `docs/screenshots/monitoring.png` | Monitoring page with the address for Prometheus and its token |
| `docs/screenshots/files.png` | Files page with the space in use and the list of cleanups with a preview button |
| `docs/screenshots/courses.png` | Courses page with retention policies for backups and old courses, each switched on or off |

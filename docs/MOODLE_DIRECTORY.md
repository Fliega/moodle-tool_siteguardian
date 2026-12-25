# Listing for the Moodle plugins directory

## Name

Site Guardian

## Short summary

Moodle admin tool for site cleanup: find old draft files, course backups and unused courses, set course retention policies, check plugins before an upgrade, and review failed tasks and manager rights. For Moodle 4.5 to 5.3.

## Description

Site Guardian is an admin tool for Moodle sites that have been running for years. Every night it checks files, courses, plugins, scheduled tasks and roles, and shows the result on one page in the site administration. You decide what happens next: nothing is deleted without a preview.

### Questions it answers

- The disk is filling up. Which files take the space, and which of them does nobody need?
- Hundreds of courses ended long ago. Which ones can be hidden or deleted, and who should be told first?
- An upgrade is coming. Which additional plugins are still used, and which are not ready for the new version?
- Cron reports hundreds of failures. How many different problems are behind them?
- Who has manager rights on this site, and do these people still log in?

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

### Upgrade check

For each additional plugin, you see how often it is used, which Moodle versions its developers declare, whether an update is waiting, and whether its database tables differ from its definition. The page also compares your server with the requirements of the Moodle version you choose. Both reports, one on plugins and one on their privacy declarations, can be downloaded as CSV files.

### Failed tasks and rights

Repeated errors of scheduled and ad hoc tasks are combined into one entry with a count and a button to try again. Passwords, addresses and names of known users are masked in the list.

The Rights page lists people with far-reaching capabilities for the whole site or a category, marks what is new since your last review, and shows who has not logged in for 90 days. Site administrators get a message when somebody receives such rights.

### Who can use it

Managers can open the dashboard by default, but change nothing. Three more capabilities allow changing policies, running cleanups and using the AI explanation. Only site administrators have them until you give them to a role. Teachers and students never see the plugin, except for messages about their own courses.

### Privacy and GDPR

The plugin works on your own server and needs no account or external service. It stores user ids only: who ran, approved or changed something, and whose role was removed. For the Rights page, it reads names, user names, roles and last visits from Moodle, but keeps no copy; the reviewed list is saved as keyed hashes. It implements the Moodle Privacy API, so stored data can be exported and deleted.

AI is optional, and everything else works without it. If an administrator has set up a provider under Site administration > AI, where its address and key are entered too, a person with the right capability can ask it to explain a failed task. Without a provider, the button does not appear. Only the end of that log is sent, after a click and after accepting the AI policy. Email and IP addresses, passwords, keys and names of known users are removed first, but a filter cannot recognise every name. Suggestions are only displayed, never carried out. The function can be switched off.

### Getting started

1. Install the plugin and make sure that cron runs.
2. Open Site administration > Server > Site Guardian and choose Scan now.
3. On the Rights page, check the list and accept it.
4. On the Files page, open a preview and run the cleanups you agree with.
5. On the Courses page, add the suggested policies, adapt them and preview each one before you switch it on.

Three command line scripts give the same results as text or JSON, for example for monitoring.

### Good to know

- Make a backup of the database and the files of your site before the first deletion.
- Archived backups in Moodle's own file storage are removed when the plugin is uninstalled. They can be kept in a File system repository instead.
- Tested on PostgreSQL and MariaDB with Moodle 4.5 to 5.3.
- Site Guardian is made by an independent developer and is not connected to other products with a similar name.

Use at your own risk.

## Tags

course retention, site cleanup, disk space, course backups, upgrade check, failed tasks, role audit, data retention

## Screenshots

| File | Alternative text |
| --- | --- |
| `docs/screenshots/files.png` | Site Guardian dashboard with four key figures, disk usage and the list of cleanups with a preview button |
| `docs/screenshots/courses.png` | Courses page with retention policies for backups and old courses, each switched on or off |

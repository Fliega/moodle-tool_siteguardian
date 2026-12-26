# Site Guardian for Moodle

An admin tool that shows what takes up space on a Moodle site, retires old courses step by step, and checks plugins, tasks and
rights. Nothing is deleted without a preview.

[![CI](https://github.com/Fliega/moodle-tool_siteguardian/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/Fliega/moodle-tool_siteguardian/actions/workflows/ci.yml)
[![Release](https://img.shields.io/github/v/release/Fliega/moodle-tool_siteguardian?label=release)](https://github.com/Fliega/moodle-tool_siteguardian/releases)
![Moodle 4.5 to 5.3](https://img.shields.io/badge/Moodle-4.5%20to%205.3-f98012)
[![License: GPL v3 or later](https://img.shields.io/badge/license-GPL--3.0--or--later-blue)](LICENSE)

[Features](#features) · [Compatibility](#compatibility) · [Installation](#installation) · [First steps](#first-steps) ·
[What is protected](#what-is-protected) · [Command line](#command-line) · [Privacy](#privacy) · [Changelog](CHANGELOG.md) ·
[Support](SUPPORT.md)

![Dashboard with key figures and the tab about files](docs/screenshots/files.png)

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

### Courses

- Policies for old courses: archive (hide and tag), tell teachers, delete. Conditions are the category, the end date, the last visit or
  the creation, and the number of enrolments
- Policies for course backups, both automated ones and those teachers made in the course: how many to keep, and how long
- Recommended policies that can be added with one click. They are switched off at first
- Empty and test courses in one list

### Upgrade and database

- Every additional plugin with its use on this site, the Moodle versions it declares, and waiting updates
- Differences between the database and the `install.xml` files of these plugins
- Requirements of a Moodle version you want to move to
- Size of the database and its largest tables, encoding, engine, collation, and the size of the standard log

### Failed tasks

- The same error is shown once with the number of failures. A failed task can be started again
- If an AI provider is set up in Moodle, it can explain the error and suggest steps. Suggestions are only shown, never carried out

### Rights

- Roles for the whole site or for categories with far-reaching capabilities, such as managing users or roles
- What is new since the last review, and which of these people no longer log in
- Roles of all users or of guests with such capabilities

![Policies for old courses and backups](docs/screenshots/courses.png)

## Compatibility

| Moodle | PHP | Databases |
| --- | --- | --- |
| 4.5 LTS to 5.3 LTS | 8.1 to 8.4, as Moodle requires | PostgreSQL, MariaDB, MySQL |

On other databases, everything except the check of the database itself is available. It has not been tested there.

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
| `tool/siteguardian:managepolicies` | Create and change policies, protect courses, accept the list of rights | Nobody |
| `tool/siteguardian:executecleanup` | Run cleanups, switch policies on, delete, take away roles | Nobody |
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
the file storage of Moodle are deleted when this plugin is uninstalled.**

## Command line

Run from the folder of Moodle, as the user of the web server. All scripts explain their options with `--help` and can print JSON.

```bash
php admin/tool/siteguardian/cli/audit.php
php admin/tool/siteguardian/cli/cleanup.php --policy=orphaned_drafts --dry-run
php admin/tool/siteguardian/cli/upgrade_check.php --target=5.3
```

From Moodle 5.1, the path starts with `public/admin/tool`.

## Privacy

- The plugin stores who ran, approved or changed something, and whose role was taken away. The log contains ids, no names of courses or
  files. All of this can be exported and deleted with the privacy tools of Moodle.
- Results of scans contain no personal data. The list of reviewed rights is stored as keyed hashes.
- The end of a log goes to the AI provider only after a click, and only if the person accepted the AI policy of the site. Email and IP
  addresses, passwords, keys, phone numbers and the names of known users are removed first. **The filter cannot recognise every
  name.** Use a provider that your institution trusts with this data, or switch the function off in the settings.

## Tested with

With 1.5 million entries in the standard log, the size of the log was determined in 6 ms; a full count took 445 ms.
Above 100,000 entries this number comes from the ids and is approximate. Finding repeated failures among 600,000 task
log entries took 235 ms.

Moodle 5.3, PostgreSQL 17, generated data on a development machine, one run. Times on other servers will differ.

## Limitations

- The use of a plugin is only counted for the most common types. For others, *Not known* is shown.
- *Ready* means that a plugin declares the Moodle version. Test the upgrade on a copy of your site.
- A backup of a very large course can take longer than cron allows. The course is then not deleted.
- Storage of files outside of the server (such as object storage) works through the file system plugin of the site. Free disk space is not
  shown for it.

## License

GNU General Public License v3 or later, see [LICENSE](LICENSE). Made by [Fliega](https://github.com/Fliega). Use at your own risk.

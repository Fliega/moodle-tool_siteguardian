# Changelog

All notable changes to this plugin are listed here. Versions follow [semantic versioning](https://semver.org/).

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

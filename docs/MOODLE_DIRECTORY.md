# Listing for the Moodle Marketplace

## Name

Site Guardian

## Short summary

Moodle admin tool for site health: find what fills the disk, archive or delete old courses safely, check plugins before an upgrade, see failed tasks, exam load and risky rights in one list. For Moodle 4.5 to 5.3.

## Description

"The disk is full."

"With what?"

"Old backups, I think. And some courses from 2019. Can we delete them?"

"Does anybody still use them?"

Silence.

If you look after a Moodle site, you have had this conversation. Site Guardian gives you the answers before somebody asks. It is a tool for administrators. Every night it goes through files, courses, plugins, settings, scheduled tasks and rights, and in the morning you find one list under Site administration > Server. The most urgent thing is at the top, with the reason and a link to the page where you solve it.

Looking changes nothing. It cleans up only when you say so, after a preview.

**How an old course leaves**

Take a course that ended on 30 June 2024, with the policies the plugin suggests. At the end of December 2024 it is hidden. A year later its teachers get a message, and a backup of the content is made. At the end of June 2026, two years after the end, it is deleted. If anybody except an administrator opens it after the message, it stays. If the backup fails, it stays too.

There are always at least seven days between the message and the deletion, normally 14. All these policies are switched off when you add them, and you see which courses they would touch before you switch one on.

**Read this before you delete anything**

A deleted course comes back only from its backup, and this backup has no work and no grades of students. Check how long you have to keep such records. Have your own backup of database and files first. And if you uninstall the plugin, backups it kept in the file storage of Moodle go with it. You can keep them in a folder of a File system repository instead.

**Other mornings**

Before an upgrade, it lists every additional plugin: is it used, does it say it supports the new version, do its tables look right? "Ready" means only that the developer says so. Try the upgrade on a copy.

When cron reports hundreds of failures, the same error is shown once, with a number. Often there are only two or three real problems.

It also shows who can take over the site, what is new there since you last looked, and how many students could be in quizzes at the same time in the next 72 hours. The last figure is the highest possible one. Usually fewer come.

**On the command line**

There are scripts to check a site before an upgrade, to do the upgrade in the right order, and to turn a copy into a test site without names, passwords and outgoing mail. Texts and files of people stay in such a copy, so it is still confidential.

**Will the scan slow down the site?**

On my development machine, a site with 5000 courses and a million log entries took about 5 seconds. These were generated data. I have not tried it with several web servers or with files in object storage, and only in Chrome.

**First morning**

Install the plugin, check that cron runs, open the page and choose Scan now. Start with the list of rights and accept it if it is correct. Then look at the files, and leave the courses for last. The tool stands alone and needs no other plugin. Managers can look at it, but only site administrators can change something until you give the right to others.

It has nothing to do with other products that have a similar name.

**What it knows about people**

It stores the ids of those who ran or approved something and of those whose role was taken away. The Privacy API exports and deletes this. Figures for Prometheus and messages to Slack or Teams are off at first and contain no names.

An AI provider, if your site has one, can explain a failed task. The end of the log is then sent, only after a click. Addresses, passwords and known names are taken out before, but no filter finds every name. I have not tried this with a real provider.

## Pictures

The first picture is the header drawing of the README as a still PNG. The others are screenshots of a running Moodle, in this order:

1. Site Guardian. A list of four things that need attention, the most urgent first: a cache store that does not answer, new far-reaching rights, failing tasks, and space to free. The last one leads to a preview in which nothing has been deleted yet.
2. The overview for administrators: ten tiles about upgrade, database, cache, tasks, files and rights, and which of them need attention.
3. The upgrade page: whether the server and the plugins are ready for a Moodle version, and which points to look at first.
4. How many learners will take a quiz at the same time in the next days. The hours above the limit are orange.
5. Rules for old courses: keep one backup, hide, tell the teachers, or delete after a time. Each rule has a preview and is off at first.
6. The clean-up page for files: old drafts, the recycle bin and course backups, with the space that could be freed.

## Tags

course retention, site cleanup, disk space, upgrade check, configuration drift, exam load, monitoring, role audit

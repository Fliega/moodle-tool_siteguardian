# Test plan

Tester: ______  Date: ______  Version: ______  Browser: ______  Site: ______

Tick the boxes in your own copy. "Auto" names the automatic test that covers the case as well.

## Setup

- Moodle 4.5 to 5.3 with PostgreSQL or MariaDB. Debugging level DEVELOPER, as the script below needs it.
- **Never on a production system.** The cases delete courses, take away rights and change settings.
- A mail catcher such as Mailpit in `$CFG->smtphosts`, to read the messages to teachers.
- For the messages to a chat: an `https` address that you can watch and that can answer with errors. A local receiver needs a certificate
  that PHP trusts (`curl.cainfo`), and its network has to be taken out of the blocked hosts (*HTTP security*).
- People: a site administrator, a manager without extra rights, a teacher, a student.

From the Moodle root (from Moodle 5.1 on, the path starts with `public/admin`):

```bash
php admin/tool/siteguardian/tests/fixtures/real_site.php --learners=300 --logs=1000000 --failures=30000 --password=...
```

`--remove` takes everything away again.

## Test data

| What | Name | For |
|---|---|---|
| Course with 300 learners | "Exam A & B: p<0.05" (`sgrealexam`), group "More time" with 10 of them | exam times |
| Quiz "Main exam" | opens in 2 hours, closes in 4 | busy time |
| Quiz "Morning exam" | closed 3 hours ago, the group has one hour more | times of a group |
| Six courses that ended 900 days ago | `Chemistry 1: "old" & unused` to `Chemistry 6 ...`, teacher Erika Old | policies |
| Draft of 2 MB, 30 days old | `draft.bin` of the administrator | clean up |
| 30,000 failed tasks | 50 different messages with mail addresses | grouping, hidden addresses |
| 1,000,000 rows in the standard log | | size of the database |

## Automatic tests

| What | Command | Passed when |
|---|---|---|
| Unit tests | `vendor/bin/phpunit --testsuite tool_siteguardian_testsuite` | no failures |
| One test | `vendor/bin/phpunit --filter test_alerts_do_not_flood` | OK |
| Browser | `php admin/tool/behat/cli/run.php --tags=@tool_siteguardian` | 20 scenarios passed |
| Scripts of the pages | `node --test 'tests/js/*.test.mjs'` in the folder of the plugin, Node.js 22.15 or later, no Moodle needed | no failures |
| Code | `moodle-plugin-ci phpcs --max-warnings 0`, also `phplint`, `phpmd`, `phpdoc`, `validate`, `savepoints`, `mustache`, `grunt` | no error, no warning |

Where to look first: `tests/lifecycle` has policies, notices, deletions and nights that stop half way, `tests/attack` has rights, connections to
other servers and upgrades, `tests/js` has the buttons with a server that refuses, hangs or has ended the login, and
`tests/behat/journeys.feature` has two administrators at work and a login that ends.

## Short round

- [ ] TP-01 *Site administration > Server > Site Guardian* opens. Press *Scan now*: the button counts to 8, then the page loads again.
- [ ] TP-02 Open every tab at a width of 390 pixels. Nothing is wider than the page.
- [ ] TP-03 On a site without the test data, the overview has no entry with *Act now*.
- [ ] TP-04 With the test data, *Exams* shows 300 learners two hours from now, and 10 in the present hour.
- [ ] TP-05 *Clean up > Files*: preview the old drafts, run it. 1.9 MB are freed, the entry is in the log.
- [ ] TP-06 *Clean up > Courses*: add a policy "Hide p<0.05" for courses that ended 400 days ago. Its name is kept in full.
- [ ] TP-07 Preview it. The six Chemistry courses are listed, no other. Close without switching on: no course changed.
- [ ] TP-08 *Operation*: one failed task with its count. The mail address in the message is replaced by `[EMAIL]`.
- [ ] TP-09 *Reports > System status* has the line of Site Guardian and leads to the dashboard.
- [ ] TP-10 As the manager: all tabs can be read, no button to clean up, to approve or to create a token works.
- [ ] TP-11 As the teacher and as the student: the address of the dashboard is refused.
- [ ] TP-12 `php admin/tool/siteguardian/cli/audit.php --cached --strict; echo $?` prints the same findings as the page.

## A cause, its finding, and its end

Make the cause, press *Scan now*, look for the finding, take the cause away, scan again. The finding has to be gone.

- [ ] TP-20 Move one file out of `filedir`: *Entries without a file*. Move it back. (Auto: `storage_scanner_test`)
- [ ] TP-21 Allow `moodle/user:loginas` for the role *Authenticated user*: far-reaching rights for all, as an error.
- [ ] TP-22 Accept the list of rights, then make a student manager of a category: one new right. Accept it, set the last visit of the
  student back by 200 days: one unused right. (Auto: `security_scanner_test`)
- [ ] TP-23 Approve the configuration, then change *Maximum uploaded file size*: one changed setting. Change it back: none.
- [ ] TP-24 The same with `moodle/site:config` for course creators: an error on *Rights*. (Auto: `config_drift_test`)
- [ ] TP-25 Set the limit of waiting tasks to 5 and let more wait: *Tasks are waiting*. Run cron: gone after the queue is empty.
- [ ] TP-26 Set `timestarted` of a scheduled task to two days ago: a task that never finished.
- [ ] TP-27 Give one definition a Redis store that refuses, one with an unknown name, and one that accepts and never answers. Each is
  *does not answer*, and the scan takes no more than 5 seconds longer. (Auto: `cache_scanner_test`)
- [ ] TP-28 In *Morning exam*, change only the end, only the beginning, or remove the end for the group. The group is counted
  each time. (Auto: `exam_forecast_test::test_group_with_one_other_time`)
- [ ] TP-29 Set `timecreated` of the last `upgrade` row in `tool_siteguardian_snapshots` back by 4 days and purge the caches. *The nightly
  scan does not run* appears, although the other parts are new. (Auto: `dashboard_test::test_one_old_part_is_noticed`)

## A part of the scan fails

- [ ] TP-30 Install a small plugin, then put a syntax error into its `classes/privacy/provider.php`. Run the nightly scan. All eight parts
  end, and the plugin is in the list. (Auto: `plugin_scanner_test::test_privacy`)
- [ ] TP-31 Put a folder with the rights 0700 of another user into that plugin and run the scan as the user of the web server. The same.
- [ ] TP-32 Start *Scan now* in two windows at once. Both end without an error.
- [ ] TP-33 Take away the right to write to the data folder. Moodle itself refuses every page. Give the right back: the page opens
  again with the results of before.
- [ ] TP-34 Make the part `upgrade` fail on a new site before its first scan. In the first night nothing is said about it. A day later, the overview and
  *System status* name the part. The same with `storage`: the overview opens and does not promise a first scan. (Auto:
  `test_part_that_never_succeeded`)
- [ ] TP-35 Change one byte of a file in `siteguardian_archive`, then run the task *archive_logs*. It fails and names the table, and the rows
  of the other table are moved all the same. (Auto: `interrupted_test::test_log_tables_are_independent`)
- [ ] TP-36 Switch on two policies and damage one (`actionstage` = `compress` in `tool_siteguardian_policies`). Run *lifecycle_enforcer*. The task
  fails, its log names the damaged policy, and the other policy has done its work. (Auto: `interrupted_test::test_one_broken_policy`)

## Messages to a chat or a program

- [ ] TP-40 With format JSON and without a secret: *a signing secret has to be set first*, nothing is sent.
- [ ] TP-41 Send a test message. Compute the signature as described in `OPERATIONS.md`. It is the same.
- [ ] TP-42 Two runs of the task *send_alerts* after one new problem: one message, not two.
- [ ] TP-43 The receiver answers 500, redirects, or does not answer: the task ends within 15 seconds, the overview shows *Messages are not
  delivered*, and the next run after the repair sends the message.
- [ ] TP-44 Let the queue go above and below its limit every five minutes for an hour. One *New*, no more. An hour after the last time,
  one *Solved*. (Auto: `outgoing_test::test_queue_around_the_limit`)
- [ ] TP-45 Two files are missing, one is found, another goes missing. The last one is reported. (Auto:
  `outgoing_test::test_lower_number_is_kept`)
- [ ] TP-46 Search the message, the log of Moodle and the table `config_plugins` for the address and the secret: only encrypted.
- [ ] TP-47 Make somebody a manager and delete the row `rolealert` in `message_providers`, then run the nightly scan. Nobody gets a mail, but
  the chat hears of the new right. Put the row back: the mail comes with the next scan, once. (Auto:
  `interrupted_test::test_failed_message_about_rights`)

## Old courses

- [ ] TP-50 Three policies for courses that ended 400, 500 and 600 days ago: archive, tell teachers, delete. Switch them on and run the task
  *lifecycle_enforcer*. The six courses are hidden, on the next run a backup is made, and Erika gets one mail for each course with the
  name and the date. Nothing is deleted before that date.
- [ ] TP-51 Erika opens the first course, and an administrator makes the second visible again. Set `timedue` and `timenotified` back by
  31 days and run the task. These two stay, the others are deleted, and each has a backup under *Backups of deleted courses*.
- [ ] TP-52 Restore one of the backups. The content is there, work of learners is not.
- [ ] TP-53 Switch a policy on, then take the right `executecleanup` from the person. The policy has stopped. (Auto: `deletion_test`)
- [ ] TP-54 Open a policy and save it without a change. Its row in the table is the same.
- [ ] TP-55 Import a policy with the name `<img src=x onerror=alert(1)>` and open its preview. The title shows the text, nothing runs.
  (Auto: `courses.feature`)
- [ ] TP-56 Name a policy "Hide p<0.05", export with `policies.php --export`, delete it and import the file. It is there again under the same name and switched
  off. (Auto: `test_names_of_the_form`)
- [ ] TP-57 Delete the row `coursenotice` in `message_providers` and let a policy tell the teachers of "Chemistry 1". The task *export_course* fails,
  the course gets no date for its deletion, and there is no pile of backups after three attempts. Put the row back and run cron: Erika gets her mail,
  and the 14 days start now. (Auto: `interrupted_test::test_nobody_could_be_told`)
- [ ] TP-58 Archive two test courses at once while somebody else deletes one of them. The page says how many failed, and the error log of the
  web server says which and why. `cleanup.php` prints the reason itself. (Auto: `interrupted_test::test_reason_of_a_failure`)
- [ ] TP-59 A course named "Copy of Dosage <5 mg & more": the full name is in the preview, in the list, on *Exams* and in the mail to its
  teachers. (Auto: `text_test`, `journeys.feature`)

## Rights

- [ ] TP-60 Without rights, call each web service by hand. All are refused. (Auto: `external_test::test_capabilities`)
- [ ] TP-61 `export.php?report=config` as a manager: refused. As an administrator: search the file for the password of the mail
  server. It is not in there.
- [ ] TP-62 An export without `sesskey`: refused.
- [ ] TP-63 `metrics.php`: 404 while it is off, 401 without a token, with a wrong one and with the token in the address, 200 with the
  header. After the token is deleted: 404. (Auto: `metrics_endpoint_test`)
- [ ] TP-64 End the session in a second window and press *Scan now*. The login page opens.
- [ ] TP-65 With a role that has only `tool/siteguardian:view`, search the source of all tabs for the data folder, for the address of the chat
  and for a mail address from a failed task. None is there. (Auto: `rights_test::test_only_looking`)
- [ ] TP-66 End the session in a second window, choose a version on *Upgrade*, press *Check* and log in. *Upgrade* opens again, not the
  overview. (Auto: `journeys.feature`)

## Two people, slow servers

- [ ] TP-80 Open *Courses* in two windows. Delete a policy in one, then in the other: it is gone, without an error. Switch on a policy that is
  deleted in the other window: "This does not exist any more." The same with *Make visible*. (Auto: `rights_test`, `journeys.feature`)
- [ ] TP-81 Confirm a cleanup with a double click, and click again while the page loads. The log has one entry. (Auto: `cleanup.test.mjs`)
- [ ] TP-82 Stop the web server and press *Preview*. A sentence says that the server did not answer, and the button works again after the
  start of the server. (Auto: `cleanup.test.mjs`)
- [ ] TP-83 Let the server accept the request and never answer. After ten minutes for scans and cleanups, and two for everything else, the
  same sentence appears. (Auto: `cleanup.test.mjs`)
- [ ] TP-84 Open *Monitoring* without `https` and press *Copy*. The text is marked and can be copied with the keyboard. (Auto:
  `journeys.feature`)
- [ ] TP-85 Search for "quiz" on *Tasks* and load the page again. If the browser keeps the word, the list is still filtered. (Auto:
  `cleanup.test.mjs`)

## Command line

- [ ] TP-70 Every script with `--help` ends with 0, and with `--nonsense` not with 0.
- [ ] TP-71 `audit.php --strict --nonsense` and `upgrade_check.php --strict --target=9.9` end with 3.
- [ ] TP-72 Export the configuration and compare with the file: no differences. A broken file: code 3.
- [ ] TP-73 `sanitize_for_staging.php` on the real address: "Nothing was changed", code 3.
- [ ] TP-74 On a copy of the database with an own address and data folder, after 10 minutes without use: first `--dry-run`, then
  `--confirm-non-prod`. No name and no mail address of a person is left in the table `user`, and no session. Passwords of services
  are empty. Search a dump of the copy for the phone number and the mail address of a person who got a text message: no result
  outside of the texts that `docs/OPERATIONS.md` names. (Auto: `staging_copy_test`)
- [ ] TP-75 `archive_logs.php --months=12 --execute`, then `--verify`. The rows are in the files, and only older ones left the table.
  (Auto: `log_archive_test`)
- [ ] TP-76 Before the cleaning, give a learner an exception in a quiz with the reason "in hospital", write a note about them, build a custom
  report with the condition "First name contains Ann", and enter a support contact and a PayPal address. After the cleaning none of
  these texts is in a dump of the database. The report opens and shows everybody, and *Support contact* is empty. (Auto:
  `staging_copy_test`)
- [ ] TP-77 Stop the script with Ctrl+C after two seconds. `noemailever` is 1 already, and the dashboard warns that the copy still holds
  the real people. Start it again: it ends with 0, and the warning is gone.
- [ ] TP-78 On the cleaned copy, log in as administrator, manager, teacher and as a learner with an open quiz attempt, all from
  `--allowlist-users`. Course, attempt, gradebook, messages, calendar, badges and the pages of the administration open. Nobody else can
  log in with the old password.
- [ ] TP-79 On the cleaned copy, post in a forum, send a message, and run cron. The mail catcher stays empty. With a proxy that notes all
  requests, only public lists are asked for (updates, H5P content types), and no private calendar, webhook or AI service.

## Real test

A site with 300 learners, 1,000,000 log entries, 200,000 file entries whose files are missing, 30,000 failed tasks and 5,000 courses that
nobody uses. The script of the setup makes the first and the failed tasks; more courses and files can be made with SQL.

1. Run the nightly scan, open every tab as administrator, manager and teacher.
2. Work through TP-20 to TP-31 one after the other.
3. Work through TP-42 to TP-44 with a receiver that fails on purpose.
4. Let the six old courses go their whole way (TP-50 to TP-52).

| Measured, version 1.1.1, 27 December 2026 | Time | Limit |
|---|---|---|
| Files (looks at 50,000 of 200,000 entries on the disk) | 1.4 s | 60 s |
| Courses | 0.1 s | 60 s |
| 41 additional plugins, their code and tables | 2.0 s | 120 s |
| Database | 0.1 s | 30 s |
| Rights, caches, configuration | 0.1 s together | 30 s |
| Failed tasks | 0.5 to 1.0 s | 30 s |
| Slowest page | 0.9 s | 3 s |
| Metrics address | 0.1 s | 1 s |
| Largest memory of the scan | 54 MB | 256 MB |
| Copy for tests: 41 additional plugins, 320 people, 100,000 rows each in messages, notifications, text messages, log, files, preferences and task log, 300,000 in the search index | 14 s, 51 MB | 10 min, 256 MB |

Moodle 5.3.2, PHP 8.3, PostgreSQL 18, everything on one computer.

## Tracing a bug

- The log of the task *Scan files, courses, plugins and rights* has one line with the time for each part, and the error of a part that
  failed.
- `audit.php --format=json` prints what the page is made of.
- *Monitoring and log > Log* has every preview and cleanup. Who added, switched or deleted a policy is in the log of the site, event *Policy
  changed*.
- Tables: `tool_siteguardian_snapshots` (results), `_policies`, `_courses` (stage of a course), `_previews`, `_auditlog`. What was sent
  last is in the setting `alertstate`, the last delivery in `lastdelivery`.
- An old number on the page: purge the caches. The last result of each part is cached.
- A report needs: version, Moodle version, database, the finding with its text, and the output of `audit.php --cached`. Remove names of
  people first.

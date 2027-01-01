<picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/hero-dark.svg"><img src="docs/images/hero-light.svg" width="100%" alt="Site Guardian. A list of four things that need attention, the most urgent first: a cache store that does not answer, new far-reaching rights, failing tasks, and space to free. The last one leads to a preview in which nothing has been deleted yet."></picture>

Every night Site Guardian goes through your Moodle site (4.5 to 5.3). In the morning there is one list: what is wrong, why it
matters, and a link to the page where you solve it. Looking changes nothing. You clean by hand after a preview, or with a
policy that you switched on after seeing its preview.

<p align="center">
<a href="https://github.com/Fliega/moodle-tool_siteguardian/releases"><img src="docs/images/button-download.svg" width="124" alt="Download"></a>
<a href="docs/reference.md#what-is-protected"><img src="docs/images/button-protected.svg" width="212" alt="What it never touches"></a>
<a href="docs/OPERATIONS.md"><img src="docs/images/button-operators.svg" width="142" alt="For operators"></a>
</p>

> [!WARNING]
> It can delete courses. Such a course comes back only from its backup, and that backup has no work or grades of learners. Have
> your own backup of database and files before the first run.

| You ask | It answers |
|---|---|
| What fills the disk? | Drafts, old backups and very large files, by area and type |
| Which courses can go? | Policies by end date, last visit and number of enrolments: archive, tell teachers, delete |
| Can we move to Moodle 5.3? | Each additional plugin, its tables, and the requirements of the server |
| Who can take over the site? | Everybody with far-reaching rights, and what is new since your last review |
| Why was nothing sent last night? | Failed tasks, with the same error shown once |
| Is Tuesday 9 am a bad time for maintenance? | The most learners that can be in quizzes, for the next 72 hours |

<details>
<summary><b>How a course is deleted</b>: backup, message to the teachers, at least seven days</summary>

<br>

Policies are off at first. When one is on, the content of the course is backed up and its teachers get a message. If the backup
fails, or somebody opens the course during that time, it stays. The time is 14 days unless you change it. Only empty test courses
without participants, chosen by hand, go without waiting.

</details>

<details>
<summary><b>On the command line</b>: checks before a deployment, upgrades, copies for tests</summary>

<br>

```sh
php admin/tool/siteguardian/cli/upgrade_check.php --target=5.3 --strict --format=github
```

Other scripts do the upgrade in the right order, or turn a copy of the site into one for tests, without names, secrets and
outgoing mail. From Moodle 5.1 the path starts with `public/`. [All commands](docs/reference.md#command-line).

</details>

<details>
<summary><b>Does anything leave the server?</b> Not unless you switch it on.</summary>

<br>

Metrics for Prometheus, messages to Slack or Teams, and a summary for your own server are off at first and hold no names of
people. An AI provider can explain a failed task, but only after a click, with a filter that
[cannot recognise every name](docs/reference.md#privacy).

</details>

**Install:** upload the [ZIP](https://github.com/Fliega/moodle-tool_siteguardian/releases) under *Site administration > Plugins >
Install plugins* (folder `admin/tool/siteguardian`, from Moodle 5.1 `public/admin/tool/siteguardian`). Then open *Site
administration > Server > Site Guardian* and choose *Scan now*.

It is made by an independent developer and has no connection to other products with a similar name.

## Quality

<details>
<summary>A site with 5,000 courses and a million log rows scanned in about 5 seconds. Not tried with several web servers or object storage.</summary>

<br>

| What | How much (version 1.1.2; the rows marked * were measured with 1.1.1) |
|---|---|
| Unit tests | 291 tests with 3,701 checks on Moodle 5.3 and 3,607 on 4.5, each with PostgreSQL and MariaDB |
| Browser tests | 20 scenarios with 268 steps in Chrome on Moodle 4.5 and 5.3, among them the accessibility of the pages |
| JavaScript tests | 36 tests, also with a server that refuses, hangs or has ended the login |
| Security | tests that [attack the plugin](SECURITY.md); pages, exports and requests as visitor, student, teacher, manager and administrator |
| Checks * | each cause was created on a running site: the message appeared, and was gone after the solution |
| Messages * | receiver that refuses, redirects, hangs or answers without end; no flood and no repetition |
| Load * | 1,000,000 log rows, 200,000 file entries, 5,000 courses, 30,000 failed tasks: scan in about 5 s with 54 MB, slowest page 0.9 s |

Also not tested: a real AI provider, and browsers other than Chrome. The security tests are by the author, not an outside audit, and
the figures come from generated data on a development machine. The [test plan](docs/TEST_PLAN.md) has all cases.

</details>

---

[Reference](docs/reference.md) | [Changes](CHANGELOG.md) | [Help](SUPPORT.md) | [Security](SECURITY.md) | [Contribute](CONTRIBUTING.md) | [GPL v3 or later](LICENSE), by [Fliega](http://fliega.com), no warranty

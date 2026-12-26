<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace tool_siteguardian\upgrade;

use tool_siteguardian\advice\finding;
use tool_siteguardian\audit\plugin_scanner;
use tool_siteguardian\integration\alerts;
use tool_siteguardian\integration\webhook;

/**
 * Leads an upgrade from the checks to the open site.
 *
 * Until the upgrade itself starts, every problem opens the site again, because nothing has changed. From then on the site opens
 * only when all checks have passed. The same command can be started again after a failure.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class orchestrator {
    /** @var int The upgrade is done, or there was nothing to do */
    public const DONE = 0;

    /** @var int Stopped before anything was changed. The site is open as before */
    public const STOPPED = 1;

    /** @var int Failed after the upgrade had started. The site stays closed */
    public const CLOSED = 4;

    /** @var array What happened so far, for the report and for the next run */
    private array $state;

    /**
     * Constructor.
     *
     * @param int $target
     * @param int $timeout
     * @param bool $backup
     * @param string[] $accepted
     * @param callable $runner
     * @param callable $log
     */
    public function __construct(
        /** @var int Branch */
        private readonly int $target,
        /** @var int Seconds to wait for running tasks */
        private readonly int $timeout,
        /** @var bool Whether the person says that there is a backup */
        private readonly bool $backup,
        /** @var string[] Rules that the person accepts */
        private readonly array $accepted,
        /** @var callable Runs a command given as a list and returns its exit code */
        private $runner,
        /** @var callable Gets the step and a message */
        private $log
    ) {
        $before = self::last();
        // An earlier run has closed the site and could not open it again. If it had also started the upgrade, the database may be
        // half finished, and then no problem of this run may open the site.
        $closedbyus = ($before['closedbyus'] ?? false) && self::is_closed();
        $this->state = [
            'target' => $target, 'started' => time(), 'step' => '', 'result' => null, 'steps' => [],
            'closedbyus' => $closedbyus, 'upgrading' => $closedbyus || moodle_needs_upgrading(false),
            'touched' => self::is_closed() && ($before['touched'] ?? false),
        ];
    }

    /**
     * Folder for the state and the journals.
     *
     * @return string
     */
    public static function folder(): string {
        return make_upload_directory('siteguardian_upgrade');
    }

    /**
     * What the last run did.
     *
     * @return array|null
     */
    public static function last(): ?array {
        global $CFG;
        $data = json_decode((string) @file_get_contents($CFG->dataroot . '/siteguardian_upgrade/state.json'), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Whether the site is closed for maintenance.
     *
     * @return bool
     */
    private static function is_closed(): bool {
        global $CFG;
        return file_exists($CFG->dataroot . '/climaintenance.html') || !empty($CFG->maintenance_enabled);
    }

    /**
     * Does the upgrade.
     *
     * @return int One of the constants of this class
     */
    public function run(): int {
        $handle = fopen(self::folder() . '/lock', 'c');
        if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
            $this->say('Another run of this script is active.');
            return self::STOPPED;
        }
        try {
            if (moodle_needs_upgrading(false)) {
                foreach (['preflight', 'drain'] as $step) {
                    $problem = $this->step($step);
                    if ($problem !== null) {
                        return $this->give_up($problem);
                    }
                }
                $this->state['touched'] = true;
                $problem = $this->step('upgrade');
            } else {
                $this->say('Code and database have the same version. Only the checks are done.');
                $problem = null;
            }
            $problem ??= $this->step('verify');
            if ($problem !== null) {
                return $this->give_up($problem);
            }
            return $this->finish();
        } catch (\Throwable $e) {
            return $this->give_up($e->getMessage());
        } finally {
            flock($handle, LOCK_UN);
        }
    }

    /**
     * Ends a run with a problem. Once the database has been touched, the site stays closed.
     *
     * @param string $problem
     * @return int
     */
    private function give_up(string $problem): int {
        return $this->state['touched'] ? $this->fail($problem) : $this->stop($problem);
    }

    /**
     * Does one step and keeps its time.
     *
     * @param string $name
     * @return string|null What went wrong
     */
    private function step(string $name): ?string {
        $start = time();
        $this->state['step'] = $name;
        $this->save();
        $this->say('Started.');
        $problem = $this->$name();
        $this->state['steps'][$name] = time() - $start;
        $this->say($problem === null ? 'Done in ' . $this->state['steps'][$name] . ' s.' : 'Failed.');
        $this->save();
        return $problem;
    }

    /**
     * Checks code, plugins, tables, requirements and the backup.
     *
     * @return string|null
     */
    private function preflight(): ?string {
        $branch = preflight::code_branch();
        if ($branch !== $this->target) {
            return 'The code on the disk is Moodle ' . plugin_scanner::branch_name($branch) . ', not '
                . plugin_scanner::branch_name($this->target) . '. Put the new code in place first.';
        }
        $found = preflight::findings($this->target, $this->accepted);
        foreach (['errors' => 'ERROR', 'warnings' => 'Warning'] as $kind => $label) {
            foreach ($found[$kind] as $finding) {
                $this->say("$label {$finding->rule}: " . $finding->message());
            }
        }
        if ($found['errors']) {
            return count($found['errors']) . ' findings stop the upgrade.';
        }
        return preflight::backup($this->backup, fn($command) => $this->command($command));
    }

    /**
     * Closes the site and waits for running tasks.
     *
     * @return string|null
     */
    private function drain(): ?string {
        if (!self::is_closed()) {
            $this->state['closedbyus'] = true;
            $this->save();
            if ($this->script('maintenance.php', '--enable') !== 0) {
                return 'The maintenance mode could not be switched on.';
            }
        }
        task_drain::ask_to_stop();
        $running = task_drain::wait($this->timeout, fn($message) => $this->say($message));
        return $running ? 'These tasks still run after ' . $this->timeout . ' s: ' . implode(', ', $running) : null;
    }

    /**
     * Runs the upgrade of Moodle.
     *
     * @return string|null
     */
    private function upgrade(): ?string {
        $code = $this->script('upgrade.php', '--non-interactive');
        return $code === 0 ? null : "The upgrade of Moodle ended with code $code.";
    }

    /**
     * Empties the caches and checks the site in a new process.
     *
     * @return string|null
     */
    private function verify(): ?string {
        if ($this->script('purge_caches.php') !== 0) {
            return 'The caches could not be emptied.';
        }
        $script = dirname(__DIR__, 2) . '/cli/orchestrate_upgrade.php';
        $target = plugin_scanner::branch_name($this->target);
        return $this->command([PHP_BINARY, $script, '--verify-only', "--target=$target"]) === 0
            ? null : 'The site did not pass the checks.';
    }

    /**
     * Opens the site.
     *
     * @return int
     */
    private function finish(): int {
        if ($this->state['closedbyus']) {
            if ($this->script('maintenance.php', '--disable') !== 0) {
                return $this->fail('The maintenance mode could not be switched off.');
            }
            $this->state['closedbyus'] = false;
        } else if (self::is_closed()) {
            $this->say('The site was already closed before this script started, so it stays closed.');
        }
        $this->state['touched'] = false;
        $this->end('done', null);
        if (isset($this->state['steps']['upgrade'])) {
            $this->notify('upgrade_done', finding::NOTICE, '');
        }
        return self::DONE;
    }

    /**
     * Stops before anything was changed, and opens the site again if this run has closed it.
     *
     * @param string $problem
     * @return int
     */
    private function stop(string $problem): int {
        $this->say($problem);
        if ($this->state['closedbyus']) {
            $this->state['closedbyus'] = $this->script('maintenance.php', '--disable') !== 0;
        }
        $this->end('stopped', $problem);
        $this->say($this->state['closedbyus']
            ? 'Nothing was changed, but the site is still closed. Run admin/cli/maintenance.php --disable.'
            : 'Nothing was changed. The site is as it was before.');
        return self::STOPPED;
    }

    /**
     * Leaves the site closed and tells how to go on.
     *
     * @param string $problem
     * @return int
     */
    private function fail(string $problem): int {
        $this->say($problem);
        $this->end('failed', $problem);
        foreach (self::rollback() as $line) {
            $this->say($line);
        }
        $this->notify('upgrade_failed', finding::ERROR, $problem);
        return self::CLOSED;
    }

    /**
     * How to go on after a failure.
     *
     * @return string[]
     */
    public static function rollback(): array {
        global $CFG;
        $database = escapeshellarg($CFG->dbname);
        $restore = $CFG->dbtype === 'pgsql'
            ? "pg_restore --clean --if-exists --no-owner -d $database backup.dump"
            : "mysql $database < backup.sql";
        return [
            'THE SITE STAYS CLOSED. Nobody can use a half finished upgrade.',
            'To go on: repair the cause (see the messages above) and run the same command again.',
            'To go back:',
            "  1. Restore the database from the backup of before the upgrade, for example: $restore",
            '  2. Put the old code back, with all additional plugins in their old versions',
            '  3. Restore the data folder if the backup has a newer state of the database than of the files',
            '  4. Run: php admin/cli/purge_caches.php',
            '  5. Run: php admin/cli/maintenance.php --disable',
            'Never put the old code on the new database.',
        ];
    }

    /**
     * Sends a message to the channel of the administrators. A failure here never changes the result.
     *
     * @param string $rule
     * @param string $level
     * @param string $problem
     */
    private function notify(string $rule, string $level, string $problem): void {
        try {
            if (webhook::is_ready()) {
                $values = ['target' => plugin_scanner::branch_name($this->target), 'details' => $problem];
                $result = webhook::send([alerts::event(new finding($rule, $level, $values), 'new')]);
                $this->say($result['ok'] ? 'The channel for alerts was told.' : 'The channel for alerts could not be reached.');
            }
        } catch (\Throwable $e) {
            $this->say('The channel for alerts could not be reached.');
        }
    }

    /**
     * Runs a script of Moodle.
     *
     * @param string $name
     * @param string ...$arguments
     * @return int
     */
    private function script(string $name, string ...$arguments): int {
        global $CFG;
        // From Moodle 5.1 on, the web folder is a part of the code, and the scripts are above it.
        $folder = ($CFG->root ?? $CFG->dirroot) . '/admin/cli/';
        return $this->command([PHP_BINARY, $folder . $name, ...$arguments]);
    }

    /**
     * Runs a command.
     *
     * @param string[] $command
     * @return int
     */
    private function command(array $command): int {
        return ($this->runner)($command);
    }

    /**
     * Reports a message with the present step.
     *
     * @param string $message
     */
    private function say(string $message): void {
        ($this->log)($this->state['step'] ?: 'start', $message);
    }

    /**
     * Keeps the result.
     *
     * @param string $result
     * @param string|null $problem
     */
    private function end(string $result, ?string $problem): void {
        $this->state = ['result' => $result, 'problem' => $problem, 'ended' => time()] + $this->state;
        $this->save();
    }

    /**
     * Writes the state to the disk. The database may be the thing that is broken.
     */
    private function save(): void {
        if (!$this->state['upgrading']) {
            // A run that only checks must not replace the record of the last upgrade.
            return;
        }
        $file = self::folder() . '/state.json';
        if (file_put_contents("$file.part", json_encode($this->state)) === false || !rename("$file.part", $file)) {
            throw new \moodle_exception('cannotcreatetempdir');
        }
    }
}

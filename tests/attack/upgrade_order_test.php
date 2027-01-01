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

namespace tool_siteguardian\attack;

use tool_siteguardian\upgrade\orchestrator;
use tool_siteguardian\upgrade\preflight;
use tool_siteguardian\upgrade\task_drain;
use tool_siteguardian\upgrade\verifier;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: people get into a site whose upgrade is half finished, or an upgrade starts without checks, backup or an empty queue.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\upgrade\orchestrator
 * @covers \tool_siteguardian\upgrade\preflight
 * @covers \tool_siteguardian\upgrade\task_drain
 * @covers \tool_siteguardian\upgrade\verifier
 */
final class upgrade_order_test extends \tool_siteguardian\siteguardian_testcase {
    /** @var string[] Scripts that were run */
    private array $commands = [];

    /** @var string[] Messages */
    private array $messages = [];

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        // The site waits for an upgrade.
        set_config('allversionshash', 'old');
    }

    #[\Override]
    protected function tearDown(): void {
        global $CFG;
        @unlink($CFG->dataroot . '/climaintenance.html');
        remove_dir($CFG->dataroot . '/siteguardian_upgrade');
        parent::tearDown();
    }

    /**
     * Runs the upgrade with scripts that only pretend.
     *
     * @param int[] $codes Exit code by name of the script or argument, 0 by default
     * @param array $options "target" and "backup"
     * @return int
     */
    private function run_upgrade(array $codes = [], array $options = []): int {
        global $CFG;
        $this->commands = $this->messages = [];
        $runner = function (array $command) use ($codes): int {
            global $CFG;
            $name = basename($command[1] ?? $command[0]) . ' ' . ($command[2] ?? '');
            $this->commands[] = trim($name);
            foreach ($codes as $part => $code) {
                if (str_contains($name, $part)) {
                    return $code;
                }
            }
            if (str_contains($name, '--enable')) {
                file_put_contents($CFG->dataroot . '/climaintenance.html', 'closed');
            } else if (str_contains($name, '--disable')) {
                unlink($CFG->dataroot . '/climaintenance.html');
            } else if (str_contains($name, 'upgrade.php --non')) {
                $CFG->allversionshash = \core_component::get_all_versions_hash();
            }
            return 0;
        };
        // Other plugins of the test site are not the subject here.
        $orchestrator = new orchestrator(
            $options['target'] ?? (int) $CFG->branch,
            0,
            $options['backup'] ?? true,
            [...preflight::ACCEPTABLE, 'plugin_dependency'],
            $runner,
            function (string $step, string $message) {
                $this->messages[] = "$step: $message";
            }
        );
        return $orchestrator->run();
    }

    /**
     * Whether the site is closed.
     *
     * @return bool
     */
    private function is_closed(): bool {
        global $CFG;
        return file_exists($CFG->dataroot . '/climaintenance.html');
    }

    /**
     * The right order, and an open site at the end.
     */
    public function test_order(): void {
        $this->assertSame(orchestrator::DONE, $this->run_upgrade(), implode("\n", $this->messages));
        $this->assertSame([
            'maintenance.php --enable', 'upgrade.php --non-interactive', 'purge_caches.php',
            'orchestrate_upgrade.php --verify-only', 'maintenance.php --disable',
        ], $this->commands);
        $this->assertFalse($this->is_closed());
        $this->assertSame('done', orchestrator::last()['result']);
        // Started once more, there is nothing to upgrade.
        $this->assertSame(orchestrator::DONE, $this->run_upgrade());
        $this->assertSame(['purge_caches.php', 'orchestrate_upgrade.php --verify-only'], $this->commands);
    }

    /**
     * Wrong code or no backup: nothing is touched, the site is never closed.
     */
    public function test_stops_before_any_change(): void {
        global $CFG;
        $this->assertSame(orchestrator::STOPPED, $this->run_upgrade([], ['backup' => false]));
        $this->assertSame([], $this->commands);
        $this->assertSame(orchestrator::STOPPED, $this->run_upgrade([], ['target' => 999]));
        $this->assertSame([], $this->commands);
        // The own check of the site counts more than the word of a person.
        $CFG->tool_siteguardian_backupcheck = '/bin/false';
        if (is_executable('/bin/false')) {
            $this->assertSame(orchestrator::STOPPED, $this->run_upgrade(['false' => 1]));
        }
        foreach (['relative/path', '/not/there', '/tmp', ['x']] as $script) {
            $CFG->tool_siteguardian_backupcheck = $script;
            $this->assertSame(orchestrator::STOPPED, $this->run_upgrade());
            $this->assertSame([], $this->commands);
        }
        unset($CFG->tool_siteguardian_backupcheck);
    }

    /**
     * A task that still runs stops the upgrade, and the site opens again.
     */
    public function test_running_task(): void {
        global $CFG, $DB;
        // The locks of some databases let the same process in twice.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $task = \core\task\send_new_user_passwords_task::class;
        $DB->set_field('task_scheduled', 'timestarted', time(), ['classname' => '\\' . $task]);
        // Its process has died: no lock.
        $this->assertSame([], task_drain::running());
        $lock = \core\lock\lock_config::get_lock_factory('cron')->get_lock('\\' . $task, 0);
        $this->assertSame(['\\' . $task], task_drain::running());
        $this->assertSame(orchestrator::STOPPED, $this->run_upgrade());
        $this->assertSame(['maintenance.php --enable', 'maintenance.php --disable'], $this->commands);
        $this->assertFalse($this->is_closed());
        $lock->release();
    }

    /**
     * Whatever fails after the start of the upgrade: the site stays closed, also when the next run fails earlier.
     */
    public function test_failure_keeps_the_site_closed(): void {
        foreach (['upgrade.php --non' => 1, 'purge_caches' => 1, '--verify-only' => 1] as $script => $code) {
            set_config('allversionshash', 'old');
            $this->assertSame(orchestrator::CLOSED, $this->run_upgrade([$script => $code]));
            $this->assertTrue($this->is_closed());
            $this->assertNotContains('maintenance.php --disable', $this->commands);
            $this->assertStringContainsString('To go back', implode("\n", $this->messages));
            $this->assertSame('failed', orchestrator::last()['result']);
        }
        // The next run stops at the first check, but the database is still half finished.
        set_config('allversionshash', 'old');
        $this->assertSame(orchestrator::CLOSED, $this->run_upgrade([], ['backup' => false]));
        $this->assertTrue($this->is_closed());
        // After the repair the same command opens the site.
        $this->assertSame(orchestrator::DONE, $this->run_upgrade());
        $this->assertFalse($this->is_closed());
    }

    /**
     * A site that somebody else has closed stays closed.
     */
    public function test_respects_an_earlier_maintenance(): void {
        global $CFG;
        file_put_contents($CFG->dataroot . '/climaintenance.html', 'closed');
        $this->assertSame(orchestrator::DONE, $this->run_upgrade());
        $this->assertTrue($this->is_closed());
        // A later run does not say that nothing was changed when an upgrade has failed in between.
        set_config('allversionshash', 'old');
        $this->assertSame(orchestrator::CLOSED, $this->run_upgrade(['upgrade.php' => 1]));
        $this->assertSame(orchestrator::CLOSED, $this->run_upgrade([], ['backup' => false]));
        $this->assertSame('failed', orchestrator::last()['result']);
        $this->assertTrue($this->is_closed());
    }

    /**
     * The checks at the end find missing tables and columns.
     */
    public function test_verifier(): void {
        global $CFG, $DB;
        $CFG->allversionshash = \core_component::get_all_versions_hash();
        $result = verifier::check((int) $CFG->branch);
        $this->assertSame([], $result['errors']);
        $this->assertNotEmpty(verifier::check(999)['errors']);
        $table = new \xmldb_table('tool_siteguardian_previews');
        $manager = $DB->get_manager();
        $manager->rename_table($table, 'tool_siteguardian_moved');
        try {
            $errors = implode("\n", verifier::check((int) $CFG->branch)['errors']);
        } finally {
            $manager->rename_table(new \xmldb_table('tool_siteguardian_moved'), 'tool_siteguardian_previews');
        }
        $this->assertStringContainsString('tool_siteguardian_previews', $errors);
    }

    /**
     * Commands never go through a shell.
     */
    public function test_no_shell(): void {
        $lines = [];
        $code = \tool_siteguardian\cli\process::run(
            [PHP_BINARY, '-r', 'echo $argv[1], "\n"; fwrite(STDERR, "err\n"); exit(3);', '$(id); | id > x "y'],
            function (string $line) use (&$lines) {
                $lines[] = $line;
            }
        );
        $this->assertSame(3, $code);
        $this->assertSame(['$(id); | id > x "y', 'err'], $lines);
    }
}

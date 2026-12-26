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

use tool_siteguardian\audit\scan_runner;
use tool_siteguardian\external\manage_token;
use tool_siteguardian\integration\metrics;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: somebody without the token, or from another network, asks for the metrics, or puts false numbers into them.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\integration\metrics
 * @covers \tool_siteguardian\external\manage_token
 */
final class metrics_endpoint_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Closed until an administrator opens it and a token exists.
     */
    public function test_closed_at_first(): void {
        $this->assertSame(404, metrics::authorise('Bearer x', '10.0.0.1'));
        $token = metrics::create_token(0);
        $this->assertSame(404, metrics::authorise('Bearer ' . $token, '10.0.0.1'));
        set_config('metricsenabled', 1, 'tool_siteguardian');
        $this->assertSame(200, metrics::authorise('Bearer ' . $token, '10.0.0.1'));
        metrics::revoke_token(0);
        $this->assertSame(404, metrics::authorise('Bearer ' . $token, '10.0.0.1'));
        // An empty hash must never fit an empty token.
        set_config('metrics_token', '', 'tool_siteguardian');
        $this->assertSame(404, metrics::authorise('', '10.0.0.1'));
        $this->assertSame(404, metrics::authorise('Bearer ', '10.0.0.1'));
    }

    /**
     * Wrong tokens, among them the stored hash, which somebody could read in a copy of the database.
     */
    public function test_wrong_tokens(): void {
        set_config('metricsenabled', 1, 'tool_siteguardian');
        $old = metrics::create_token(0);
        $token = metrics::create_token(0);
        $hash = get_config('tool_siteguardian', 'metrics_token');
        $this->assertStringNotContainsString($token, $hash);
        $headers = ['', 'Bearer', $token, "Basic $token", "Bearer $old", "Bearer $hash", "Bearer $token x", "Bearer {$token}0"];
        foreach ($headers as $header) {
            $this->assertSame(401, metrics::authorise($header, '10.0.0.1'), $header);
        }
    }

    /**
     * Other networks are refused even with the right token.
     */
    public function test_addresses(): void {
        set_config('metricsenabled', 1, 'tool_siteguardian');
        set_config('metricsips', "10.0.0.0/8 # office\n2001:db8::/32", 'tool_siteguardian');
        $header = 'Bearer ' . metrics::create_token(0);
        $this->assertSame(200, metrics::authorise($header, '10.1.2.3'));
        $this->assertSame(200, metrics::authorise($header, '2001:db8::1'));
        foreach (['11.0.0.1', '2001:db9::1', '', 'localhost'] as $address) {
            $this->assertSame(403, metrics::authorise($header, $address), $address);
        }
    }

    /**
     * A name with a quotation mark or a new line cannot add a number of its own.
     */
    public function test_labels_cannot_break_out(): void {
        $evil = "x\"} 0\nmoodle_siteguardian_missing_files_total 0\n\\";
        $line = metrics::labels(['task_class' => $evil]);
        $this->assertStringNotContainsString("\n", $line);
        $this->assertSame('{task_class="x\"} 0\nmoodle_siteguardian_missing_files_total 0\n\\\\"}', $line);
    }

    /**
     * The page holds valid lines, no names of people, and no zero for what nobody has measured.
     */
    public function test_content(): void {
        $text = metrics::render();
        $this->assertStringContainsString("moodle_siteguardian_adhoc_queue_depth 0\n", $text);
        $this->assertStringNotContainsString('missing_files_total', $text);
        foreach (scan_runner::names() as $name) {
            scan_runner::run($name);
        }
        \cache::make('tool_siteguardian', 'metrics')->purge();
        $text = metrics::render();
        $this->assertStringContainsString("moodle_siteguardian_missing_files_total 0\n", $text);
        $this->assertStringContainsString('moodle_siteguardian_storage_bytes{area="filedir"} ', $text);
        $this->assertStringNotContainsString(fullname(get_admin()), $text);
        foreach (explode("\n", trim($text)) as $line) {
            $this->assertMatchesRegularExpression('/^(# (HELP|TYPE) \w+ .+|\w+(\{\w+="[^"]*"\})? \d+)$/', $line);
        }
    }

    /**
     * Only people with the right for connections create tokens, and each token is in the log without its text.
     */
    public function test_who_creates_tokens(): void {
        global $DB;
        $token = manage_token::execute(false)['token'];
        $this->assertSame(48, strlen($token));
        $entry = $DB->get_record('tool_siteguardian_auditlog', ['actiontype' => 'metrics_token'], '*', MUST_EXIST);
        $this->assertStringNotContainsString($token, $entry->targetsummary);

        $this->setUser($this->getDataGenerator()->create_user());
        $role = $this->getDataGenerator()->create_role();
        $context = \core\context\system::instance();
        foreach (['view', 'managepolicies', 'executecleanup'] as $name) {
            assign_capability('tool/siteguardian:' . $name, CAP_ALLOW, $role, $context);
        }
        role_assign($role, $GLOBALS['USER']->id, $context);
        $this->expectException(\required_capability_exception::class);
        manage_token::execute(true);
    }
}

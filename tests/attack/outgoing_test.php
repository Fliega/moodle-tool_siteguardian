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

use tool_siteguardian\advice\finding;
use tool_siteguardian\audit\scan_runner;
use tool_siteguardian\external\test_webhook;
use tool_siteguardian\integration\alerts;
use tool_siteguardian\integration\secrets;
use tool_siteguardian\integration\sender;
use tool_siteguardian\integration\telemetry;
use tool_siteguardian\integration\webhook;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: messages go to a wrong server, are forged, reveal a secret or a person, or carry links and mentions of a stranger.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\integration\sender
 * @covers \tool_siteguardian\integration\webhook
 * @covers \tool_siteguardian\integration\alerts
 * @covers \tool_siteguardian\integration\secrets
 * @covers \tool_siteguardian\integration\telemetry
 * @covers \tool_siteguardian\external\test_webhook
 * @covers \tool_siteguardian\admin_setting_host_token
 * @covers \tool_siteguardian\admin_setting_secret_https
 */
final class outgoing_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Stores a secret as the settings page does.
     *
     * @param string $name
     * @param string $value
     */
    private function secret(string $name, string $value): void {
        set_config($name, \core\encryption::encrypt($value), 'tool_siteguardian');
    }

    /**
     * Addresses to which nothing may be sent.
     *
     * @return array[]
     */
    public static function bad_addresses(): array {
        return [
            'no encryption' => ['http://example.com/hook'],
            'file' => ['file:///etc/passwd'],
            'other protocol' => ['gopher://example.com/'],
            'password in the address' => ['https://user:pw@example.com/'],
            'new line' => ["https://example.com/\r\nX-Evil: 1"],
            'backslash' => ['https://example.com\\@evil.example/'],
            'no host' => ['https:///x'],
            'nothing' => [''],
        ];
    }

    /**
     * Such addresses are refused when they are used and when they are saved.
     *
     * @param string $url
     * @dataProvider bad_addresses
     */
    public function test_bad_addresses(string $url): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->assertSame('send_address', sender::post($url, '{}')['error']);
        if ($url !== '') {
            $setting = new \tool_siteguardian\admin_setting_secret_https('tool_siteguardian/webhookurl', 'x', 'x');
            $this->assertNotSame('', $setting->write_setting($url));
            $this->assertFalse(webhook::is_ready());
        }
    }

    /**
     * Servers inside of the network stay out of reach, and the secret address does not get into the log.
     */
    public function test_internal_servers_are_blocked(): void {
        set_config('curlsecurityblockedhosts', "127.0.0.1\n10.0.0.0/8\n169.254.0.0/16");
        $sink = $this->redirectEvents();
        foreach (['https://127.0.0.1/secret-path', 'https://10.1.1.1/secret-path', 'https://169.254.169.254/secret-path'] as $url) {
            $this->assertSame('send_blocked', sender::post($url, '{}')['error']);
        }
        $events = array_map(fn($event) => $event->get_data(), $sink->get_events());
        $this->assertStringNotContainsString('secret-path', json_encode($events));
    }

    /**
     * The signature proves the sender, the content and the time.
     */
    public function test_signature(): void {
        $this->assertSame('t=100,v1=' . hash_hmac('sha256', '100.{"a":1}', 'key'), webhook::sign('{"a":1}', 'key', 100));
        $this->assertNotSame(webhook::sign('{}', 'key', 100), webhook::sign('{}', 'key', 101));
        $this->secret('webhookurl', 'https://example.com/hook');
        // Without a secret nobody could tell a real message from a forged one, so nothing is sent.
        $this->assertSame('send_nosecret', webhook::send([])['error']);
        $this->secret('webhooksecret', 'key');
        \curl::mock_response('ok');
        $this->assertTrue(webhook::send([])['ok']);
    }

    /**
     * Names from the database cannot call a whole channel or add links.
     */
    public function test_chat_injection(): void {
        $name = '<!channel> <https://evil.example|Click> [Click](https://evil.example) *x*';
        $finding = new finding('plugin_missing', finding::ERROR, ['component' => $name]);
        $events = [alerts::event($finding, 'new')];
        $slack = json_encode(webhook::body('slack', $events), JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('<!channel>', $slack);
        $this->assertStringNotContainsString('<https://evil', $slack);
        $teams = webhook::body('teams', $events)['attachments'][0]['content']['body'][1]['items'][1]['text'];
        $this->assertStringContainsString('\[Click\]\(https', $teams);
        $this->assertCount(20, webhook::body('json', array_fill(0, 30, $events[0]))['events']);
    }

    /**
     * Secrets are encrypted, and a copy of the database is of no use without the key of the server.
     */
    public function test_secrets(): void {
        global $CFG;
        $this->secret('webhooksecret', 'flower-pot');
        $this->assertStringNotContainsString('flower-pot', get_config('tool_siteguardian', 'webhooksecret'));
        $this->assertSame('flower-pot', secrets::get('webhooksecret'));
        set_config('webhooksecret', 'sodium:broken', 'tool_siteguardian');
        $this->assertSame('', secrets::get('webhooksecret'));
        $CFG->forced_plugin_settings['tool_siteguardian']['webhooksecret'] = 'plain';
        $this->assertSame('plain', secrets::get('webhooksecret'));
        unset($CFG->forced_plugin_settings['tool_siteguardian']);
    }

    /**
     * What is sent when: once when new, again when it grows or stays, once when it is solved.
     */
    public function test_alerts_do_not_flood(): void {
        $queue = fn($count) => alerts::open([new finding('queue_age', finding::WARNING, ['count' => $count, 'minutes' => 20])]);
        $states = fn($events) => array_column($events, 'state');
        [$events, $state] = alerts::changes($queue(10), [], 1000);
        $this->assertSame(['new'], $states($events));
        [$events, $state] = alerts::changes($queue(12), $state, 1300);
        $this->assertSame([], $events);
        [$events, $state] = alerts::changes($queue(20), $state, 1600);
        $this->assertSame(['more'], $states($events));
        [$events, $state] = alerts::changes($queue(20), $state, 1600 + DAYSECS);
        $this->assertSame(['still'], $states($events));
        [$events, $state] = alerts::changes([], $state, 1700 + DAYSECS);
        $this->assertSame([], $events);
        [$events, $state] = alerts::changes([], $state, 1700 + DAYSECS + HOURSECS);
        $this->assertSame(['solved'], $states($events));
        $this->assertSame([], $state);
    }

    /**
     * A queue that goes above and below its limit every few minutes is one problem, not a new one each time.
     */
    public function test_queue_around_the_limit(): void {
        $queue = alerts::open([new finding('queue_age', finding::WARNING, ['count' => 10, 'minutes' => 16])]);
        $sent = [];
        $state = [];
        for ($i = 0; $i < 24; $i++) {
            [$events, $state] = alerts::changes($i % 2 ? [] : $queue, $state, 1000 + 300 * $i);
            array_push($sent, ...array_column($events, 'state'));
        }
        $this->assertSame(['new'], $sent);
        [$events] = alerts::changes([], $state, 1000 + 300 * 23 + HOURSECS);
        $this->assertSame(['solved'], array_column($events, 'state'));
    }

    /**
     * A file that was found again lowers the number that is kept, although nothing is sent. The next missing file is new.
     */
    public function test_lower_number_is_kept(): void {
        set_config('webhookformat', 'slack', 'tool_siteguardian');
        set_config('alertqueueage', -1, 'tool_siteguardian');
        set_config('curlsecurityblockedhosts', '');
        $this->secret('webhookurl', 'https://example.com/hook');
        $missing = function (int $count): ?string {
            $metrics = ['physical' => 0, 'reclaimable' => 0, 'missing' => ['found' => $count]];
            \tool_siteguardian\audit\snapshot_store::save('storage', $metrics);
            \curl::mock_response('ok');
            return alerts::run();
        };
        $this->assertSame('1 alerts sent.', $missing(2));
        $this->assertNull($missing(1));
        $this->assertSame('1 alerts sent.', $missing(2));
    }

    /**
     * Rights that change without a change of their number are reported too.
     */
    public function test_swapped_rights_are_noticed(): void {
        $drift = fn($count, $mark) => alerts::open([
            new finding('rights_drift', finding::ERROR, ['count' => $count, 'mark' => $mark]),
        ]);
        [, $state] = alerts::changes($drift(2, 'a'), [], 1000);
        $this->assertSame([], alerts::changes($drift(2, 'a'), $state, 1001)[0]);
        $this->assertCount(1, alerts::changes($drift(2, 'b'), $state, 1001)[0]);
        $this->assertCount(1, alerts::changes($drift(3, 'a'), $state, 1001)[0]);
        // One is taken away, and a new one comes later.
        [, $state] = alerts::changes($drift(1, 'a'), $state, 1001);
        $this->assertCount(1, alerts::changes($drift(2, 'a'), $state, 1002)[0]);
    }

    /**
     * A message that did not arrive is sent again.
     */
    public function test_failed_delivery_is_repeated(): void {
        global $DB;
        set_config('webhookformat', 'slack', 'tool_siteguardian');
        $this->assertNull(alerts::run());
        $DB->insert_record('lock_db', (object) ['resourcekey' => 'x', 'expires' => time() - 100, 'owner' => 'y']);
        set_config('curlsecurityblockedhosts', '127.0.0.1');
        $this->secret('webhookurl', 'https://127.0.0.1/hook');
        $this->assertStringStartsWith('Not delivered', alerts::run());
        $this->assertFalse(get_config('tool_siteguardian', 'alertstate'));
        $this->secret('webhookurl', 'https://example.com/hook');
        set_config('curlsecurityblockedhosts', '');
        \curl::mock_response('ok');
        $this->assertSame('1 alerts sent.', alerts::run());
        $this->assertNull(alerts::run());
    }

    /**
     * The test message needs its own right and cannot be used to flood another server.
     */
    public function test_test_message(): void {
        set_config('webhookformat', 'teams', 'tool_siteguardian');
        $this->secret('webhookurl', 'https://example.com/hook');
        \curl::mock_response('ok');
        $this->assertTrue(test_webhook::execute()['ok']);
        try {
            test_webhook::execute();
            $this->fail('A second message was sent at once.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_wait', $e->errorcode);
        }
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        test_webhook::execute();
    }

    /**
     * Nothing is sent until somebody switches it on, and the token goes only to the server for which it was entered.
     */
    public function test_telemetry_token_stays_with_its_server(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $this->assertNull(telemetry::push());
        set_config('saas_enabled', 1, 'tool_siteguardian');
        $this->assertSame('send_notoken', telemetry::push()['error']);
        set_config('saas_endpoint_url', 'https://fleet.example.com/in', 'tool_siteguardian');
        $setting = new \tool_siteguardian\admin_setting_host_token('tool_siteguardian/saas_api_token', 'x', 'x');
        $this->assertSame('', $setting->write_setting('abc'));
        \curl::mock_response('ok');
        $this->assertTrue(telemetry::push()['ok']);
        $this->assertNotNull(telemetry::last()['metrics']['body']);
        set_config('saas_endpoint_url', 'https://evil.example/in', 'tool_siteguardian');
        $this->assertSame('send_otherhost', telemetry::push()['error']);
        // A line break in the token would add a header of its own.
        $setting->write_setting("abc\r\nX-Evil: 1");
        $this->assertSame('send_notoken', telemetry::push()['error']);
    }

    /**
     * The summary names nobody: no people, no courses, no address, no classes of own plugins.
     */
    public function test_telemetry_has_no_personal_data(): void {
        global $CFG, $DB;
        $user = $this->getDataGenerator()->create_user([
            'firstname' => 'Zebulon', 'lastname' => 'Quax', 'email' => 'zq@example.com',
        ]);
        $course = $this->getDataGenerator()->create_course(['fullname' => 'Secret course']);
        $quiz = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'timeopen' => time() + HOURSECS, 'timeclose' => time() + 2 * HOURSECS,
        ]);
        $this->getDataGenerator()->enrol_user($user->id, $course->id, 'student');
        foreach (['\local_acmeschool\task\sync', '\core\task\send_new_user_passwords_task'] as $class) {
            $DB->insert_record('task_log', (object) [
                'type' => 0, 'component' => 'x', 'classname' => $class, 'userid' => $user->id, 'timestart' => time() - 100,
                'timeend' => time() - 99, 'dbreads' => 0, 'dbwrites' => 0, 'result' => 1, 'output' => 'Exception for Zebulon Quax',
            ]);
        }
        foreach (scan_runner::names() as $name) {
            scan_runner::run($name);
        }
        $text = json_encode(telemetry::payload(), JSON_UNESCAPED_SLASHES);
        $host = parse_url($CFG->wwwroot, PHP_URL_HOST);
        foreach (['Zebulon', 'Quax', 'zq@', 'Secret', 'acmeschool', $host, $CFG->dataroot, php_uname('n')] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $text);
        }
        $this->assertStringContainsString('send_new_user_passwords_task', $text);
        // One learner alone in a quiz is left out.
        $this->assertSame([], telemetry::payload()['exams']);
    }
}

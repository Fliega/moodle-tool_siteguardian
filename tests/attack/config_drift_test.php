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

use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\drift\config_baseline;
use tool_siteguardian\drift\config_diff;
use tool_siteguardian\drift\config_state;
use tool_siteguardian\drift\redactor;
use tool_siteguardian\external\pin_config;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: secrets are searched in the configuration file, rights are changed quietly, and somebody approves such a change.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\drift\redactor
 * @covers \tool_siteguardian\drift\config_state
 * @covers \tool_siteguardian\drift\config_diff
 * @covers \tool_siteguardian\drift\config_baseline
 * @covers \tool_siteguardian\external\pin_config
 */
final class config_drift_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Settings with something that nobody may read.
     *
     * @return array[]
     */
    public static function secrets(): array {
        return [
            'SMTP password' => ['', 'smtppass'],
            'password of the web server for cron' => ['', 'cronremotepassword'],
            'LDAP' => ['auth_ldap', 'bind_pw'],
            'database login' => ['auth_db', 'pass'],
            'API key' => ['aiprovider_openai', 'apikey'],
            'token' => ['tool_other', 'access_token'],
            'client secret' => ['tool_other', 'clientsecret'],
            'webhook address' => ['tool_other', 'webhookurl'],
            'storage account' => ['tool_objectfs', 's3_secret'],
            'hash secret of this plugin' => ['tool_siteguardian', 'hashsecret'],
            'encrypted value under a harmless name' => ['tool_other', 'value', 'sodium:Zmxvd2VyLXBvdC0xMjM0'],
            'address with a password' => ['tool_other', 'server', 'redis://user:flower-pot-1234@cache.example.com'],
            'private key under a harmless name' => ['tool_other', 'text', '-----BEGIN PRIVATE KEY-----flower-pot-1234'],
        ];
    }

    /**
     * No secret and nothing from which it could be found gets into the file.
     *
     * @param string $plugin
     * @param string $name
     * @param string $value
     * @dataProvider secrets
     */
    public function test_secrets_never_leave(string $plugin, string $name, string $value = 'flower-pot-1234'): void {
        set_config($name, $value, $plugin ?: null);
        $state = config_state::capture();
        $text = json_encode($state, JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString($value, $text);
        $this->assertStringNotContainsString('flower-pot', $text);
        // The plain hash would allow trying all short passwords.
        $this->assertStringNotContainsString(substr(hash('sha256', $value), 0, 16), $text);
        $this->assertMatchesRegularExpression(
            '/^sha256:[0-9a-f]{16}$/',
            $plugin ? $state['plugins'][$plugin][$name] : $state['config'][$name]
        );
        if ($name === 'hashsecret') {
            // This one is the key itself. With a new key, old fingerprints say nothing.
            return;
        }
        // A new secret is noticed all the same.
        set_config($name, $value . '-new', $plugin ?: null);
        $this->assertCount(1, config_diff::compare($state, config_state::capture()));
    }

    /**
     * Quiet changes that give more rights are found and marked.
     */
    public function test_more_rights_are_noticed(): void {
        global $DB;
        $this->assertNull(config_baseline::items());
        config_baseline::pin(config_state::capture(), 0);
        $this->assertSame([], config_baseline::items());

        $student = $DB->get_field('role', 'id', ['shortname' => 'student']);
        $manager = $DB->get_field('role', 'id', ['shortname' => 'manager']);
        assign_capability('moodle/site:config', CAP_ALLOW, $student, \core\context\system::instance());
        core_role_set_assign_allowed((int) $student, (int) $manager);
        $admin = $this->getDataGenerator()->create_user();
        set_config('siteadmins', get_config('core', 'siteadmins') . ',' . $admin->id);
        $category = $this->getDataGenerator()->create_category(['idnumber' => 'arts']);
        assign_capability('moodle/course:delete', CAP_ALLOW, $student, $category->get_context());

        $items = config_baseline::items();
        $keys = array_column($items, 'key');
        sort($keys);
        $this->assertSame([
            'siteadmins',
            'student > assign > manager',
            'student > permissions > category [arts] > moodle/course:delete',
            'student > permissions > system > moodle/site:config',
        ], $keys);
        foreach ($items as $item) {
            $this->assertTrue($item->important, $item->key);
            $this->assertTrue(config_diff::is_right($item));
        }
        $report = config_baseline::scan();
        $this->assertSame([4, 4, 4], [$report['items'], $report['rights'], $report['important']]);
        // Results of scans hold names only, never values.
        $this->assertStringNotContainsString((string) $admin->email, json_encode($report));
    }

    /**
     * What Moodle notes for itself is no change.
     */
    public function test_noise_is_left_out(): void {
        $state = config_state::capture();
        set_config('themerev', time() + 5);
        set_config('lastcron', time(), 'tool_other');
        set_config('something', time(), 'tool_other');
        set_config('neverset', '', 'tool_other');
        $this->assertSame([], config_diff::compare($state, config_state::capture()));
    }

    /**
     * Two sites have different keys: a different fingerprint says nothing, a missing secret does.
     */
    public function test_two_sites(): void {
        set_config('smtppass', 'one');
        $first = config_state::capture();
        set_config('hashsecret', random_string(64), 'tool_siteguardian');
        $second = config_state::capture();
        $this->assertNotSame($first['config']['smtppass'], $second['config']['smtppass']);
        $this->assertSame([], config_diff::compare($first, $second));
        set_config('smtppass', '');
        $this->assertSame(['smtppass'], array_column(config_diff::compare($first, config_state::capture()), 'key'));
    }

    /**
     * Files that are not a configuration.
     *
     * @return array[]
     */
    public static function bad_files(): array {
        return [
            'not JSON' => ['{'],
            'too deep' => [str_repeat('[', 50) . str_repeat(']', 50)],
            'other format' => ['{"format":"x"}'],
            'parts missing' => ['{"format":"siteguardian-config","version":1,"secretkey":"a"}'],
            'text for a part' => ['{"format":"siteguardian-config","version":1,"secretkey":"a","config":"x","plugins":{},'
                . '"roles":{},"filters":{},"modules":{},"blocks":{},"services":{},"oauth2":{}}'],
        ];
    }

    /**
     * Such files are refused.
     *
     * @param string $text
     * @dataProvider bad_files
     */
    public function test_bad_files_are_refused(string $text): void {
        $this->expectException(\moodle_exception::class);
        config_diff::read($text);
    }

    /**
     * A file and the state it was made from are the same, and names can be ignored without a pattern running wild.
     */
    public function test_ignored_names(): void {
        $old = config_state::capture();
        $this->assertSame($old, config_diff::read(json_encode($old)));
        set_config('supportname', 'New');
        set_config('supportemail', 'new@example.com');
        set_config('supportpage', 'https://example.com/help');
        $new = config_state::capture();
        $this->assertCount(3, config_diff::compare($old, $new));
        $this->assertCount(1, config_diff::compare($old, $new, ['supportn*', 'SUPPORTEMAIL']));
        $this->assertCount(3, config_diff::compare($old, $new, ['(.*)', 'support.*', 'login']));
    }

    /**
     * Only an administrator who may manage policies approves, and only what was shown.
     */
    public function test_approval(): void {
        global $DB;
        $hash = config_state::hash(config_state::capture());
        set_config('supportpage', 'https://example.com/help');
        try {
            pin_config::execute($hash);
            $this->fail('A change after the page was opened was approved.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_token', $e->errorcode);
        }
        $this->assertNull(config_baseline::pinned());

        $hash = config_state::hash(config_state::capture());
        pin_config::execute($hash);
        $this->assertSame($hash, config_baseline::pinned()['metrics']['hash']);
        $this->assertSame(1, $DB->count_records('tool_siteguardian_auditlog', ['actiontype' => 'config_pin']));
        $this->assertSame(0, snapshot_store::metrics('config')['items']);

        // Somebody who may use this plugin but not change settings.
        $user = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $context = \core\context\system::instance();
        assign_capability('tool/siteguardian:view', CAP_ALLOW, $role, $context);
        assign_capability('tool/siteguardian:managepolicies', CAP_ALLOW, $role, $context);
        role_assign($role, $user->id, $context);
        $this->setUser($user);
        $this->expectException(\required_capability_exception::class);
        pin_config::execute($hash);
    }

    /**
     * People who may not change settings see names, but no values, no hash and no download.
     */
    public function test_values_are_for_administrators(): void {
        global $PAGE;
        $url = new \moodle_url('/admin/tool/siteguardian/index.php');
        $PAGE->set_url($url);
        \tool_siteguardian\audit\scan_runner::run('upgrade');
        config_baseline::pin(config_state::capture(), 0);
        set_config('supportname', 'Flower pot');
        $user = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $context = \core\context\system::instance();
        assign_capability('tool/siteguardian:view', CAP_ALLOW, $role, $context);
        role_assign($role, $user->id, $context);
        $this->setUser($user);
        $html = $PAGE->get_renderer('tool_siteguardian')->render(new \tool_siteguardian\output\dashboard('upgrade', $url));
        $this->assertStringContainsString('supportname', $html);
        $this->assertStringNotContainsString('Flower pot', $html);
        $this->assertStringNotContainsString('report=config', $html);
        $this->assertStringNotContainsString('siteguardian-pin', $html);
    }

    /**
     * Only the hash is known: something changed, but not what.
     */
    public function test_hash_only(): void {
        config_baseline::pin(config_state::hash(config_state::capture()), 0);
        $this->assertSame([], config_baseline::items());
        set_config('supportpage', 'https://example.com/help');
        $this->assertSame(['*'], array_column(config_baseline::items(), 'key'));
        $this->expectException(\invalid_parameter_exception::class);
        config_baseline::pin('abc', 0);
    }

    /**
     * Additional plugins say themselves which of their settings are passwords, whatever the names are.
     */
    public function test_password_fields_are_found(): void {
        $code = "new admin_setting_configpasswordunmask('local_x/door', 'a', 'b', '');\n"
            . "new \\admin_setting_encryptedpassword(\"plain\", 'a', 'b');\n"
            . "new admin_setting_configtext('local_x/city', 'a', 'b', '');";
        $this->assertSame(['door', 'plain'], redactor::password_fields($code));
        foreach (['dbpw', 'accesscode'] as $name) {
            $this->assertTrue(redactor::is_secret($name, 'x1'));
        }
    }
}

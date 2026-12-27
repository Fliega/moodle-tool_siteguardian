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

namespace tool_siteguardian\lifecycle;

use tool_siteguardian\config;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests of policies in version control.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\lifecycle\policy_file
 * @covers \tool_siteguardian\lifecycle\policy_importer
 */
final class policy_file_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * An export can be imported on another site, and the second import finds nothing to do.
     */
    public function test_round_trip(): void {
        global $DB;
        $top = $this->getDataGenerator()->create_category(['name' => 'Faculty & Co']);
        $sub = $this->getDataGenerator()->create_category(['name' => 'Old', 'parent' => $top->id]);
        $marked = $this->getDataGenerator()->create_category(['name' => 'Marked', 'idnumber' => 'M1']);
        $this->policy('archive', ['categoryid' => $sub->id]);
        $this->policy('prune', ['categoryid' => $marked->id, 'keepbackups' => 2], false);
        set_config('draftdays', 9, 'tool_siteguardian');
        $text = policy_file::export();
        $this->assertSame($text, policy_file::export());
        $data = json_decode($text, true);
        $this->assertSame(['path' => ['Faculty & Co', 'Old']], $data['policies'][1]['category']);
        $this->assertSame(['idnumber' => 'M1'], $data['policies'][0]['category']);
        $this->assertStringNotContainsString('token', $text);

        $this->assertSame([], (new policy_importer(policy_file::read($text)))->changes());
        $DB->delete_records(policy::TABLE);
        set_config('draftdays', 20, 'tool_siteguardian');
        $importer = new policy_importer(policy_file::read($text));
        $this->assertCount(3, $importer->changes());
        $this->assertSame(0, $DB->count_records(policy::TABLE));
        $this->assertSame(3, $importer->apply(0));
        $this->assertSame(9, config::number('draftdays'));
        $this->assertSame(0, $DB->count_records(policy::TABLE, ['enabled' => 1]));
        $this->assertCount(1, $importer->waiting());
        $this->assertSame([], (new policy_importer(policy_file::read($text)))->changes());
        $this->assertSame(1, $DB->count_records(audit_log::TABLE, ['actiontype' => 'policy_import']));
    }

    /**
     * A name that the form accepts can be exported and imported.
     *
     * @dataProvider names
     * @param string $name
     */
    public function test_names_of_the_form(string $name): void {
        global $DB;
        $data = ['name' => clean_param($name, PARAM_RAW_TRIMMED), 'policytype' => 'course', 'categoryid' => 0, 'basis' => 'enddate',
            'inactivedays' => 400, 'maxenrolments' => -1, 'actionstage' => 'archive', 'keepbackups' => 1, 'maxagedays' => 0,
            'gracedays' => 14];
        policy::save((object) $data, 0);
        $text = policy_file::export();
        $this->assertSame([], (new policy_importer(policy_file::read($text)))->changes());
        $DB->delete_records(policy::TABLE);
        (new policy_importer(policy_file::read($text)))->apply(0);
        $this->assertSame([trim($name)], $DB->get_fieldset(policy::TABLE, 'name'));
    }

    /**
     * Names of policies.
     *
     * @return array[]
     */
    public static function names(): array {
        return [['Hide p<0.05'], ['<b>Ann</b> & Bob'], ["  Kurse \u{00fc}ber 5 Jahre  "], ['a > b < c'], ['<script>x</script>']];
    }

    /**
     * A change switches a policy off, "enabled: false" too, and policies that are not in the file stay.
     */
    public function test_changes(): void {
        $changed = $this->policy('archive');
        $off = $this->policy('notice');
        $extra = $this->policy('prune');
        $data = json_decode(policy_file::export(), true);
        $data['policies'] = array_values(array_filter($data['policies'], fn($row) => $row['type'] === 'course'));
        $data['policies'][0]['inactivedays'] = 400;
        $data['policies'][1]['enabled'] = false;
        $importer = new policy_importer(policy_file::read(json_encode($data)));
        $this->assertSame(['change', 'off', 'extra'], array_column($importer->changes(), 'action'));
        $importer->apply(0);
        $this->assertSame(400, policy::get($changed->record->id)->record->inactivedays);
        $this->assertSame(0, policy::get($changed->record->id)->record->enabled);
        $this->assertSame(0, policy::get($off->record->id)->record->enabled);
        $this->assertSame(1, policy::get($extra->record->id)->record->enabled);
    }

    /**
     * Switching on needs a preview by the same person.
     */
    public function test_approval(): void {
        global $USER;
        $this->policy('archive');
        $text = policy_file::export();
        policy::all()[array_key_first(policy::all())]->disable();
        $importer = new policy_importer(policy_file::read($text));
        $preview = $importer->preview((int) $USER->id);
        $this->assertSame(['Policy archive'], array_keys($preview->previews));
        $this->assertSame(['Policy archive'], $importer->approve($preview->code, (int) $USER->id));
        $this->assertSame([], $importer->waiting());
    }
}

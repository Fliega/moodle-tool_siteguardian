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

namespace tool_siteguardian\form;

use tool_siteguardian\lifecycle\policy;

/**
 * Form for a policy, shown in a dialogue.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy_form extends \core_form\dynamic_form {
    #[\Override]
    protected function definition() {
        $form = $this->_form;
        $form->addElement('hidden', 'id', 0);
        $form->setType('id', PARAM_INT);

        $form->addElement('text', 'name', get_string('policy_name', 'tool_siteguardian'), ['size' => 50, 'maxlength' => 255]);
        // Not PARAM_TEXT, which cuts a name such as "p<0.05". Every output escapes the name.
        $form->setType('name', PARAM_RAW_TRIMMED);
        $form->addRule('name', null, 'required', null, 'client');

        $form->addElement('select', 'policytype', get_string('policy_type', 'tool_siteguardian'), [
            policy::COURSE => get_string('policy_type_course', 'tool_siteguardian'),
            policy::BACKUP => get_string('policy_type_backup', 'tool_siteguardian'),
        ]);

        $stages = [];
        foreach (['archive', 'notice', 'delete'] as $stage) {
            $stages[$stage] = get_string('stage_' . $stage, 'tool_siteguardian');
        }
        $form->addElement('select', 'actionstage', get_string('policy_stage', 'tool_siteguardian'), $stages);
        $form->addHelpButton('actionstage', 'policy_stage', 'tool_siteguardian');
        $form->hideIf('actionstage', 'policytype', 'eq', policy::BACKUP);

        $categories = [0 => get_string('allcategories', 'tool_siteguardian')] + \core_course_category::make_categories_list();
        $form->addElement('autocomplete', 'categoryid', get_string('category'), $categories);

        $bases = [];
        foreach (policy::BASES as $basis) {
            $bases[$basis] = get_string('basis_' . $basis, 'tool_siteguardian');
        }
        $form->addElement('select', 'basis', get_string('policy_basis', 'tool_siteguardian'), $bases);
        $form->hideIf('basis', 'policytype', 'eq', policy::BACKUP);

        $this->add_number('inactivedays', 365);
        $this->add_number('maxenrolments', -1);
        $form->hideIf('maxenrolments', 'policytype', 'eq', policy::BACKUP);
        $this->add_number('gracedays', 14);
        $form->hideIf('gracedays', 'policytype', 'eq', policy::BACKUP);
        $form->hideIf('gracedays', 'actionstage', 'eq', 'archive');
        $this->add_number('keepbackups', 1);
        $form->hideIf('keepbackups', 'policytype', 'eq', policy::COURSE);
        $this->add_number('maxagedays', 0);
        $form->hideIf('maxagedays', 'policytype', 'eq', policy::COURSE);
    }

    /**
     * Adds a field for a number.
     *
     * @param string $name
     * @param int $default
     */
    private function add_number(string $name, int $default): void {
        $form = $this->_form;
        $form->addElement('text', $name, get_string('policy_' . $name, 'tool_siteguardian'), [
            'size' => 6, 'inputmode' => 'numeric',
        ]);
        $form->setType($name, PARAM_INT);
        $form->setDefault($name, $default);
        $form->addHelpButton($name, 'policy_' . $name, 'tool_siteguardian');
    }

    #[\Override]
    public function validation($data, $files) {
        return parent::validation($data, $files) + policy::validate((object) $data);
    }

    #[\Override]
    protected function get_context_for_dynamic_submission(): \context {
        return \core\context\system::instance();
    }

    #[\Override]
    protected function check_access_for_dynamic_submission(): void {
        $context = $this->get_context_for_dynamic_submission();
        require_capability('tool/siteguardian:view', $context);
        require_capability('tool/siteguardian:managepolicies', $context);
    }

    #[\Override]
    public function process_dynamic_submission() {
        global $USER;
        return ['id' => policy::save($this->get_data(), (int) $USER->id)];
    }

    #[\Override]
    public function set_data_for_dynamic_submission(): void {
        $id = $this->optional_param('id', 0, PARAM_INT);
        if ($id) {
            $record = clone policy::get($id)->record;
            if ($record->policytype === policy::BACKUP) {
                unset($record->actionstage);
            }
            $this->set_data($record);
        }
    }

    #[\Override]
    protected function get_page_url_for_dynamic_submission(): \moodle_url {
        return new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => 'lifecycle']);
    }
}

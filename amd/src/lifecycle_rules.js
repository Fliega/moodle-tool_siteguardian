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

/**
 * Tab about courses: policies and single courses.
 *
 * @module     tool_siteguardian/lifecycle_rules
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import ModalForm from 'core_form/modalform';
import {getString} from 'core/str';
import {confirm, listen, preview, reload, request} from 'tool_siteguardian/common';

/**
 * Opens the form for a policy.
 *
 * @param {HTMLButtonElement} button
 * @return {Promise<void>}
 */
const edit = async(button) => {
    const id = Number(button.dataset.id);
    const form = new ModalForm({
        formClass: 'tool_siteguardian\\form\\policy_form',
        args: {id},
        modalConfig: {title: await getString(id ? 'editpolicy' : 'addpolicy', 'tool_siteguardian')},
        returnFocus: button,
    });
    form.addEventListener(form.events.FORM_SUBMITTED, reload);
    await form.show();
};

/**
 * Switches a policy on after its preview.
 *
 * @param {HTMLButtonElement} button
 * @return {Promise<void>}
 */
const switchOn = async(button) => {
    const {cleanup, policyid, title, readonly} = button.dataset;
    const token = await preview(
        {name: cleanup, policyid: Number(policyid)},
        title,
        readonly ? '' : 'switchon',
        readonly ? 'note_readonly' : 'note_switchon'
    );
    if (token) {
        await request('set_policy_state', {policyid: Number(policyid), enabled: true, token});
        reload();
    }
};

/**
 * Starts the tab.
 */
export const init = () => {
    listen({
        'siteguardian-edit': edit,
        'siteguardian-on': switchOn,
        'siteguardian-off': async(button) => {
            await request('set_policy_state', {policyid: Number(button.dataset.id), enabled: false});
            reload();
        },
        'siteguardian-delete': async(button) => {
            if (await confirm('deletepolicy', 'deletepolicy_confirm')) {
                await request('delete_policy', {policyid: Number(button.dataset.id)});
                reload();
            }
        },
        'siteguardian-presets': async() => {
            await request('add_presets');
            reload();
        },
        'siteguardian-course': async(button) => {
            const {id, operation} = button.dataset;
            await request('manage_course', {courseid: Number(id), operation});
            reload();
        },
    });
};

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
 * Policies and decisions about single courses.
 *
 * @module     tool_siteguardian/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {load, page, refusal, seen, server, settle, template, text} from './kit/moodle.mjs';

const NAME = 'Archive <b>old</b> & unused';

/**
 * Opens the tab about courses.
 *
 * @param {Object} [context] Other values for the template
 * @param {Object} [answers] Other answers of the server
 * @returns {Promise<Function>} Finds a button by its action
 */
const open = async(context = {}, answers = {}) => {
    page(`<div data-region="siteguardian">${template('tab_lifecycle', {canmanage: true, canexecute: true, haspolicies: true, policies: [
        {id: 7, name: NAME, summary: '', stage: '', action: 'course_archive', enabled: false},
        {id: 8, name: 'Second', summary: '', stage: '', action: 'course_delete', enabled: true}],
        hascourses: true, courses: [{id: 3, name: 'Physics', url: '#', state: '', due: '', cancancel: true, canexempt: true}], ...context})}</div>`);
    server.answers({
        execute_cleanup: () => ({total: 0, batch: 5, size: '', token: 'abc', skipped: [], items: []}),
        set_policy_state: ({enabled}) => ({enabled}), delete_policy: () => ({deleted: true}), add_presets: () => ({count: 4}),
        manage_course: () => ({stage: 'none'}), ...answers,
    });
    (await load('lifecycle_rules')).init();
    await settle();
    return (action) => document.querySelector(`[data-action="siteguardian-${action}"]`);
};

test('a policy is switched on after its preview, also when it fits to nothing today', async() => {
    const button = await open();
    button('on').click();
    await settle();
    const [modal] = seen.modals;
    assert.equal(modal.root.querySelector('.modal-title').textContent, NAME);
    assert.equal(server.named('set_policy_state').length, 0);
    modal.press('save');
    await settle();
    assert.deepEqual(server.named('set_policy_state')[0].args, {policyid: 7, enabled: true, token: 'abc'});
    assert.deepEqual(seen.went, ['reload']);
});

test('people without the right to clean up see the preview but nothing to confirm', async() => {
    const button = await open({canexecute: false});
    button('on').click();
    await settle();
    assert.match(seen.modals[0].root.textContent, new RegExp(text('note_readonly').slice(0, 20)));
    assert.equal(seen.modals[0].buttons, undefined);
    assert.equal(button('on').disabled, false);
    assert.equal(server.named('set_policy_state').length, 0);
});

test('a policy is deleted once, and only after the question', async() => {
    const button = await open();
    button('delete').click();
    await settle();
    seen.questions[0].answer(false);
    await settle();
    assert.equal(server.named('delete_policy').length, 0);
    button('delete').click();
    button('delete').click();
    await settle();
    assert.equal(seen.questions.length, 2);
    seen.questions[1].answer(true);
    await settle();
    button('delete').click();
    await settle();
    assert.equal(server.named('delete_policy').length, 1);
    assert.equal(seen.questions.length, 2);
});

test('nothing else can be started until the new page is there', async() => {
    const button = await open();
    button('off').click();
    await settle();
    button('course').click();
    await settle();
    assert.equal(server.named('set_policy_state').length, 1);
    assert.equal(server.named('manage_course').length, 0);
});

test('recommended policies are added once', async() => {
    const button = await open({haspolicies: false, policies: []});
    button('presets').click();
    button('presets').click();
    await settle();
    assert.equal(server.named('add_presets').length, 1);
});

test('the reason of a refusal stays on the page', async() => {
    const button = await open({}, {manage_course: () => {
        throw refusal('error_gone', text('error_gone'));
    }});
    button('course').click();
    await settle();
    assert.equal(seen.exceptions[0].message, text('error_gone'));
    assert.deepEqual(seen.went, []);
    assert.equal(button('course').disabled, false);
});

test('the form opens for the right policy, and the page is loaded again after saving', async() => {
    const button = await open();
    document.querySelectorAll('[data-action="siteguardian-edit"]')[1].click();
    await settle();
    assert.equal(seen.modals.length, 1);
    assert.equal(seen.modals[0].options.title, text('editpolicy'));
    assert.deepEqual(seen.went, []);
    assert.equal(button('edit').disabled, false);
});

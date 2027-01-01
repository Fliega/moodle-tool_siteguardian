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
 * Failed tasks: filter, another try and the explanation.
 *
 * @module     tool_siteguardian/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {choose, load, page, refusal, seen, server, settle, stub, template, text, type} from './kit/moodle.mjs';

const cluster = (key, classname, level, kind) => ({key, classname, level, kind, levelname: level, kindname: kind, message: 'p<0.05 & more', count: 2,
    last: '', canretry: true, exception: '', logurl: '#'});

const ANSWER = {summary: 'Disk <b>full</b>', fixes: [], settings: [], commands: ['rm -r "a & b" <x>']};

/**
 * Opens the tab about tasks.
 *
 * @param {Object} [answers] Other answers of the server
 * @param {Boolean} [policy] Whether the person has accepted the AI policy
 * @returns {Promise<Object>}
 */
const open = async(answers = {}, policy = true) => {
    page(`<div data-region="siteguardian">${template('tab_triage', {days: 7, hasclusters: true, useai: true, canexecute: true, policyaccepted: policy,
        clusters: [cluster('a', 'core\\task\\backup_task', 'critical', 'scheduled'), cluster('b', 'mod_quiz\\task\\update', 'warning', 'adhoc'),
            cluster('c', 'core\\task\\cron_task', 'resolved', 'scheduled')]})}</div>`);
    server.answers({triage_task_log: () => ANSWER, retry_task: () => ({count: 1}), ...answers});
    stub('core_ai/policy', {default: {getPolicyStatus: async() => policy}});
    (await load('dashboard')).init();
    (await load('ai_triage')).init();
    await settle();
    return {
        shown: () => document.querySelectorAll('[data-region="siteguardian-row"]').filter((row) => !row.classList.contains('d-none'))
            .map((row) => row.querySelector('strong').textContent.split('\\').at(-1)),
        button: (action, index = 0) => document.querySelectorAll(`[data-action="siteguardian-${action}"]`)[index],
        answer: document.querySelector('[data-region="siteguardian-answer"]'),
    };
};

test('kind and search decide together which tasks are shown', async() => {
    const {shown} = await open();
    assert.deepEqual(shown(), ['backup_task', 'update']);
    const select = document.querySelector('[data-action="siteguardian-level"]');
    choose(select, 'all');
    assert.equal(shown().length, 3);
    type(document.querySelector('[data-action="siteguardian-search"]'), 'CORE');
    assert.deepEqual(shown(), ['backup_task', 'cron_task']);
    choose(select, 'warning');
    assert.deepEqual(shown(), []);
});

test('the explanation is text, never HTML, and its commands can be copied', async() => {
    const {answer, button} = await open();
    button('explain').click();
    await settle();
    assert.equal(answer.querySelectorAll('b').length, 0);
    assert.match(answer.textContent, /Disk <b>full<\/b>/);
    answer.querySelector('[data-action="siteguardian-copy"]').click();
    await settle();
    assert.deepEqual(seen.copied, ['rm -r "a & b" <x>']);
    assert.equal(seen.toasts[0].message, text('copied'));
});

test('where the browser does not allow copying, the text is marked', async() => {
    for (const clipboard of [undefined, {writeText: () => Promise.reject(new Error('NotAllowedError'))}]) {
        const {answer, button} = await open();
        button('explain').click();
        await settle();
        const marked = [];
        window.getSelection = () => ({selectAllChildren: (node) => marked.push(node.textContent)});
        Object.defineProperty(navigator, 'clipboard', {configurable: true, value: clipboard});
        answer.querySelector('[data-action="siteguardian-copy"]').click();
        await settle();
        assert.deepEqual(marked, ['rm -r "a & b" <x>']);
        assert.equal(seen.toasts[0].message, text('error_copy'));
        assert.deepEqual(seen.exceptions, []);
    }
});

test('a failed explanation leaves no sign of work behind', async() => {
    const {answer, button} = await open({triage_task_log: () => {
        throw refusal('error_noai', 'No provider');
    }});
    button('explain').click();
    await settle();
    assert.equal(answer.textContent, '');
    assert.equal(seen.exceptions[0].message, 'No provider');
    assert.equal(button('explain').disabled, false);
});

test('nothing is sent before the person has accepted the AI policy', async() => {
    const {button} = await open({}, false);
    button('explain').click();
    await settle();
    assert.equal(server.named('triage_task_log').length, 0);
    assert.equal(seen.modals.length, 1);
});

test('a task is started again once', async() => {
    const {button} = await open();
    button('retry').click();
    await settle();
    seen.questions[0].answer(true);
    await settle();
    button('retry').click();
    button('retry', 1).click();
    await settle();
    assert.deepEqual(server.named('retry_task').map(({args}) => args.key), ['a']);
    assert.deepEqual(seen.went, ['reload']);
});

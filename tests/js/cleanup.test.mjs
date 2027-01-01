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
 * Scans, previews and cleanups, also with a server that does not answer.
 *
 * @module     tool_siteguardian/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {mock, test} from 'node:test';
import {load, page, refusal, seen, server, settle, template, text, type} from './kit/moodle.mjs';

const EVIL = '<img src=x onerror=alert(1)> A & B';

const PREVIEW = {total: 3, batch: 2, size: '5 MB', token: 'abc', skipped: ['Used lately: 2'], items: [
    {label: EVIL, detail: 'p<0.05', size: '3 MB'}, {label: 'Draft 2', detail: '', size: '2 MB'}]};

/**
 * Opens the tab about files.
 *
 * @param {Object} [answers] Other answers of the server
 * @returns {Promise<Object>}
 */
const open = async(answers = {}) => {
    const tab = template('tab_storage', {hasscan: true, canexecute: true, areas: [], types: [], backupfiles: 1, backupsize: '1 MB', backupreclaim: '0',
        cleanups: [{action: 'orphaned_drafts', title: EVIL, description: '', items: 3, size: '5 MB'}],
        large: [{id: 5, name: 'lecture.mp4', size: '1 GB', type: 'mod_resource', course: 'Biology', url: '#', told: '', cannotify: true}],
        largecount: 1, largesize: '1 GB', largelimit: 250});
    page(`<div data-region="siteguardian"><button data-action="siteguardian-scan" data-scans="storage,tasks,cache">Check now</button>${tab}</div>`);
    server.answers({
        run_scan: () => ({timecreated: 1}),
        execute_cleanup: ({dryrun}) => (dryrun ? PREVIEW : {total: 2, failed: 0, size: '5 MB'}),
        notify_owner: () => ({count: 2}),
        ...answers,
    });
    (await load('dashboard')).init();
    (await load('storage_forensics')).init();
    await settle();
    const button = (action) => document.querySelector(`[data-action="siteguardian-${action}"]`);
    return {scan: button('scan'), preview: button('preview'), notify: button('notify')};
};

/** Requests that really clean up. */
const runs = () => server.named('execute_cleanup').filter(({args}) => !args.dryrun);

test('a cleanup is previewed, confirmed and scanned again', async() => {
    const {preview} = await open();
    preview.click();
    await settle();
    const [modal] = seen.modals;
    assert.equal(modal.root.querySelectorAll('img').length, 0);
    assert.match(modal.root.textContent, /onerror=alert\(1\)> A & B/);
    assert.match(modal.root.textContent, /p<0\.05/);
    assert.equal(runs().length, 0);
    modal.press('save');
    await settle();
    assert.deepEqual(runs().map(({args}) => [args.name, args.token]), [['orphaned_drafts', 'abc']]);
    assert.deepEqual(server.named('run_scan').map(({args}) => args.section), ['storage']);
    assert.deepEqual(seen.went, ['reload']);
});

test('closing the preview changes nothing and gives the button back', async() => {
    const {preview} = await open();
    preview.click();
    await settle();
    seen.modals[0].hide();
    await settle();
    assert.equal(runs().length, 0);
    assert.equal(preview.disabled, false);
    assert.deepEqual(seen.pending, []);
    assert.deepEqual(seen.exceptions, []);
});

test('a second click cleans up neither during the work nor until the new page is there', async() => {
    const {preview} = await open();
    preview.click();
    preview.click();
    await settle();
    assert.equal(server.named('execute_cleanup').length, 1);
    seen.modals[0].press('save');
    await settle();
    preview.click();
    await settle();
    assert.equal(runs().length, 1);
    assert.equal(server.named('execute_cleanup').length, 2);
    assert.equal(preview.disabled, true);
});

test('failures are named, with their number', async() => {
    const {preview} = await open({execute_cleanup: ({dryrun}) => (dryrun ? PREVIEW : {total: 1, failed: 2, size: ''})});
    preview.click();
    await settle();
    seen.modals[0].press('save');
    await settle();
    assert.equal(seen.toasts[0].message, text('donefailed', undefined, {total: 1, failed: 2, size: ''}));
});

test('a scan that fails after the cleanup does not look like a failed cleanup', async() => {
    const {preview} = await open({run_scan: () => {
        throw refusal('error_busy');
    }});
    preview.click();
    await settle();
    seen.modals[0].press('save');
    await settle();
    assert.deepEqual(seen.exceptions, []);
    assert.deepEqual(seen.went, ['reload']);
});

for (const state of ['refused', 'down', 'garbage']) {
    test(`a server that is ${state} gives a readable message and the button back`, async() => {
        const {preview} = await open();
        server.state = state;
        preview.click();
        await settle();
        assert.deepEqual(seen.alerts.map(({message}) => message), [text('error_noanswer')]);
        assert.deepEqual(seen.exceptions, []);
        assert.equal(preview.disabled, false);
        assert.deepEqual(seen.went, []);
    });
}

test('a server that never answers does not block the button for ever', async() => {
    const {notify, preview} = await open();
    mock.timers.enable({apis: ['setTimeout']});
    try {
        server.state = 'hanging';
        preview.click();
        await settle();
        // A cleanup may take minutes.
        mock.timers.tick(5 * 60 * 1000);
        await settle();
        assert.equal(preview.disabled, true);
        assert.deepEqual(seen.alerts, []);
        mock.timers.tick(5 * 60 * 1000);
        await settle();
        assert.equal(preview.disabled, false);
        assert.equal(seen.alerts.length, 1);
        notify.click();
        await settle();
        seen.questions.at(-1).answer(true);
        await settle();
        mock.timers.tick(2 * 60 * 1000);
        await settle();
        assert.equal(notify.disabled, false);
        assert.equal(seen.alerts.length, 2);
    } finally {
        mock.timers.reset();
    }
});

test('after the end of the session Moodle opens the sign-in page', async() => {
    const {preview} = await open();
    server.state = 'loggedout';
    preview.click();
    await settle();
    assert.equal(seen.signin.length, 1);
    assert.deepEqual(seen.alerts, []);
});

test('an answer of Moodle is shown as it is', async() => {
    const {preview} = await open({execute_cleanup: () => {
        throw refusal('error_token', 'The preview is too old');
    }});
    preview.click();
    await settle();
    assert.equal(seen.exceptions[0].message, 'The preview is too old');
    assert.deepEqual(seen.alerts, []);
});

test('one part that cannot be scanned does not keep the others from it', async() => {
    const {scan} = await open({run_scan: ({section}) => {
        if (section === 'tasks') {
            throw refusal('error_busy', 'Busy');
        }
        return {timecreated: 1};
    }});
    scan.click();
    await settle(40);
    assert.deepEqual(server.named('run_scan').map(({args}) => args.section), ['storage', 'tasks', 'cache']);
    assert.equal(seen.exceptions[0].message, 'Busy');
    assert.equal(scan.textContent, 'Check now');
    assert.equal(scan.disabled, false);
    assert.deepEqual(seen.went, []);
});

test('teachers are told only after the question', async() => {
    const {notify} = await open();
    notify.click();
    await settle();
    seen.questions[0].answer(false);
    await settle();
    assert.equal(server.named('notify_owner').length, 0);
    notify.click();
    await settle();
    seen.questions.at(-1).answer(true);
    await settle();
    assert.deepEqual(server.named('notify_owner').map(({args}) => args.fileid), [5]);
    assert.deepEqual(seen.went, ['reload']);
});

test('with nobody to tell, the page says so and stays', async() => {
    const {notify} = await open({notify_owner: () => ({count: 0})});
    notify.click();
    await settle();
    seen.questions[0].answer(true);
    await settle();
    assert.equal(seen.toasts[0].message, text('notifiednobody'));
    assert.deepEqual(seen.went, []);
    assert.equal(notify.disabled, false);
});

test('boxes and buttons below a list belong together, and a search survives a reload', async() => {
    const row = (name) => `<tr data-region="siteguardian-row"><td><input type="checkbox" class="siteguardian-check" data-region="siteguardian-item" value="${name}"
        checked></td><td>${name}</td></tr>`;
    page(`<div data-region="siteguardian"><div data-region="siteguardian-filter"><input data-action="siteguardian-search" value="phys">
        <div data-region="siteguardian-choice"><table><tr><th><input type="checkbox" class="siteguardian-check" data-action="siteguardian-all"></th></tr>
        ${row('Physics')}${row('Biology')}</table><button data-action="siteguardian-preview" data-cleanup="shell_archive" data-choice="1" data-title="Archive"
        disabled>Archive</button></div></div></div>`);
    server.answers({execute_cleanup: () => PREVIEW});
    (await load('dashboard')).init();
    const [physics, biology] = document.querySelectorAll('[data-region="siteguardian-item"]');
    const hidden = () => document.querySelectorAll('[data-region="siteguardian-row"]').map((one) => one.classList.contains('d-none'));
    assert.deepEqual(hidden(), [false, true]);
    assert.deepEqual([physics.checked, biology.checked], [false, false]);
    type(document.querySelector('[data-action="siteguardian-search"]'), '');
    assert.deepEqual(hidden(), [false, false]);
    const all = document.querySelector('[data-action="siteguardian-all"]');
    const button = document.querySelector('button');
    physics.click();
    assert.deepEqual([button.disabled, all.checked, all.indeterminate], [false, false, true]);
    button.click();
    await settle();
    assert.deepEqual(server.named('execute_cleanup')[0].args.ids, ['Physics']);
});

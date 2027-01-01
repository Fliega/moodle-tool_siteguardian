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
 * Token and test message for the monitoring server.
 *
 * @module     tool_siteguardian/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {load, page, seen, server, settle, template} from './kit/moodle.mjs';

/**
 * Opens the tab about monitoring.
 *
 * @param {Boolean} hastoken
 * @returns {Promise<Function>} Finds a button by its action
 */
const open = async(hastoken) => {
    page(`<div data-region="siteguardian">${template('tab_monitoring', {metricsenabled: true, hastoken, canconnect: true, metricsurl: 'https://x', scrape: 'job: moodle',
        webhook: true, commands: [{name: 'Check', command: 'php check.php'}], payload: '{}'})}</div>`);
    let number = 0;
    server.answers({manage_token: ({delete: remove}) => ({token: remove ? '' : `token${++number}`}), test_webhook: () => ({ok: true})});
    (await load('dashboard')).init();
    await settle();
    return (action) => document.querySelector(`[data-action="siteguardian-${action}"]`);
};

test('the first token needs no question, but replacing it does', async() => {
    const button = await open(false);
    button('token').click();
    await settle();
    assert.equal(document.querySelector('[data-region="siteguardian-token-text"]').textContent, 'token1');
    assert.equal(document.querySelector('[data-region="siteguardian-token"]').classList.contains('d-none'), false);
    button('copy').click();
    await settle();
    assert.deepEqual(seen.copied, ['token1']);
    // The second click would make the token that was just copied useless.
    button('token').click();
    await settle();
    seen.questions[0].answer(false);
    await settle();
    assert.equal(server.named('manage_token').length, 1);
});

test('a token is deleted after the question', async() => {
    const button = await open(true);
    button('token-delete').click();
    await settle();
    seen.questions[0].answer(true);
    await settle();
    assert.deepEqual(server.named('manage_token').map(({args}) => args.delete), [true]);
    assert.deepEqual(seen.went, ['reload']);
});

test('one click sends one test message', async() => {
    const button = await open(true);
    button('webhook').click();
    await settle();
    button('webhook').click();
    await settle();
    assert.equal(server.named('test_webhook').length, 1);
});

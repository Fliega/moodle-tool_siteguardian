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
 * Dashboard: scans, previews and lists that can be filtered.
 *
 * @module     tool_siteguardian/dashboard
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {getString} from 'core/str';
import {confirm, copy, execute, listen, preview, reload, request} from 'tool_siteguardian/common';

/** Scan that shows the result of a cleanup. */
const SECTIONS = {
    'role_revocation': 'security',
    'shell_archive': 'lifecycle',
    'shell_delete': 'lifecycle',
    'course_archive': 'lifecycle',
    'course_notice': 'lifecycle',
    'course_delete': 'lifecycle',
};

/**
 * Runs all scans, one request each, so that none takes too long. The button tells how far it is.
 *
 * @param {HTMLButtonElement} button
 * @return {Promise<void>}
 */
const scan = async(button) => {
    const sections = button.dataset.scans.split(',');
    const title = button.textContent;
    let failed = null;
    try {
        for (const [index, section] of sections.entries()) {
            button.textContent = await getString('scanning', 'tool_siteguardian', {done: index + 1, total: sections.length});
            try {
                await request('run_scan', {section});
            } catch (error) {
                // One part that fails must not keep the others from being checked.
                failed = failed || error;
            }
        }
        if (failed) {
            throw failed;
        }
        reload();
    } finally {
        button.textContent = title;
    }
};

/**
 * Previews a cleanup and runs it after the confirmation.
 *
 * @param {HTMLButtonElement} button
 * @return {Promise<void>}
 */
const cleanup = async(button) => {
    const {cleanup: name, policyid, choice, title, readonly} = button.dataset;
    const args = {name, policyid: Number(policyid || 0)};
    const ids = choice
        ? [...button.closest('[data-region="siteguardian-choice"]').querySelectorAll('[data-region="siteguardian-item"]:checked')]
            .map((box) => box.value)
        : [];
    const token = await preview({...args, ids}, title, readonly ? '' : 'runnow', `note_${name}`);
    if (token) {
        await execute(args, token, SECTIONS[name] || 'storage');
    }
};

/**
 * Shows only the rows that contain a text.
 *
 * @param {HTMLInputElement} input
 */
const search = (input) => {
    const text = input.value.trim().toLowerCase();
    input.closest('[data-region="siteguardian-filter"]').querySelectorAll('[data-region="siteguardian-row"]').forEach((row) => {
        row.classList.toggle('d-none', !row.textContent.toLowerCase().includes(text) || row.dataset.hidden === '1');
    });
};

/**
 * Keeps the boxes and the buttons below a list together.
 *
 * @param {HTMLInputElement} box
 */
const choose = (box) => {
    const region = box.closest('[data-region="siteguardian-choice"]');
    if (!region) {
        return;
    }
    const boxes = [...region.querySelectorAll('[data-region="siteguardian-item"]:not(:disabled)')];
    const all = region.querySelector('[data-action="siteguardian-all"]');
    if (box === all) {
        boxes.forEach((item) => {
            item.checked = all.checked;
        });
    }
    const count = boxes.filter((item) => item.checked).length;
    all.checked = count > 0 && count === boxes.length;
    all.indeterminate = count > 0 && count < boxes.length;
    region.querySelectorAll('button[data-choice]').forEach((button) => {
        button.disabled = count === 0;
    });
};

/**
 * Starts the page.
 */
export const init = () => {
    const root = document.querySelector('[data-region="siteguardian"]');
    if (!root) {
        return;
    }
    listen({
        'siteguardian-scan': scan,
        'siteguardian-preview': cleanup,
        'siteguardian-accept': async(button) => {
            if (await confirm('accept', 'accept_confirm')) {
                await request('accept_baseline', {hash: button.dataset.hash});
                reload();
            }
        },
        'siteguardian-token': async(button) => {
            if (button.dataset.replace && !await confirm('token_create', 'token_replace')) {
                return;
            }
            const {token} = await request('manage_token', {'delete': false});
            root.querySelector('[data-region="siteguardian-token-text"]').textContent = token;
            root.querySelector('[data-region="siteguardian-token"]').classList.remove('d-none');
            button.dataset.replace = '1';
        },
        'siteguardian-token-delete': async() => {
            if (await confirm('token_delete', 'token_delete_confirm')) {
                await request('manage_token', {'delete': true});
                reload();
            }
        },
        'siteguardian-webhook': async() => {
            await request('test_webhook');
            reload();
        },
        'siteguardian-pin': async(button) => {
            if (await confirm('pin', 'pin_confirm')) {
                await request('pin_config', {hash: button.dataset.hash});
                reload();
            }
        },
        'siteguardian-copy': async(button) => {
            // Every one of these buttons stands behind the text that it copies.
            const place = button.parentElement.querySelector('code, pre');
            await copy(button.dataset.text || place.textContent, place);
        },
    });
    root.addEventListener('input', (event) => {
        if (event.target.matches('[data-action="siteguardian-search"]')) {
            search(event.target);
        }
    });
    root.addEventListener('change', (event) => {
        if (event.target.matches('.siteguardian-check')) {
            choose(event.target);
        }
    });
    // Browsers keep boxes checked when a page is loaded again, but the buttons would be blocked.
    root.querySelectorAll('.siteguardian-check').forEach((box) => {
        box.checked = false;
    });
    // They also keep the text of a search, so it has to be applied again.
    root.querySelectorAll('[data-action="siteguardian-search"]').forEach((input) => search(input));
};

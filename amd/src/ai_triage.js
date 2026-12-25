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
 * Tab about failed tasks: filter, another try and the explanation of the AI provider.
 *
 * @module     tool_siteguardian/ai_triage
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import PolicyModal from 'core_ai/policymodal';
import Policy from 'core_ai/policy';
import Templates from 'core/templates';
import {confirm, listen, reload, request, toast} from 'tool_siteguardian/common';

/**
 * Shows only problems of one kind.
 *
 * @param {HTMLSelectElement} select
 */
const filter = (select) => {
    const wanted = select.value;
    const region = select.closest('[data-region="siteguardian-filter"]');
    region.querySelectorAll('[data-region="siteguardian-row"]').forEach((row) => {
        const {level, kind} = row.dataset;
        const fits = wanted === 'all' || wanted === level || level !== 'resolved' && (wanted === 'open' || wanted === kind);
        row.dataset.hidden = fits ? '0' : '1';
    });
    // The search decides together with this filter which rows stay.
    region.querySelector('[data-action="siteguardian-search"]').dispatchEvent(new Event('input', {bubbles: true}));
};

/**
 * Asks the AI provider. The AI policy of the site has to be accepted first.
 *
 * @param {HTMLButtonElement} button
 * @return {Promise<void>}
 */
const explain = async(button) => {
    const root = document.querySelector('[data-region="siteguardian-triage"]');
    if (!root.dataset.policyaccepted && !await Policy.getPolicyStatus(window.M.cfg.userId)) {
        await PolicyModal.create({});
        return;
    }
    const place = root.querySelector('[data-region="siteguardian-answer"]');
    const loading = await Templates.renderForPromise('core/loading', {});
    await Templates.replaceNodeContents(place, loading.html, loading.js);
    try {
        const answer = await request('triage_task_log', {key: button.dataset.key});
        const {html, js} = await Templates.renderForPromise('tool_siteguardian/diagnosis', {
            title: button.dataset.title,
            ...answer,
            hasfixes: answer.fixes.length > 0,
            hassettings: answer.settings.length > 0,
            hascommands: answer.commands.length > 0,
        });
        await Templates.replaceNodeContents(place, html, js);
    } catch (error) {
        await Templates.replaceNodeContents(place, '', '');
        throw error;
    }
};

/**
 * Starts the tab.
 */
export const init = () => {
    listen({
        'siteguardian-explain': explain,
        'siteguardian-retry': async(button) => {
            if (!await confirm('retry', 'retry_confirm')) {
                return;
            }
            const {count} = await request('retry_task', {key: button.dataset.key});
            await toast('retried', count);
            reload();
        },
        'siteguardian-copy': async(button) => {
            await navigator.clipboard.writeText(button.dataset.text);
            await toast('copied');
        },
    });
    const select = document.querySelector('[data-action="siteguardian-level"]');
    if (select) {
        select.addEventListener('change', () => filter(select));
        filter(select);
    }
};

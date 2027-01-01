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
 * Parts that all tabs use: requests, the preview of a cleanup and its confirmation.
 *
 * @module     tool_siteguardian/common
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {call as fetchMany} from 'core/ajax';
import ModalSaveCancel from 'core/modal_save_cancel';
import ModalEvents from 'core/modal_events';
import ModalCancel from 'core/modal_cancel';
import {alert as showAlert, exception as showException, saveCancelPromise} from 'core/notification';
import Pending from 'core/pending';
import {getString} from 'core/str';
import Templates from 'core/templates';
import {add as addToast} from 'core/toast';

const COMPONENT = 'tool_siteguardian';

/** Longest wait for an answer in milliseconds. */
const PATIENCE = 2 * 60 * 1000;

/** The same for scans and cleanups, which take minutes on a large site. */
const LONG = 10 * 60 * 1000;

/** Texts for a server that does not answer. They are read in advance, because then the server cannot send them any more. */
let silence = null;

/** Whether the page is about to be loaded again. */
let leaving = false;

/**
 * Calls a web service of this plugin.
 *
 * @param {String} name Name without the component
 * @param {Object} args
 * @return {Promise<Object>}
 */
export const request = async(name, args = {}) => {
    const wait = ['run_scan', 'execute_cleanup'].includes(name) ? LONG : PATIENCE;
    try {
        return await fetchMany([{methodname: `${COMPONENT}_${name}`, args}], true, true, false, wait)[0];
    } catch (error) {
        if (error?.errorcode) {
            throw error;
        }
        // Not an answer of Moodle: no connection, a proxy with a page of its own, or nothing within the time.
        throw Object.assign(new Error(String(error?.message ?? error)), {silent: true});
    }
};

/**
 * Tells what went wrong.
 *
 * @param {Error|Object} error
 */
const complain = async(error) => {
    if (!error?.silent) {
        showException(error);
        return;
    }
    const [title, text] = await silence;
    showAlert(title, text);
};

/** Tells the test browser that the page is working, as long as one action runs. */
let pending = null;

/** Number of actions that run at the moment. */
let running = 0;

/**
 * Counts an action that starts or continues.
 */
const start = () => {
    running++;
    pending = pending || new Pending(`${COMPONENT}/busy`);
};

/**
 * Counts an action that ends or waits.
 */
const stop = () => {
    running--;
    if (!running) {
        pending.resolve();
        pending = null;
    }
};

/**
 * Waits for an answer in a dialogue. The page is not busy meanwhile, because it is the turn of the person.
 *
 * @param {Promise} answer
 * @return {Promise}
 */
const waitForPerson = async(answer) => {
    stop();
    try {
        return await answer;
    } finally {
        start();
    }
};

/**
 * Runs something after a click: the button is blocked meanwhile, and errors are shown.
 *
 * @param {HTMLButtonElement} button
 * @param {Function} callback
 * @return {Promise<void>}
 */
export const busy = async(button, callback) => {
    if (button.disabled || leaving) {
        return;
    }
    start();
    button.disabled = true;
    button.setAttribute('aria-busy', 'true');
    try {
        await callback();
    } catch (error) {
        await complain(error);
    } finally {
        // Until the new page is there, a second click would do the same once more.
        if (!leaving) {
            button.disabled = false;
            button.removeAttribute('aria-busy');
        }
        stop();
    }
};

/**
 * Listens to clicks on buttons with a data-action.
 *
 * @param {Object} actions Functions by action
 */
export const listen = (actions) => {
    const root = document.querySelector('[data-region="siteguardian"]');
    silence = silence || Promise.all([getString('error', 'moodle'), getString('error_noanswer', COMPONENT)]);
    root?.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-action]');
        const callback = button && actions[button.dataset.action];
        if (callback) {
            event.preventDefault();
            busy(button, () => callback(button));
        }
    });
};

/**
 * Asks before something is done.
 *
 * @param {String} title Name of a string
 * @param {String} text Name of a string
 * @param {*} values
 * @return {Promise<Boolean>}
 */
export const confirm = async(title, text, values = null) => {
    const [heading, question] = await Promise.all([getString(title, COMPONENT), getString(text, COMPONENT, values)]);
    try {
        await waitForPerson(saveCancelPromise(heading, question, heading));
        return true;
    } catch {
        return false;
    }
};

/**
 * Loads the page again after a change.
 */
export const reload = () => {
    leaving = true;
    // Never resolved: the test browser waits until the new page is there.
    new Pending(`${COMPONENT}/reload`);
    window.location.reload();
};

/**
 * Shows a short message.
 *
 * @param {String} name Name of a string
 * @param {*} values
 * @return {Promise<void>}
 */
export const toast = async(name, values = null) => addToast(await getString(name, COMPONENT, values));

/**
 * Copies a text. Browsers allow that only on a page with https and only if the person agrees; else the text is marked.
 *
 * @param {String} text
 * @param {HTMLElement} place Where the text can be read
 * @return {Promise<void>}
 */
export const copy = async(text, place) => {
    try {
        await navigator.clipboard.writeText(text);
    } catch {
        window.getSelection().selectAllChildren(place);
        await toast('error_copy');
        return;
    }
    await toast('copied');
};

/**
 * Text for the title of a dialogue, which takes HTML. Names of policies come from people and from files.
 *
 * @param {String} text
 * @return {String}
 */
export const plain = (text) => {
    const span = document.createElement('span');
    span.textContent = text;
    return span.innerHTML;
};

/**
 * Shows what would be changed.
 *
 * @param {Object} args Arguments of the web service
 * @param {String} title
 * @param {String} confirmation Name of the string for the button, empty if nothing can be confirmed
 * @param {String} note Name of a string with more explanation, or empty
 * @return {Promise<String>} The token if the person confirmed, else an empty text
 */
export const preview = async(args, title, confirmation, note = '') => {
    const result = await request('execute_cleanup', {...args, dryrun: true});
    const shown = result.items.length;
    let intro = 'previewempty';
    if (result.total) {
        intro = result.size ? 'previewsize' : 'previewintro';
    }
    const more = result.total > shown
        ? await getString('previewmore', COMPONENT, {shown, batch: result.batch, total: result.total})
        : '';
    const context = {
        intro: await getString(intro, COMPONENT, result.size ? {total: result.total, size: result.size} : result.total),
        note: note ? await getString(note, COMPONENT) : '',
        hasitems: shown > 0,
        items: result.items,
        more,
        skipped: result.skipped,
    };
    // A policy can be switched on when it fits to nothing today. Everything else needs something to do.
    const canconfirm = confirmation && (result.total > 0 || confirmation === 'switchon');
    const body = Templates.render(`${COMPONENT}/preview`, context);
    if (!canconfirm) {
        await ModalCancel.create({title: plain(title), body, show: true, removeOnClose: true});
        return '';
    }
    const modal = await ModalSaveCancel.create({
        title: plain(title),
        body,
        large: true,
        removeOnClose: true,
        buttons: {save: await getString(confirmation, COMPONENT)},
    });
    const answer = new Promise((resolve) => {
        modal.getRoot().on(ModalEvents.save, () => resolve(result.token));
        modal.getRoot().on(ModalEvents.hidden, () => resolve(''));
    });
    await modal.show();
    return waitForPerson(answer);
};

/**
 * Runs what was previewed, scans again and loads the page again.
 *
 * @param {Object} args Arguments of the web service
 * @param {String} token
 * @param {String} section Scan that shows the result
 * @return {Promise<void>}
 */
export const execute = async(args, token, section) => {
    const result = await request('execute_cleanup', {name: args.name, policyid: args.policyid, dryrun: false, token});
    await toast(result.failed ? 'donefailed' : 'done', {total: result.total, failed: result.failed, size: result.size});
    // The cleanup is done. A scan that takes too long must not look like an error of the cleanup.
    await request('run_scan', {section, force: true}).catch(() => null);
    reload();
};

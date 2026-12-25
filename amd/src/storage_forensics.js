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
 * Tab about files: messages to teachers about very large files.
 *
 * @module     tool_siteguardian/storage_forensics
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {confirm, listen, reload, request, toast} from 'tool_siteguardian/common';

/**
 * Starts the tab.
 */
export const init = () => {
    listen({
        'siteguardian-notify': async(button) => {
            if (!await confirm('notify', 'notify_confirm')) {
                return;
            }
            const {count} = await request('notify_owner', {fileid: Number(button.dataset.fileid)});
            await toast(count ? 'notified' : 'notifiednobody', count);
            if (count) {
                reload();
            }
        },
    });
};

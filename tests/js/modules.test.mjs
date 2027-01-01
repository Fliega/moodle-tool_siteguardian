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
 * Every module loads, and does nothing on a page without its elements.
 *
 * @module     tool_siteguardian/tests
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import assert from 'node:assert/strict';
import {test} from 'node:test';
import {load, modules, page, seen, server, settle} from './kit/moodle.mjs';

for (const name of modules()) {
    test(`the module ${name} loads on any page`, async() => {
        page('<main><p>Another page</p></main>');
        const module = await load(name);
        await module.init?.();
        await settle();
        assert.deepEqual(server.requests, []);
        assert.deepEqual(seen.exceptions, []);
    });
}

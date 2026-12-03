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
 * Kupu Hou summary grid: selecting a tile plays that card's primary recording (never autoplay).
 *
 * @module     mod_kupuhou/summary
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import {stopAll, play, newKey, recordPlayback} from 'mod_kupuhou/audio';

/**
 * Set up the grid.
 *
 * @param {string} rootId id of the summary root
 */
export const init = (rootId) => {
    const root = document.getElementById(rootId);
    if (!root || root.dataset.initialised) {
        return;
    }
    root.dataset.initialised = '1';
    const cmid = parseInt(root.dataset.cmid, 10);
    root.addEventListener('click', (e) => {
        const tile = e.target.closest('[data-action="play-summary"]');
        if (!tile || !root.contains(tile)) {
            return;
        }
        e.preventDefault();
        const cardid = parseInt(tile.dataset.cardid, 10);
        play(tile.dataset.audiourl, {
            onStart: () => recordPlayback(cmid, {playcontext: 3, cardid: cardid, clientkey: newKey()}),
            auto: false,
            button: tile,
        });
    });
    window.addEventListener('pagehide', () => stopAll());
};

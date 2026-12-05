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
 * One shared audio element for Kupu Hou: only one recording plays at a time, and playback starts are reported.
 *
 * @module     mod_kupuhou/audio
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';

/** @type {HTMLAudioElement|null} The shared audio element. */
let audio = null;
/** @type {HTMLElement|null} The control that started the current playback. */
let activeButton = null;
/** @type {Function|null} Removes the listeners of the current playback. */
let currentCleanup = null;

/**
 * The shared audio element.
 *
 * @returns {HTMLAudioElement}
 */
const element = () => {
    if (!audio) {
        audio = new Audio();
        audio.preload = 'none';
        audio.addEventListener('ended', () => markButton(null));
        audio.addEventListener('pause', () => {
            if (audio.paused) {
                markButton(null);
            }
        });
    }
    return audio;
};

/**
 * Mark the control that is playing.
 *
 * @param {HTMLElement|null} button control
 */
const markButton = (button) => {
    if (activeButton) {
        activeButton.classList.remove('kupuhou-playing');
        activeButton.removeAttribute('aria-pressed');
    }
    activeButton = button;
    if (button) {
        button.classList.add('kupuhou-playing');
        button.setAttribute('aria-pressed', 'true');
    }
};

/**
 * Stop whatever plays.
 */
export const stopAll = () => {
    if (currentCleanup) {
        currentCleanup();
        currentCleanup = null;
    }
    if (audio && !audio.paused) {
        audio.pause();
    }
    markButton(null);
};

/**
 * A fresh random key for idempotency and deduplication.
 *
 * @returns {string}
 */
export const newKey = () => {
    if (window.crypto && window.crypto.randomUUID) {
        return window.crypto.randomUUID().replace(/-/g, '');
    }
    return Date.now().toString(36) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2);
};

/**
 * Play a recording, stopping the previous one. onStart runs once the browser really starts playing (a blocked
 * autoplay or a failed load never counts as a start).
 *
 * @param {string} url recording URL
 * @param {Object} options {onStart: function, onError: function, auto: boolean, button: HTMLElement|null}
 */
export const play = (url, options) => {
    const player = element();
    stopAll();
    let started = false;
    const onPlaying = () => {
        if (!started) {
            started = true;
            if (options.onStart) {
                options.onStart();
            }
        }
    };
    const onError = () => {
        cleanup();
        markButton(null);
        if (options.onError) {
            options.onError();
        }
    };
    const cleanup = () => {
        player.removeEventListener('playing', onPlaying);
        player.removeEventListener('error', onError);
    };
    player.addEventListener('playing', onPlaying);
    player.addEventListener('error', onError);
    currentCleanup = cleanup;
    player.src = url;
    markButton(options.button || null);
    const promise = player.play();
    if (promise && promise.catch) {
        promise.catch((error) => {
            cleanup();
            markButton(null);
            // A blocked autoplay is not an error: the normal play control stays available.
            if (!options.auto && error && error.name !== 'AbortError' && options.onError) {
                options.onError();
            }
        });
    }
};

/**
 * A promise that resolves once nothing plays (at once when nothing does).
 *
 * @returns {Promise}
 */
export const whenIdle = () => new Promise((resolve) => {
    if (!audio || audio.paused || audio.ended) {
        resolve();
        return;
    }
    const done = () => {
        audio.removeEventListener('ended', done);
        audio.removeEventListener('pause', done);
        audio.removeEventListener('error', done);
        resolve();
    };
    audio.addEventListener('ended', done);
    audio.addEventListener('pause', done);
    audio.addEventListener('error', done);
});

/**
 * Report a playback start (best effort; a failure is not shown to the learner).
 *
 * @param {number} cmid course module id
 * @param {Object} args playcontext, sessionid, presid, choiceid, cardid, autoplay, clientkey
 */
export const recordPlayback = (cmid, args) => {
    const request = Ajax.call([{
        methodname: 'mod_kupuhou_record_playback',
        args: Object.assign({cmid: cmid, sessionid: 0, presid: 0, choiceid: 0, cardid: 0, autoplay: false}, args),
    }])[0];
    Promise.resolve(request).catch(() => null);
};

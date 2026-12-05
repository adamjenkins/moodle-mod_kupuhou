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
 * Kupu Hou learner player: one card at a time, primary recording, secondary choices, explicit Submit.
 *
 * Play and select are separate controls: a speaker button only plays; the rest of the tile is a radio button that
 * only selects. Only one recording plays at a time (one shared audio element). Every rule (correctness, whether
 * Next is allowed, finishing) is decided by the server; this module only shows its answers.
 *
 * With "Move on after a correct answer", a correct answer opens the next card by itself once the recording that is
 * playing has finished, and the last correct answer of a session where every card is matched opens the summary.
 * The next card's picture and recording are loaded ahead.
 *
 * @module     mod_kupuhou/player
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Templates from 'core/templates';
import Pending from 'core/pending';
import Notification from 'core/notification';
import {stopAll, play, newKey, recordPlayback, whenIdle} from 'mod_kupuhou/audio';

/** @type {number} Pause after a correct answer before the next card opens, in milliseconds. */
const ADVANCE_DELAY = 1200;
/** @type {number} The longest wait for a playing recording before moving on anyway, in milliseconds. */
const ADVANCE_MAX_WAIT = 30000;

/** @type {Object} Selectors used by the player. */
const SELECTORS = {
    root: '[data-region="kupuhou-player"]',
    card: '[data-region="card"]',
    feedback: '[data-region="feedback"]',
    counterVisual: '[data-region="counter-visual"]',
    counterText: '[data-region="counter-text"]',
    progress: '[data-region="progress"]',
    progressText: '[data-region="progress-text"]',
    dots: '[data-region="dots"]',
    prev: '[data-action="prev"]',
    next: '[data-action="next"]',
};

/**
 * Create the player.
 *
 * @param {string} rootId id of the player's root element
 */
export const init = (rootId) => {
    const root = document.getElementById(rootId);
    if (!root || root.dataset.initialised) {
        return;
    }
    root.dataset.initialised = '1';
    const player = new Player(root);
    player.load();
};

/**
 * The player.
 */
class Player {
    /**
     * Constructor.
     *
     * @param {HTMLElement} root root element
     */
    constructor(root) {
        this.root = root;
        this.cmid = parseInt(root.dataset.cmid, 10);
        this.sessionid = parseInt(root.dataset.sessionid, 10);
        this.strings = JSON.parse(root.dataset.strings || '{}');
        this.icons = JSON.parse(root.dataset.icons || '{}');
        this.preloaded = {};
        this.preloads = [];
        this.state = null;
        this.selected = {};
        this.pendingKey = null;
        this.busy = false;
        this.entered = {};
        root.addEventListener('click', (e) => this.onClick(e));
        root.addEventListener('change', (e) => this.onChange(e));
        window.addEventListener('pagehide', () => stopAll());
    }

    /**
     * Load the session state.
     */
    load() {
        const pending = new Pending('mod_kupuhou/player:load');
        this.call('mod_kupuhou_get_state', {sessionid: this.sessionid})
            .then((state) => this.setState(state, true))
            .then(() => pending.resolve())
            .catch((error) => {
                pending.resolve();
                Notification.exception(error);
            });
    }

    /**
     * Call an external function.
     *
     * @param {string} methodname function
     * @param {Object} args arguments
     * @returns {Promise}
     */
    call(methodname, args) {
        return Promise.resolve(Ajax.call([{methodname, args}])[0]);
    }

    /**
     * The card currently shown.
     *
     * @returns {Object|null}
     */
    current() {
        if (!this.state) {
            return null;
        }
        return this.state.cards[this.state.position] || null;
    }

    /**
     * Apply a new state from the server and render the current card.
     *
     * @param {Object} state session state
     * @param {boolean} entering the card is newly entered (autoplay may run)
     * @returns {Promise}
     */
    setState(state, entering) {
        const oldposition = this.state ? this.state.position : -1;
        this.state = state;
        this.renderChrome();
        if (!entering && oldposition === state.position) {
            this.updateCardControls();
            return Promise.resolve();
        }
        stopAll();
        return this.renderCard().then(() => {
            const card = this.current();
            if (card && this.state.autoplay && !this.entered[card.presid]) {
                this.entered[card.presid] = true;
                this.playPrimary(true);
            }
            return null;
        });
    }

    /**
     * Render the card area.
     *
     * @returns {Promise}
     */
    renderCard() {
        const card = this.current();
        if (!card) {
            return Promise.resolve();
        }
        const selected = this.selected[card.presid] || card.matchedchoiceid || card.lastchoiceid || 0;
        const context = Object.assign({}, card, {
            choices: card.choices.map((choice) => Object.assign({}, choice, {
                checked: choice.choiceid === selected,
                playlabel: this.strings.playoption.replace('{$a}', choice.haslabel ? choice.label : choice.letter),
            })),
            hasimage: card.imageurl !== '',
            fadestyle: card.fade ? '--kupuhou-fade: ' + card.fadewidth + '%;' : '',
            textsupport: this.state.textsupport,
            contentlang: this.root.dataset.contentlang || '',
            iconset: this.icons,
        });
        return Templates.renderForPromise('mod_kupuhou/player_card', context).then(({html, js}) => {
            Templates.replaceNodeContents(this.root.querySelector(SELECTORS.card), html, js);
            this.selected[card.presid] = selected;
            let feedback = '';
            if (card.matched) {
                feedback = 'correct';
            } else if (card.lastincorrect) {
                feedback = 'incorrect';
            }
            this.setFeedback(feedback, false);
            this.updateCardControls();
            this.preload(this.state.position + 1);
            return null;
        });
    }

    /**
     * Load a card's picture and recording ahead, so it opens without a wait. Only the card media is loaded: the
     * choices' recordings are served uncached by design.
     *
     * @param {number} position the card to load
     */
    preload(position) {
        const card = this.state.cards[position];
        if (!card || this.preloaded[card.presid]) {
            return;
        }
        this.preloaded[card.presid] = true;
        if (card.imageurl) {
            const image = new Image();
            image.src = card.imageurl;
            this.preloads.push(image);
        }
        if (card.primaryurl) {
            const audio = new Audio();
            audio.preload = 'auto';
            audio.src = card.primaryurl;
            this.preloads.push(audio);
        }
    }

    /**
     * Update the counter, progress bar and dots.
     */
    renderChrome() {
        const s = this.state;
        this.root.querySelector(SELECTORS.counterVisual).textContent = (s.position + 1) + ' / ' + s.count;
        this.root.querySelector(SELECTORS.counterText).textContent = this.strings.counter
            .replace('{$a->number}', s.position + 1).replace('{$a->count}', s.count);
        const percent = s.count ? Math.round(100 * s.matchedcount / s.count) : 0;
        const bar = this.root.querySelector(SELECTORS.progress);
        bar.style.width = percent + '%';
        const wrapper = bar.parentElement;
        wrapper.setAttribute('aria-valuenow', s.matchedcount);
        wrapper.setAttribute('aria-valuemax', s.count);
        const text = this.strings.progress
            .replace('{$a->matched}', s.matchedcount).replace('{$a->visited}', s.visitedcount)
            .replace('{$a->count}', s.count);
        wrapper.setAttribute('aria-valuetext', text);
        this.root.querySelector(SELECTORS.progressText).textContent = text;

        const dots = this.root.querySelector(SELECTORS.dots);
        dots.innerHTML = '';
        if (s.count <= 15) {
            const reach = this.maxReachable();
            s.cards.forEach((card, index) => {
                const dot = document.createElement('button');
                dot.type = 'button';
                dot.className = 'kupuhou-dot';
                if (index === s.position) {
                    dot.classList.add('kupuhou-dot-current');
                    dot.setAttribute('aria-current', 'step');
                }
                if (card.matched) {
                    dot.classList.add('kupuhou-dot-matched');
                }
                dot.dataset.action = 'goto';
                dot.dataset.position = index;
                dot.disabled = index > reach;
                dot.setAttribute('aria-label', this.strings.gotocard.replace('{$a}', index + 1));
                dots.appendChild(dot);
            });
        }
    }

    /**
     * The furthest position the learner may move to now.
     *
     * @returns {number}
     */
    maxReachable() {
        const s = this.state;
        if (!s.requirecorrect) {
            return s.count - 1;
        }
        let reach = s.position;
        while (reach < s.count - 1 && s.cards[reach].matched) {
            reach++;
        }
        return Math.max(reach, s.position);
    }

    /**
     * Enable or disable Submit, Previous and Next; mark the selected tile.
     */
    updateCardControls() {
        const s = this.state;
        const card = this.current();
        if (!card) {
            return;
        }
        const selected = this.selected[card.presid] || 0;
        this.root.querySelectorAll('[data-region="choice"]').forEach((tile) => {
            tile.classList.toggle('kupuhou-choice-selected', parseInt(tile.dataset.choiceid, 10) === selected);
        });
        const submit = this.root.querySelector('[data-action="submit"]');
        if (submit) {
            submit.disabled = this.busy || !selected;
        }
        const prev = this.root.querySelector(SELECTORS.prev);
        prev.disabled = this.busy || s.position === 0;
        const next = this.root.querySelector(SELECTORS.next);
        const last = s.position === s.count - 1;
        const nextlabel = last ? this.strings.finish : this.strings.next;
        next.setAttribute('aria-label', nextlabel);
        next.setAttribute('title', nextlabel);
        next.querySelector('[data-region="icon-next"]').hidden = last;
        next.querySelector('[data-region="icon-finish"]').hidden = !last;
        next.disabled = this.busy || (s.requirecorrect && !card.matched);
        const hint = this.root.querySelector('[data-region="nexthint"]');
        hint.textContent = (s.requirecorrect && !card.matched) ? this.strings.mustmatch : '';
    }

    /**
     * Show feedback.
     *
     * @param {string} kind 'correct', 'incorrect', 'notsaved', 'playfailed' or '' to clear
     * @param {boolean} announce say it in the live region
     */
    setFeedback(kind, announce) {
        const region = this.root.querySelector(SELECTORS.feedback);
        region.className = 'kupuhou-feedback';
        region.setAttribute('aria-live', announce ? 'polite' : 'off');
        region.replaceChildren();
        if (!kind) {
            return;
        }
        region.classList.add('kupuhou-feedback-' + kind);
        const icon = this.root.querySelector('template[data-region="icon-' + kind + '"]');
        if (icon) {
            region.appendChild(icon.content.cloneNode(true));
        }
        const text = document.createElement('span');
        text.textContent = this.strings[kind];
        region.appendChild(text);
    }

    /**
     * Handle clicks.
     *
     * @param {Event} e click event
     */
    onClick(e) {
        const target = e.target.closest('[data-action]');
        if (!target || !this.root.contains(target) || !this.state) {
            return;
        }
        const action = target.dataset.action;
        if (action === 'play-primary') {
            e.preventDefault();
            this.playPrimary(false);
        } else if (action === 'play-choice') {
            e.preventDefault();
            this.playChoice(parseInt(target.dataset.choiceid, 10));
        } else if (action === 'submit') {
            e.preventDefault();
            this.submit();
        } else if (action === 'prev') {
            e.preventDefault();
            this.goTo(this.state.position - 1);
        } else if (action === 'next') {
            e.preventDefault();
            this.next();
        } else if (action === 'goto') {
            e.preventDefault();
            this.goTo(parseInt(target.dataset.position, 10));
        }
    }

    /**
     * Handle a selection change (radio). Selecting never plays or submits.
     *
     * @param {Event} e change event
     */
    onChange(e) {
        const input = e.target;
        if (!input.matches('input[data-region="select"]')) {
            return;
        }
        const card = this.current();
        this.selected[card.presid] = parseInt(input.value, 10);
        // A new selection is a new answer to come: a new idempotency key on the next Submit.
        this.pendingKey = null;
        if (!card.matched) {
            this.setFeedback('', false);
        }
        this.updateCardControls();
    }

    /**
     * Play the card's primary recording.
     *
     * @param {boolean} auto started by autoplay
     */
    playPrimary(auto) {
        const card = this.current();
        if (!card || !card.primaryurl) {
            return;
        }
        play(card.primaryurl, {
            onStart: () => recordPlayback(this.cmid, {playcontext: 1, sessionid: this.sessionid, presid: card.presid,
                autoplay: auto, clientkey: newKey()}),
            onError: () => {
                if (!auto) {
                    this.setFeedback('playfailed', true);
                }
            },
            auto: auto,
            button: this.root.querySelector('[data-action="play-primary"].kupuhou-playword'),
        });
    }

    /**
     * Play one choice's recording.
     *
     * @param {number} choiceid choice id
     */
    playChoice(choiceid) {
        const card = this.current();
        const choice = card.choices.find((c) => c.choiceid === choiceid);
        if (!choice) {
            return;
        }
        play(choice.audiourl, {
            onStart: () => recordPlayback(this.cmid, {playcontext: 2, sessionid: this.sessionid, presid: card.presid,
                choiceid: choiceid, autoplay: false, clientkey: newKey()}),
            onError: () => this.setFeedback('playfailed', true),
            auto: false,
            button: this.root.querySelector('[data-action="play-choice"][data-choiceid="' + choiceid + '"]'),
        });
    }

    /**
     * Submit the selected choice (one deliberate answer).
     */
    submit() {
        const card = this.current();
        const choiceid = this.selected[card.presid];
        if (!choiceid || this.busy) {
            return;
        }
        // The same key is reused when this exact submission is retried after a network failure.
        if (!this.pendingKey || this.pendingKey.choiceid !== choiceid || this.pendingKey.presid !== card.presid) {
            this.pendingKey = {key: newKey(), choiceid: choiceid, presid: card.presid};
        }
        const key = this.pendingKey.key;
        this.busy = true;
        this.updateCardControls();
        const pending = new Pending('mod_kupuhou/player:submit');
        let lastresult = null;
        this.call('mod_kupuhou_submit_answer', {sessionid: this.sessionid, presid: card.presid, choiceid: choiceid,
                clientkey: key})
            .then((result) => {
                this.pendingKey = null;
                this.busy = false;
                lastresult = result;
                return this.setState(result.state, false);
            })
            .then(() => {
                const result = lastresult;
                this.setFeedback(result.correct ? 'correct' : 'incorrect', true);
                if (result.correct && this.state.autoadvance) {
                    this.advanceAfterCorrect();
                }
                pending.resolve();
                return null;
            })
            .catch(() => {
                // Not confirmed: show nothing as success, keep the key for a retry of the same answer.
                this.busy = false;
                this.updateCardControls();
                this.setFeedback('notsaved', true);
                pending.resolve();
            });
    }

    /**
     * After a correct answer: wait a moment and for the recording that plays to end, then open the next card, or
     * the summary when this was the last card and every card is matched. Nothing happens if the learner moved on
     * meanwhile.
     */
    advanceAfterCorrect() {
        const position = this.state.position;
        const sessionid = this.sessionid;
        const pending = new Pending('mod_kupuhou/player:advance');
        new Promise((resolve) => setTimeout(resolve, ADVANCE_DELAY))
            .then(() => Promise.race([whenIdle(), new Promise((resolve) => setTimeout(resolve, ADVANCE_MAX_WAIT))]))
            .then(() => {
                const s = this.state;
                if (this.busy || s.position !== position || this.sessionid !== sessionid) {
                    return null;
                }
                if (position < s.count - 1) {
                    this.goTo(position + 1);
                } else if (s.matchedcount === s.count) {
                    this.next();
                }
                return null;
            })
            .catch(() => null)
            .then(() => pending.resolve())
            .catch(() => null);
    }

    /**
     * Next, or Finish on the last card.
     */
    next() {
        if (this.state.position < this.state.count - 1) {
            this.goTo(this.state.position + 1);
            return;
        }
        this.busy = true;
        this.updateCardControls();
        const pending = new Pending('mod_kupuhou/player:finish');
        stopAll();
        this.call('mod_kupuhou_finish_session', {sessionid: this.sessionid})
            .then((result) => {
                pending.resolve();
                window.location.href = result.redirect;
                return null;
            })
            .catch((error) => {
                this.busy = false;
                this.updateCardControls();
                pending.resolve();
                Notification.exception(error);
            });
    }

    /**
     * Move to a position (never submits).
     *
     * @param {number} position target
     */
    goTo(position) {
        if (this.busy || position < 0 || position >= this.state.count || position === this.state.position) {
            return;
        }
        this.busy = true;
        stopAll();
        const pending = new Pending('mod_kupuhou/player:goto');
        this.call('mod_kupuhou_go_to_card', {sessionid: this.sessionid, position: position})
            .then((state) => {
                this.busy = false;
                return this.setState(state, true);
            })
            .then(() => {
                const heading = this.root.querySelector('[data-region="cardheading"]');
                if (heading) {
                    heading.focus();
                }
                pending.resolve();
                return null;
            })
            .catch((error) => {
                this.busy = false;
                this.updateCardControls();
                pending.resolve();
                Notification.exception(error);
            });
    }
}

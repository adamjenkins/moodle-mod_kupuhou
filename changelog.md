# Changelog

## 0.1.0 (2026-12-24)

- First release (beta) of Kupu Hou (mod_kupuhou) for Moodle 5.2 and 5.3.
- Completion "Answer every card at least once" counts only submitted answers, not plays.
- "Allow automatic distractors" off is enforced for each card's Choices menu, card saving and import.
- New `sameas` import/export column keeps "Same meaning as" links in an export and import round trip.
- The "Number of choices" help says it applies to cards in automatic mode.
- A correct answer opens the next card by itself, and the last one the summary ("Move on after a correct answer", now on by default). Suggested by @rk-rawiri (#1).
- Icon controls in the learner screens; choices labelled A, E, I, O, U, Wh; te reo Māori learner strings (lang/mi). Suggested by @rk-rawiri (#2).
- Site and course appearance: colours, background image and icons, with a course preview and reset. Suggested by @rk-rawiri (#3).

- Sound-only MP4 recordings from phones are accepted when their brand is a general one (isom, mp42, 3gp4 and the like); videos are still refused.
- Report tables sort by any column and show 50 rows a page; the CSV follows the order.
- A course's Kupu Hou appearance is included in backups and restored into a course that has none.

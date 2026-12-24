# Kupu Hou (mod_kupuhou)

An activity for learning new words by ear. Each card shows a picture and plays a
recording. The learner hears two to six recordings and picks the one that matches.
It is audio-first: unless the teacher turns on written words, no word text and
no information about which answer is correct reaches the browser before the
learner answers.

## Features

- Practice sessions that can be resumed, with a summary grid and revision of difficult words. By default a
  correct answer opens the next card by itself, and the last one the summary.
- Icon controls (play, submit, previous, next, leave) with their names for screen readers and as tooltips.
  Choices are labelled A, E, I, O, U, Wh (the language string `choicelabels`).
- Manual card authoring, or import from a ZIP, loose files or a `slides.csv`,
  with a preview before anything is saved. Export as well.
- Automatic distractors, drawn from optional pools.
- Versioned content: teachers edit a draft and publish it. Learners keep the
  published version until then.
  The settings that shape the cards (number of choices, distractor mode, correct
  recording) also take effect for learners only when the draft is published.
- Teachers, managers and site administrators always practise in preview, so they leave no learner data.
- Custom completion ("match every card"). Three reports, with CSV and anonymised
  CSV downloads.
- Privacy API, backup and restore, course reset, events and scheduled cleanup.
- The language of the words (any language in Moodle's list, installed as a pack or not) marks the written
  words, transcripts and recording labels with a `lang` attribute for screen readers and browsers.
- Answers and recording plays are recorded only for a card already shown, in the learner's own open session.
- Te reo Māori learner screens: `lang/mi` translates them. Install the Māori (mi) language pack, then set the
  activity's "Force language" (Common module settings) to Māori; the rest of the site keeps its language.
- Appearance: the site sets colours, a background image and icons (Kupu Hou > Appearance in the activity module
  settings); each course can override them on its "Kupu Hou appearance" page, with a preview and a reset.
  Course first, then site, then the built-in look. Images: PNG, JPEG, GIF or WebP.
- Images and recordings are served in the page only when their content is checked to be an image or audio of
  an allowed type; anything else is offered as a download. An MP4 file counts as a recording when it holds sound
  and no picture, whatever the phone or recorder that made it.
- Report tables sort by any column (click its heading) and show 50 rows a page; the CSV has every row in the same
  order. The anonymised learner list is always in random order.

## Importing with slides.csv

A `slides.csv` manifest (UTF-8, first row the column names) describes one card per row. The import page offers
an example, and an export is a ZIP in the same format. Columns: `id`, `word`, `image` (required), `alt`,
`decorative`, `prompt`, `promptlang`, `promptaudio`, `audio1` ... `audio6`, `transcript1` ... `transcript6`,
`correct` (the number of the correct audio column), `fade`, `fadewidth`, `primarytranscript`, `translation`,
`notes`, `mode` (`manual`, `auto` or empty to follow the activity), `correctaudio`, `pool`, `excludedistractor`
and `sameas`. `sameas` lists the ids of the cards with the same meaning, separated by `;`
(for example `002; 004`): cards of the same import, or, when appending, cards already in the activity. Without
the column, an updated card keeps its "Same meaning as" links.

## Known limits

- When a card's correct option reuses the word's own recording, both are served with the same ETag and length,
  so a learner who reads the browser's network headers can spot the correct option. The activity is practice,
  not an exam; give the correct option a separate recording to avoid this.
- The written words, transcripts and labels can be marked with only one language per activity.
- A course's Kupu Hou appearance is in the backup of its Kupu Hou activities. Restoring applies it only to a course
  with no appearance of its own, and only when the person restoring may manage the appearance.

## Requirements

Moodle 5.2 or 5.3.

## Installation

Put the plugin in `mod/kupuhou` and visit the notifications page.

## License

GNU GPL v3 or later. 2026 Adam Jenkins <adam@wisecat.net>

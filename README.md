# Kupu Hou (mod_kupuhou)

An activity for learning new words by ear. Each card shows a picture and plays a
recording. The learner hears two to six recordings and picks the one that matches.
It is audio-first: unless the teacher turns on written words, no word text and
no information about which answer is correct reaches the browser before the
learner answers.

## Features

- Practice sessions that can be resumed, with a summary grid and revision of difficult words.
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
- Images and recordings are served in the page only when their content is checked to be an image or audio of
  an allowed type; anything else is offered as a download.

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
- Reports have no paging or sorting, so very large classes make long tables.

## Requirements

Moodle 5.2 or 5.3.

## Installation

Put the plugin in `mod/kupuhou` and visit the notifications page.

## License

GNU GPL v3 or later. 2026 Adam Jenkins <adam@wisecat.net>

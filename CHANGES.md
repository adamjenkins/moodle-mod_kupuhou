# Changes

## 0.1.0 (2026-12-24) — beta

First release: audio-first vocabulary practice with picture cards, resumable sessions, a summary grid,
difficult-word revision, manual authoring, import (ZIP, loose files, slides.csv) and export, automatic
distractors, versioned content, custom completion, three reports with CSV and anonymised export, privacy,
backup/restore, reset, events and a cleanup task.

Before tagging, a pre-flight audit and a walkthrough (2026-12-03) changed:
- the language of the words is kept for languages without an installed pack, and marks the words on the page;
- answers and plays are refused for cards not yet shown and in closed sessions;
- files are served in the page only when their content is checked as media;
- card names are escaped in the card form's menus;
- report wording ("1 learner", no empty card key), a reset page error, the not-enrolled notice, and the layout
  of the activity page, buttons and phone-width tables.

Writing the instruction manual (2026-12-03) then changed:
- completion "Answer every card at least once" now counts only submitted answers: playing a card's recordings
  no longer counts. Plays are still recorded for the reports. Nothing already recorded is recalculated:
  completion already reached stays reached, and a card a learner counted for by playing it before this change
  still counts until its recordings or choices change;
- the "Number of choices" help says it applies to cards in automatic mode, and that a manual card offers all
  the choices it was given;
- with "Allow automatic distractors" off, a card's own Choices menu no longer offers Automatic, and saving a
  card or importing a row as automatic is refused, except for a card that already uses automatic distractors;
- export and import have a `sameas` column for "Same meaning as" (card ids separated by `;`), so an export
  imported again keeps those links; an import without the column works as before. The example slides.csv
  shows it.

Suggestions by @rk-rawiri on GitHub (issues #1, #2 and #3; 2026-12-05) then changed:
- **Move on after a correct answer (#1)** is now the default for new activities and for the site default
  (existing activities keep their setting). After a correct answer the next card opens once any recording that is
  playing has finished; after the last card, the summary opens when every card is matched. The next card's
  picture and recording are loaded ahead. Wrong answers, navigation, resuming, reports and completion work as
  before, in teacher preview too.
- **Icon controls (#2):** Play word, Submit, Previous, Next/Finish and Leave are icon buttons, each with its
  name for screen readers and as a tooltip; the counter shows "2 / 10"; progress is the bar and the dots (its text
  stays for screen readers); feedback shows a tick or cross icon with a short message ("Correct!", "Not this one.
  Try again."); the preview banner is an eye badge; the player's subtitle and the "Choose the matching recording"
  hint are no longer shown (the hint stays for screen readers). The activity page and summary buttons have icons.
- **Choice labels (#2)** are A, E, I, O, U, Wh (the Māori vowels, then Wh for a sixth choice), in the player and
  the reports. They are the language string `choicelabels`, so a site can change them.
- **Te reo Māori learner screens (#2):** `lang/mi/kupuhou.php` translates the learner screens (61 strings).
  With the Māori (mi) language pack installed, an activity's "Force
  language: Māori Te Reo" (Common module settings) shows them in Māori while the rest of the site stays in its
  own language. Without the pack, Moodle shows the English strings.
- **Appearance (#3):** Site administration > Plugins > Activity modules > Kupu Hou > Appearance sets colours (page
  background, buttons, secondary buttons, button icons and text, card background and border, progress, selected,
  correct and incorrect answer), a background image and the icons (audio, submit, previous, next, exit, correct,
  incorrect). Each course can override any of them on its own "Kupu Hou appearance" page (course More menu, and
  the activity's menu), with a preview, a contrast check, a table of where each value comes from, and a reset to
  the site defaults. Precedence: course, then site, then the built-in look. Images are PNG, JPEG, GIF or WebP; a
  file whose content is not one of those is ignored. New capability `mod/kupuhou:manageappearance` (course;
  editing teachers and managers). New table `kupuhou_appearance`; version 2026120500. The site settings are now a
  "Kupu Hou" folder with "General settings" and "Appearance".

Changed since the test version of 5 December:

- **Phone recordings:** some phones save a sound-only recording as an MP4 file of a general kind that videos use too.
  Those were refused as recordings. The plugin now looks inside the file: it is accepted when it has sound and no
  picture. Videos, phone photos and damaged files are still refused. This applies to the card form, the import and
  the playing of recordings in the page.
- **Reports:** click a heading of the card, choice or learner table to sort by it, and again to reverse the order.
  Rates sort as numbers, and rows with nothing to compare come last. The card and learner tables show 50 rows a
  page. The CSV download has every row, in the order shown; the anonymised learner list keeps its random order.
- **Backup:** a course's Kupu Hou appearance (colours, background image and icons) is now in the backup of its
  activities. Restoring or importing applies it when the course has no Kupu Hou appearance of its own and the person
  restoring may manage the appearance. Backups made before this version do not have it.

# Changes

## 0.1.0 (2026-12-03) — alpha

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

# Changelog

## 1.1.2

- Byteprint is called Bloxent now, and its command `byp` is `blx`. Only the name changes: your settings and your data stay as they are
- The line "Bloxent by Zrzur" stands on every page of this extension and has to stay: without it the extensions of Bloxent stop until it is back. The panel goes on, and nothing is deleted or sent
- A fingerprint of its own shows that the extension is ours

## 1.1.1

- Tidying up costs the panel little: the scheduler only puts one job into the queue, at minutes of its own, and only while a trash holds something. The job works in short turns and leaves a node that does not answer alone for half an hour, so a slow node holds up neither the scheduler nor the queue
- A list that was lost is made again only for things that lay at most 100 folders deep. Deeper ones are still kept and brought back as before, as long as the list is there
- With every trash empty the folders are no longer compared with the list once an hour; it starts again with the first thing that is deleted

## 1.1.0

- The trash can be switched off for one server, on the page of that server in the admin area
- A limit for the number of things a trash holds, and for the size of a single file it keeps
- In Arabic the page and its dialogs run from right to left, also with the panel's own look

## 1.0.3

- What was deleted in the main folder says "From the main folder" instead of "From /"
- Sizes inside a sentence and under the bar keep their order in Arabic, with the unit on the right side of the number
- Pages stand sooner: the words are part of the page and no longer asked for at the panel

## 1.0.2

- Every page of the panel starts faster: the addresses of Trash are only read when somebody asks for them
- Tidying up only starts a program when there is something to tidy
- Removing Trash on the page of the panel no longer ends in an error message although it worked

## 1.0.1

- Refusals from the server are in the language of the person, not always in English

## 1.0.0

- With Zrzur Bot: an optional word before deleted things are gone for good
- With Plans: open or closed per egg, days and room of the trash
- First version: a trash for deleted files, with undo, a page per server, limits and cleaning
- The folder of the trash is closed to the file manager by path, for everybody
- Opening the page changes nothing; the scheduler keeps the list and the folder together
- Plural forms in every language
- What was deleted a moment ago is never taken for older, whatever time zone the panel is set to

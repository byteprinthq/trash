# Trash

Files deleted in the panel wait in a trash for a while and can be brought back.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The trash of a server](art/page.webp)

## What you get

- The panel's own delete now fills the trash: a single file, a selection, a script that uses the client API.
- "Undo" for ten seconds after a delete in the file manager.
- A page on every server with everything that was deleted: name, old folder, size, who, when, and when it goes for good. Search, sort, look into
  small text files, bring back one or many, delete for good, empty.
- Things come back to where they were. A folder that is gone is made again. When the name is taken you are asked: replace (what stands there now
  goes into the trash) or keep both (`config (restored).yml`).
- A button in the file manager with the number of things in the trash.
- "Delete for good" in the menu of a file and for a selection, for people who may skip the trash.
- The page shows what the trash takes of the server's disk. When the disk is nearly full, the file manager and the page offer to empty it.

## Every feature in pictures

### Undo a delete at once

After a delete in the file manager there are ten seconds to press "Undo". The button above the files counts what is in the trash.

![A message after a delete with an Undo button, and the Trash button with a number](art/undo.webp)

### Delete for good

People who may skip the trash get "Delete for good" in the menu of a file. It asks first.

![A question before deleting a file past the trash](art/past.webp)

### See what was deleted

Name, old folder, size, who, when, and when it goes for good. The bar shows what the trash takes of the disk.

![The trash of a server with seven deleted things](art/page.webp)

### Find something

Search by name or folder, and change the order.

![The trash filtered by one word](art/search.webp)

### Look into a text file

Read a small text file before you decide to bring it back.

![The text of a deleted settings file](art/look.webp)

### Act on many at once

Tick several things, then bring them back or delete them for good.

![Three ticked things with a bar of buttons below](art/several.webp)

### Bring back when the name is taken

You are asked: replace what stands there now, which then goes into the trash, or keep both.

![A question with the buttons Replace and Keep both](art/conflict.webp)

### Delete one thing for good

Every row has its own button for this. It asks first.

![A question before deleting one thing from the trash](art/remove.webp)

### Empty the trash

The question says how much goes. It cannot be undone.

![A question before emptying the trash, with the number of things and their size](art/empty.webp)

### Set the limits

The owner of the panel sets the days, the share of the disk and names that are never kept, under Admin, Extensions.

![The settings of Trash in the admin area](art/admin.webp)

![The limits by number of things and by file size, and what is never kept](art/limits.webp)

### Off for one server

The trash can be switched off for a single server, on the page of that server in the admin area.

![The switch Keep deleted files of this server on the page of a server](art/off.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The trash in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The trash on a phone">

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the entry in the menu ("Trash") from the package, so that one word stays English unless the extension Languages is installed.

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/trash/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/trash

The panel's queue worker and its scheduler (cron) have to run, as Pterodactyl asks for anyway.

## Settings

Admin, Extensions, Trash.

| Setting | At first | What it does |
|---|---|---|
| Keep deleted files | on | Off: a delete is a delete again. What is in the trash stays until its time is up |
| Days | 14 | How long things wait. 0: until somebody empties the trash |
| Share of the disk | 25 % | The most a trash may take of its server's disk. 0: no such limit |
| Most it may hold | 0 (none) | The same as a fixed number of MiB, also for servers without a disk limit. The smaller limit counts |
| Most things it may hold | 0 (none) | Over it the oldest are removed for good |
| Largest file it keeps | 0 (every size) | A larger single file is deleted at once. Folders are kept whole |
| Never keep | `*.tmp`, `.cache` | Names that are deleted at once. `*.log` and `cache` look at the name, `logs/*` at the path |
| Not for these eggs | none | Servers with these eggs have no trash |
| Leave the trash out of backups | on | See below |

The trash can also be switched off for one server, on the page of that server in the admin area.

Cleaning runs every ten minutes as one short job in the queue of the panel, and only while a trash holds something; what a turn does not finish the next one does. Over the limit the oldest things go first, but never what was deleted within the last hour, so a slip can always be undone.

## With Plans

Plans can set, for each egg: for how many days a deleted thing stays and how much room the trash has. The stricter of the plan and the settings here counts. A thing keeps the days it was deleted with. A smaller room takes nothing away by itself: it counts from the next thing that is deleted. **Where Trash is closed, deleting is for good, at once, as without Trash**, and no button or "Undo" of Trash is shown. What already lies in the trash stays until its time is up and can be brought back only when Trash is open again, or over SFTP from `.trash`.

## Through Zrzur

With Zrzur Bot, a person can ask (off at first) to hear that something they deleted goes for good within a day. At most one such message in six days for a server, and only for things that were kept three days or longer. Removal because the trash is full is not announced.

## Rights

The owner of a server and administrators may do everything. For subusers there are three rights:

| Right | Allows | Needs as well |
|---|---|---|
| `ext.trash.view` | see the trash | read files; for a look into a file, read file contents |
| `ext.trash.restore` | bring back what others deleted | create and update files |
| `ext.trash.purge` | delete for good, empty, skip the trash | delete files |

Whoever may delete files can bring back what they deleted themselves, without a further right. Subusers who could delete before still can, but what
they delete now goes into the trash. Everything is written into the server's activity log.

## How it works

Wings has no trash. Deleting becomes a rename inside the server's own volume, into

    .trash/20261223-101500-2-1f3a9c04/plugins/Homes/config.yml

that is: when (UTC), how many folders the old place is deep, something random, and then the old path. A rename copies nothing, so a world of 20 GB is
in the trash as fast as a text file. A `READ-ME.txt` in there says so to whoever comes by over SFTP.

The file manager does not show the folder, and refuses its path to everybody, administrators too: listing, reading, writing, downloading, moving in or out,
copying, packing, unpacking, pulling and permissions. The way in is the page of the trash, with its rights. An archive of the whole server is made without it.

The list (names, sizes, who) is a table of the panel. When it does not fit the folder any more, for example after files were moved by hand, the
scheduler corrects it within about an hour, as long as some trash of the panel holds something; until then bringing back such a thing says that it is no longer there. If the list is lost it is made again from the folder
names, as soon as something is deleted again anywhere, and only who deleted a thing is then unknown; things that lay more than 100 folders deep are not found that way. Opening the page changes neither the list nor a file.

**Backups.** With each backup the line `/.trash/` is added to its ignored files. Wings reads a server's `.pteroignore` only when a backup has no list of its
own, so its lines are read and sent along. The file itself is never changed. When Wings would refuse the longer list (more than 256 lines or 32 KiB), the backup
runs unchanged, with the trash in it.

**Scripts.** The answer to `POST …/files/delete` carries `X-Trash` (what to send as `batches` to `POST …/extensions/trash/restore` to undo it), `X-Trash-Kept` and `X-Trash-Gone`.

## Limits

- Only what is deleted **through the panel** is caught. Over SFTP, by the game or a plugin, or by a reinstall, a file is gone as before. So is what an upload or the editor overwrites.
- Over SFTP the folder `.trash` is open like every other. Whoever has the right to SFTP can take things out of it. An upload goes straight to the node, so a forged one can put a file in there or write over one, but not take one out.
- The trash counts towards the server's disk, because it lies in it. Deleting frees no space until the trash is emptied or cleaned.
- Restoring a backup with "delete all files first" also deletes the trash.
- The panel's own question before a delete still says that files cannot be recovered. That sentence belongs to the panel and its themes.
- Wings cannot tell the size of a folder, so it is added up in the background. Counting stops after 5000 folders; the page then says "at least".
- When the node is away nothing can be deleted or brought back, and nothing gets lost.
- The activity log shows the names of events (`trash:restore`, `trash:remove`, `trash:clean`, `trash:found`) with the paths behind them; the panel has no place for an extension's own sentences there.
- In any language but English this version of the panel asks for two languages at once and refuses its own request. The extension notices and loads its words one by one.
- Files an egg protects cannot be deleted, as before.

## What leaves your panel

Nothing. The extension talks to your own nodes only.

## Remove it

While something is still in a trash, the removal is refused and names the command below. To bring everything back, run this where the panel is installed:

    php artisan trash:bring-back
    blx remove trash

It switches the trash off, moves everything on every server back to its old place (next to what is there now, never over it), removes the empty `.trash` folders and
names what it could not move. With `--server=<id>` it empties the trash of one server this way and leaves everything else as it is.

With nothing left in any trash, the table goes with the extension.

## Build it yourself

    blx dev

Tests: `php tests/place.php` needs nothing. `tests/panel.php` runs inside a test panel with a real node and makes a server of its own; its first lines say how. Not on a panel people use: it runs the cleaner with tiny limits, and stops at once when a server has something in its trash.

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.

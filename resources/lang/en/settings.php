<?php

return [
    'rights' => 'Deleted files that wait in the trash.',
    'right_view' => 'See the trash. Looking into a file also needs the right to read files.',
    'right_restore' => 'Bring files back that others deleted. Also needs the rights to create and change files.',
    'right_purge' => 'Delete for good, from the trash or past it. Also needs the right to delete files.',
    'on' => 'Keep deleted files',
    'on_help' => 'Off: deleted files are gone at once, as without this extension. What is in the trash stays there until its time is up.',
    'days' => 'Days',
    'days_help' => 'How long a deleted file waits before it is removed for good. 0 keeps it until somebody empties the trash.',
    'percent' => 'Share of the disk, in percent',
    'percent_help' => 'The trash of a server may take up this much of its disk. When there is more, the oldest things go first, but never what was deleted within the last hour. 0: no such limit.',
    'megabytes' => 'Most it may hold, in MiB',
    'megabytes_help' => 'A fixed limit per server, also for servers without a disk limit. The smaller of the two limits counts. 0: no such limit.',
    'names' => 'Never keep',
    'names_help' => 'Files and folders with these names are deleted at once. * stands for anything: *.log, cache, logs/*.',
    'eggs' => 'Not for these eggs',
    'eggs_help' => 'Names of eggs. Their servers go without a trash.',
    'eggs_unknown' => 'There is no egg called :name.',
    'backups' => 'Leave the trash out of backups',
    'backups_help' => 'Sent along with each backup as one more line of ignored files. The .pteroignore of a server is read for it, never changed.',
];

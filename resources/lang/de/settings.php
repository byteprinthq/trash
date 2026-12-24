<?php

return [
    'rights' => 'Gelöschte Dateien, die im Papierkorb warten.',
    'right_view' => 'Den Papierkorb sehen. Um in eine Datei zu schauen, braucht es auch das Recht, Dateien zu lesen.',
    'right_restore' => 'Dateien zurückholen, die andere gelöscht haben. Braucht auch die Rechte, Dateien anzulegen und zu ändern.',
    'right_purge' => 'Endgültig löschen, aus dem Papierkorb oder an ihm vorbei. Braucht auch das Recht, Dateien zu löschen.',
    'on' => 'Gelöschte Dateien aufheben',
    'on_help' => 'Aus: Gelöschtes ist sofort weg, wie ohne diese Erweiterung. Was im Papierkorb liegt, bleibt, bis seine Zeit um ist.',
    'days' => 'Tage',
    'days_help' => 'So lange wartet eine gelöschte Datei, bevor sie endgültig weg ist. 0 hebt sie auf, bis jemand den Papierkorb leert.',
    'percent' => 'Anteil am Speicher, in Prozent',
    'percent_help' => 'So viel vom Speicher eines Servers darf sein Papierkorb belegen. Wird es mehr, geht das Älteste zuerst, aber nie, was in der letzten Stunde gelöscht wurde. 0: keine solche Grenze.',
    'megabytes' => 'Höchstens, in MiB',
    'megabytes_help' => 'Eine feste Grenze je Server, auch für Server ohne Speichergrenze. Die kleinere der beiden zählt. 0: keine solche Grenze.',
    'names' => 'Nie aufheben',
    'names_help' => 'Dateien und Ordner mit diesen Namen werden sofort gelöscht. * steht für alles: *.log, cache, logs/*.',
    'eggs' => 'Nicht für diese Eggs',
    'eggs_help' => 'Namen von Eggs. Ihre Server haben keinen Papierkorb.',
    'eggs_unknown' => 'Es gibt kein Egg namens :name.',
    'backups' => 'Papierkorb nicht mitsichern',
    'backups_help' => 'Geht bei jeder Sicherung als eine weitere Zeile ignorierter Dateien mit. Die .pteroignore eines Servers wird dafür gelesen, nie geändert.',
];

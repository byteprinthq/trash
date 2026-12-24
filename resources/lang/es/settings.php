<?php

return [
    'rights' => 'Archivos eliminados que esperan en la papelera.',
    'right_view' => 'Ver la papelera. Para mirar un archivo también hace falta el permiso de leer archivos.',
    'right_restore' => 'Recuperar archivos que eliminaron otros. También necesita los permisos de crear y modificar archivos.',
    'right_purge' => 'Borrar del todo, desde la papelera o sin pasar por ella. También necesita el permiso de eliminar archivos.',
    'on' => 'Guardar los archivos eliminados',
    'on_help' => 'Desactivado: lo eliminado desaparece al momento, como sin esta extensión. Lo que hay en la papelera se queda hasta que venza.',
    'days' => 'Días',
    'days_help' => 'Cuánto espera un archivo eliminado antes de borrarse del todo. 0 lo guarda hasta que alguien vacíe la papelera.',
    'percent' => 'Parte del disco, en porcentaje',
    'percent_help' => 'Lo que la papelera de un servidor puede ocupar de su disco. Si hay más, primero se va lo más antiguo, pero nunca lo eliminado en la última hora. 0: sin este límite.',
    'megabytes' => 'Máximo, en MiB',
    'megabytes_help' => 'Un límite fijo por servidor, también para los que no tienen límite de disco. Cuenta el menor de los dos. 0: sin este límite.',
    'names' => 'No guardar nunca',
    'names_help' => 'Los archivos y carpetas con estos nombres se borran al momento. * vale por cualquier cosa: *.log, cache, logs/*.',
    'eggs' => 'No para estos eggs',
    'eggs_help' => 'Nombres de eggs. Sus servidores no tienen papelera.',
    'eggs_unknown' => 'No hay ningún egg llamado :name.',
    'backups' => 'Dejar la papelera fuera de las copias',
    'backups_help' => 'Se envía con cada copia como una línea más de archivos ignorados. El .pteroignore del servidor se lee, nunca se cambia.',
];

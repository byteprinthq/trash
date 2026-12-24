<?php

return [
    'rights' => 'Fichiers supprimés en attente dans la corbeille.',
    'right_view' => 'Voir la corbeille. Afficher un fichier demande aussi le droit de lire les fichiers.',
    'right_restore' => 'Récupérer des fichiers supprimés par d’autres. Demande aussi les droits de créer et de modifier des fichiers.',
    'right_purge' => 'Supprimer définitivement, depuis la corbeille ou sans y passer. Demande aussi le droit de supprimer des fichiers.',
    'on' => 'Garder les fichiers supprimés',
    'on_help' => 'Désactivé : les fichiers supprimés disparaissent aussitôt, comme sans cette extension. Le contenu de la corbeille reste jusqu’à son terme.',
    'days' => 'Jours',
    'days_help' => 'Durée d’attente d’un fichier supprimé avant sa disparition définitive. 0 le garde jusqu’à ce que la corbeille soit vidée.',
    'percent' => 'Part du disque, en pour cent',
    'percent_help' => 'Part du disque que la corbeille d’un serveur peut occuper. Au-delà, les plus anciens partent d’abord, jamais ce qui a été supprimé dans la dernière heure. 0 : pas de limite.',
    'megabytes' => 'Maximum, en Mio',
    'megabytes_help' => 'Une limite fixe par serveur, même sans limite de disque. La plus petite des deux s’applique. 0 : pas de limite.',
    'names' => 'Ne jamais garder',
    'names_help' => 'Les fichiers et dossiers portant ces noms sont supprimés aussitôt. * remplace tout : *.log, cache, logs/*.',
    'eggs' => 'Pas pour ces eggs',
    'eggs_help' => 'Noms d’eggs. Leurs serveurs n’ont pas de corbeille.',
    'eggs_unknown' => 'Aucun egg ne s’appelle :name.',
    'backups' => 'Exclure la corbeille des sauvegardes',
    'backups_help' => 'Ajouté à chaque sauvegarde comme une ligne de plus dans les fichiers ignorés. Le .pteroignore du serveur est lu, jamais modifié.',
];

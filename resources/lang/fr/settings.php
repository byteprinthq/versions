<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => 'Logiciels',
        'help' => 'Ce que l’on peut choisir. Un egg peut avoir sa propre liste : Eggs, l’egg, Versions. Quilt, NeoForge et Forge ont besoin d’un egg avec leur installateur.',
    ],
    'oldest' => [
        'label' => 'Version de Minecraft la plus ancienne',
        'help' => 'Par exemple 1.20.1. Les plus anciennes ne sont pas proposées. Vide : toutes.',
    ],
    'snapshots' => [
        'label' => 'Snapshots',
        'help' => 'Les versions inachevées peuvent être affichées sur demande. Elles ne sont jamais proposées en premier.',
    ],
    'backup' => [
        'label' => 'La sauvegarde est activée au départ',
        'help' => 'On peut la désactiver pour un changement. Il faut une place libre parmi les sauvegardes du serveur.',
    ],
    'hours' => [
        'label' => 'Garder les listes pendant (heures)',
        'help' => 'Durée d’utilisation d’une liste avant d’interroger à nouveau sa source. Si une source ne répond pas, la dernière liste reste en usage.',
    ],
];

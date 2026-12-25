<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => 'Software',
        'help' => 'Was zur Wahl steht. Ein einzelnes Egg kann eine eigene Liste haben: Eggs, das Egg, Versions. Quilt, NeoForge und Forge brauchen ein Egg mit ihrem Installer.',
    ],
    'oldest' => [
        'label' => 'Älteste Minecraft-Version',
        'help' => 'Zum Beispiel 1.20.1. Ältere werden nicht angeboten. Leer: alle.',
    ],
    'snapshots' => [
        'label' => 'Snapshots',
        'help' => 'Unfertige Versionen lassen sich auf Wunsch einblenden. Sie stehen nie an erster Stelle.',
    ],
    'backup' => [
        'label' => 'Backup ist anfangs eingeschaltet',
        'help' => 'Man kann es für eine einzelne Änderung ausschalten. Es braucht einen freien Platz unter den Backups des Servers.',
    ],
    'hours' => [
        'label' => 'Listen behalten für (Stunden)',
        'help' => 'So lange wird eine Liste genutzt, bevor ihre Quelle neu gefragt wird. Antwortet eine Quelle nicht, bleibt die letzte Liste in Gebrauch.',
    ],
];

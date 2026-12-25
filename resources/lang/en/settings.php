<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => 'Software',
        'help' => 'What people can choose. A single egg can have its own list: Eggs, the egg, Versions. Quilt, NeoForge and Forge need an egg with their installer.',
    ],
    'oldest' => [
        'label' => 'Oldest Minecraft version',
        'help' => 'For example 1.20.1. Older ones are not offered. Empty: all of them.',
    ],
    'snapshots' => [
        'label' => 'Snapshots',
        'help' => 'Unfinished versions can be shown when somebody asks for them. They are never offered first.',
    ],
    'backup' => [
        'label' => 'Backup is switched on at the start',
        'help' => 'People can switch it off for one change. It needs a free place among the backups of the server.',
    ],
    'hours' => [
        'label' => 'Keep the lists for (hours)',
        'help' => 'So long a list is used before its source is asked again. When a source does not answer, the last list stays in use.',
    ],
];

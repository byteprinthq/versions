<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => 'Software',
        'help' => 'Lo que se puede elegir. Un egg puede tener su propia lista: Eggs, el egg, Versions. Quilt, NeoForge y Forge necesitan un egg con su instalador.',
    ],
    'oldest' => [
        'label' => 'Versión más antigua de Minecraft',
        'help' => 'Por ejemplo 1.20.1. Las más antiguas no se ofrecen. Vacío: todas.',
    ],
    'snapshots' => [
        'label' => 'Snapshots',
        'help' => 'Las versiones sin terminar se pueden mostrar si alguien las pide. Nunca se ofrecen primero.',
    ],
    'backup' => [
        'label' => 'La copia de seguridad viene activada',
        'help' => 'Se puede desactivar para un cambio. Necesita un hueco libre entre las copias de seguridad del servidor.',
    ],
    'hours' => [
        'label' => 'Conservar las listas durante (horas)',
        'help' => 'Tiempo que se usa una lista antes de volver a preguntar a su fuente. Si una fuente no responde, se sigue usando la última lista.',
    ],
];

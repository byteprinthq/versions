<?php

// The settings on the page Byteprint: ext-versions::settings.<key>.label and .help.
return [
    'software' => [
        'label' => '服务端软件',
        'help' => '用户可以选择的软件。单个 egg 可以有自己的列表：Eggs、该 egg、Versions。Quilt、NeoForge 和 Forge 需要带有其安装程序的 egg。',
    ],
    'oldest' => [
        'label' => '最旧的 Minecraft 版本',
        'help' => '例如 1.20.1。更旧的版本不会提供。留空：全部提供。',
    ],
    'snapshots' => [
        'label' => '快照版本',
        'help' => '有人需要时可以显示未完成的版本，但不会优先提供。',
    ],
    'backup' => [
        'label' => '默认开启备份',
        'help' => '用户可以在某次更改时关闭。需要服务器的备份中有空位。',
    ],
    'hours' => [
        'label' => '列表保留时间（小时）',
        'help' => '列表在再次询问来源之前使用的时间。如果来源没有回应，会继续使用上一份列表。',
    ],
];

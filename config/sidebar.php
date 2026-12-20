<?php

return [
    'connector-services' => [
        'name' => 'Communications',
        'label' => 'connectors::ui.menu',
        'icon' => 'far fa-comments',
        'route_segment' => 'communications',
        'entries' => [
            [
                'name' => 'Platforms',
                'label' => 'connectors::ui.platforms',
                'icon' => 'fas fa-headset',
                'route' => 'connectors.index',
            ], [
                'name' => 'Settings',
                'label' => 'connectors::ui.settings',
                'icon' => 'fas fa-cog',
                'route' => 'connectors.settings',
                'permission' => 'communications.manage',
            ],
        ],
    ],
];

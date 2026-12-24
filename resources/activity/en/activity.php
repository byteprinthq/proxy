<?php

return [
    'server' => [
        'proxy' => [
            'create' => 'Added the domain :name for :address',
            'update' => 'Changed :changed of the domain :name',
            'pause' => 'Paused the domain :name',
            'resume' => 'Switched the domain :name on again',
            'moved' => 'The domain :name now leads to :address, its port was taken away',
            'lost' => 'The domain :name went to another server that proved it owns it',
            'allow' => 'Allowed the name :name for the server :server',
            'disallow' => 'No longer allows the name :name for the server :server',
            'delete' => 'Removed the domain :name',
        ],
    ],
    'admin' => [
        'proxy' => [
            'settings' => 'Changed the settings of Web Domains: :changed',
            'delete' => 'Removed the domain :name of the server :server',
        ],
    ],
];

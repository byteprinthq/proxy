<?php

return [
    'server' => [
        'proxy' => [
            'create' => 'Hat die Domain :name für :address hinzugefügt',
            'update' => 'Hat :changed der Domain :name geändert',
            'pause' => 'Hat die Domain :name pausiert',
            'resume' => 'Hat die Domain :name wieder eingeschaltet',
            'moved' => 'Die Domain :name führt jetzt zu :address, ihr Port wurde weggenommen',
            'lost' => 'Die Domain :name ging an einen anderen Server, der den Besitz bewiesen hat',
            'allow' => 'Den Namen :name für den Server :server erlaubt',
            'disallow' => 'Erlaubt den Namen :name für den Server :server nicht mehr',
            'delete' => 'Hat die Domain :name entfernt',
        ],
    ],
    'admin' => [
        'proxy' => [
            'settings' => 'Hat die Einstellungen von Web-Domains geändert: :changed',
            'delete' => 'Hat die Domain :name des Servers :server entfernt',
        ],
    ],
];

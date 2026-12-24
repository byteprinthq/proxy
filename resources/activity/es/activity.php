<?php

return [
    'server' => [
        'proxy' => [
            'create' => 'Añadió el dominio :name para :address',
            'update' => 'Cambió :changed del dominio :name',
            'pause' => 'Pausó el dominio :name',
            'resume' => 'Reactivó el dominio :name',
            'moved' => 'El dominio :name ahora lleva a :address, su puerto se retiró',
            'lost' => 'El dominio :name pasó a otro servidor que demostró poseerlo',
            'allow' => 'Permitió el nombre :name para el servidor :server',
            'disallow' => 'Ya no permite el nombre :name para el servidor :server',
            'delete' => 'Quitó el dominio :name',
        ],
    ],
    'admin' => [
        'proxy' => [
            'settings' => 'Cambió los ajustes de Dominios web: :changed',
            'delete' => 'Quitó el dominio :name del servidor :server',
        ],
    ],
];

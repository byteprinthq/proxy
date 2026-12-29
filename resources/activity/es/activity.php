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
            'cloudflare' => 'Conectó la cuenta de Cloudflare :name a Dominios web',
            'cloudflare-end' => 'Desconectó la cuenta de Cloudflare :name de Dominios web',
            'tunnel' => 'Creó un túnel de Cloudflare para el nodo :name',
            'tunnel-end' => 'Quitó el túnel de Cloudflare del nodo :name',
            'tunnel-key' => 'Una máquina en :ip recibió la clave del túnel del nodo :name',
            'settings' => 'Cambió los ajustes de Dominios web: :changed',
            'delete' => 'Quitó el dominio :name del servidor :server',
        ],
    ],
];
